<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Http;

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Http\PostingRequests;
use App\Modules\Inventory\Http\ReceiptController;
use App\Platform\Access\Authorizer;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Messages\Message;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Delivery → Ship (D-171, doc 57 §5): the kanban due for a customer leaves in one act. Behind it stand the same three steps as
 * before — allocation, `PICK` to staging and `SHIPMENT` (D-115, D-116) — in one transaction: all of them or none. Delivery or
 * the FG warehouse posts it (R-9); nobody ships more than a schedule line asks (tolerance 0) or another customer's goods.
 */
final class DirectShipmentController
{
    use DeliveryGoods;
    use PostingRequests;

    /** Schedule lines of one shipment; also the limit of the request (written out there for the API document). */
    private const int MAX_LINES = 100;

    private const string DELIVERED = "coalesce((select sum(m.qty_signed) from inventory_movements m join locations ml on ml.id = m.location_id
                                                 where m.schedule_line_id = s.id and ml.location_type = 'V_CUSTOMER'), 0)";

    public function __construct(
        // read by the shared request helpers
        protected readonly Authorizer $authorizer,
        private readonly InventoryPostingService $postings,
        private readonly AuditRecorder $audit,
        private readonly BusinessCalendar $calendar,
    ) {}

    /**
     * What is due at a plant up to a day: the customers it is due for and, for one of them, the schedule lines with the goods held
     * for each and the free FG of their parts, oldest lot first.
     */
    public function due(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'customerId' => ['nullable', 'uuid'],
        ]);
        $db = $this->db();
        $plant = $this->plant($db, $data['plantId'], 'delivery.shipment.view');
        $today = $this->calendar->resolve($db, $plant, new DateTimeImmutable)->calendarDate;
        $customers = $db->select(
            'select c.id, c.code, c.name, count(*) as lines, count(*) filter (where s.requirement_date < ?::date) as late
               from delivery_schedule_lines s join sales_order_lines l on l.id = s.so_line_id join customers c on c.id = l.customer_id
              where s.plant_id = ? and s.status in (\'FIRM\', \'PARTIALLY_FULFILLED\') and s.requirement_date <= ?::date and s.required_qty > '.self::DELIVERED.'
              group by c.id order by c.code',
            [$today, $plant, $data['date']],
        );
        $lines = isset($data['customerId']) ? $this->dueLines($db, $plant, strtolower($data['customerId']), $data['date']) : [];
        $truncated = count($lines) > self::MAX_LINES;
        $lines = array_slice($lines, 0, self::MAX_LINES);
        $held = $this->held($db, array_map(static fn (stdClass $l): string => (string) $l->id, $lines));

        return response()->json(['data' => [
            'plantToday' => $today,
            'customers' => array_map(static fn (stdClass $c): array => [
                'id' => (string) $c->id, 'code' => (string) $c->code, 'name' => (string) $c->name, 'lines' => (int) $c->lines, 'lateLines' => (int) $c->late,
            ], $customers),
            'truncated' => $truncated,
            'lines' => array_map(static fn (stdClass $l): array => [
                'scheduleLineId' => (string) $l->id, 'soNo' => (string) $l->so_no, 'customerPoNo' => (string) $l->customer_po_no, 'customerPartNo' => (string) $l->customer_part_no,
                'itemId' => (string) $l->item_id, 'itemCode' => (string) $l->item_code, 'itemName' => (string) $l->item_name, 'requirementDate' => (string) $l->day,
                'requiredQty' => (string) $l->required, 'deliveredQty' => (string) $l->delivered, 'outstandingQty' => (string) $l->outstanding,
                'uomCode' => (string) $l->uom, 'uomDecimals' => (int) $l->decimals,
                // staged for it or allocated to it: these leave first
                'held' => $held[(string) $l->id] ?? [],
            ], $lines),
            // free FG of the parts above, shared by all their lines
            'stock' => $lines === [] ? [] : $this->freeStock($db, $plant, strtolower((string) $data['customerId']), array_values(array_unique(array_map(static fn (stdClass $l): string => (string) $l->item_id, $lines)))),
        ]]);
    }

    /**
     * Ship to one customer (Idempotency-Key header required): per schedule line the lots that go on the truck, from staging or
     * from the FG warehouse. 201 when posted, 200 when the same request was posted before under the key.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            'customerId' => ['required', 'uuid'],
            'vehicleNo' => ['nullable', 'string', 'max:30'],
            'driverName' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.scheduleLineId' => ['required', 'uuid', 'distinct:ignore_case'],
            'lines.*.stock' => ['required', 'array', 'min:1', 'max:20'],
            'lines.*.stock.*.stockLineId' => ['required', 'uuid'],
            'lines.*.stock.*.qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $plant = $this->plant($db, $data['plantId'], 'delivery.shipment.post');
        $hash = hash('sha256', json_encode(['delivery.direct_shipment', $plant, $data], JSON_THROW_ON_ERROR));
        $result = $this->postings->once($db, $key, 'delivery.direct_shipment', $hash, fn (): array => $this->shipNow($db, $plant, $data, $key, $hash));

        return response()->json(['data' => $result['response'] + ['replayed' => $result['replayed']]], $result['replayed'] ? 200 : 201);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{documentId: string, docNo: string, pickNo: string|null}
     */
    private function shipNow(EoraPostgresConnection $db, string $plant, array $data, string $key, string $hash): array
    {
        $customer = strtolower($data['customerId']);
        $to = (string) ($db->selectOne("select id from locations where plant_id = ? and location_type = 'V_CUSTOMER'", [$plant])
            ?? throw DomainProblem::because(409, 'NO_VIRTUAL_LOCATION', Message::of('plant.noLocation', ['type' => 'V_CUSTOMER'])))->id;
        $asked = array_values($data['lines']);
        $lines = $this->lockedLines($db, $plant, $customer, $asked);
        [$allocations, $balances] = $this->lockedStock($db, $plant, array_keys($lines), $asked);
        // read after the allocations are held: one released a moment ago no longer counts
        $committed = array_column($db->select('select s.id, trim_scale(eora_schedule_line_committed(s.tenant_id, s.id))::text as q from delivery_schedule_lines s where s.id = any (?::uuid[])',
            ['{'.implode(',', array_keys($lines)).'}']), 'q', 'id');

        $consumed = $pick = $ship = $free = $new = [];
        foreach ($asked as $i => $l) {
            $line = $lines[strtolower($l['scheduleLineId'])];
            $total = $fresh = '0';
            $seen = [];
            foreach (array_values($l['stock']) as $j => $s) {
                $at = "lines.{$i}.stock.{$j}";
                $id = strtolower($s['stockLineId']);
                if (isset($seen[$id])) {
                    throw ValidationException::withMessages(["{$at}.stockLineId" => Message::of('staged.once')]);
                }
                $seen[$id] = true;
                self::requireUnitPrecision($s['qty'], $line, "{$at}.qty");
                $qty = self::num($s['qty']);
                if (bccomp($qty, '0', 6) <= 0) {
                    throw ValidationException::withMessages(["{$at}.qty" => Message::of('qty.aboveZero')]);
                }
                $total = bcadd($total, $qty, 6);
                $b = $balances[$id] ?? null;
                if ($b === null) {
                    // not in an FG rack: it is staged for this line, or it is refused
                    $b = $this->stagedFor($db, self::SCHEDULE_LINE, (string) $line->id, $id, $plant, "{$at}.stockLineId");
                    if (bccomp($qty, self::num((string) $b->staged), 6) > 0) {
                        throw ValidationException::withMessages(["{$at}.qty" => Message::of('ship.qty', ['qty' => $b->staged, 'unit' => $b->uom])]);
                    }
                    array_push($ship, ...self::legs('SHIP', (string) $b->location_id, $to, $b, $qty, self::SCHEDULE_LINE, (string) $line->id));

                    continue;
                }
                if ((string) $b->item_id !== (string) $line->item_id) {
                    throw ValidationException::withMessages(["{$at}.stockLineId" => Message::of('allocation.goods', ['item' => $line->item_code])]);
                }
                if ($b->owner_customer_id !== null && (string) $b->owner_customer_id !== $customer) {
                    throw ValidationException::withMessages(["{$at}.stockLineId" => Message::of('allocation.otherOwner')]);
                }
                // what is allocated to the line there goes first, then what is free
                $left = $qty;
                foreach ($allocations[(string) $line->id][$id] ?? [] as $a) {
                    $take = bccomp($left, self::num((string) $a->qty), 6) < 0 ? $left : self::num((string) $a->qty);
                    if (bccomp($take, '0', 6) > 0) {
                        $consumed[] = [$a, $take];
                        $left = bcsub($left, $take, 6);
                    }
                }
                if (bccomp($left, '0', 6) > 0) {
                    $free[$id] ??= bcsub(self::num((string) $b->qty), self::num((string) $b->allocated), 6);
                    if (bccomp($left, $free[$id], 6) > 0) {
                        $there = bcadd(bcsub($qty, $left, 6), bccomp($free[$id], '0', 6) > 0 ? $free[$id] : '0', 6);
                        throw ValidationException::withMessages(["{$at}.qty" => Message::of('ship.onlyThere', ['qty' => self::plain($there), 'unit' => $line->uom])]);
                    }
                    $free[$id] = bcsub($free[$id], $left, 6);
                    $new[] = [$line, $id, $left];
                    $fresh = bcadd($fresh, $left, 6);
                }
                $pick[] = [$line, $b, $qty];
            }
            $outstanding = bcsub(self::num((string) $line->required), self::num((string) $line->delivered), 6);
            if (bccomp($total, $outstanding, 6) > 0) {
                throw ValidationException::withMessages(["lines.{$i}.scheduleLineId" => Message::of('ship.needsOnly', ['qty' => self::plain($outstanding), 'unit' => $line->uom])]);
            }
            // held for the line and not on this truck: with it the line would have more than it asks (D-115, tolerance 0)
            $held = bcsub(self::num($committed[(string) $line->id]), self::num((string) $line->delivered), 6);
            $unused = bcsub($held, bcsub($total, $fresh, 6), 6);
            if (bccomp(bcadd($total, $unused, 6), $outstanding, 6) > 0) {
                throw ValidationException::withMessages(["lines.{$i}.scheduleLineId" => Message::of('ship.heldElsewhere', ['qty' => self::plain($unused), 'unit' => $line->uom])]);
            }
        }

        foreach ($new as [$line, $balance, $qty]) {
            $id = (string) $db->selectOne(
                "insert into stock_allocations (tenant_id, balance_id, demand_type, demand_id, qty) values ((select c.tenant from ctx_api.context() c), ?, 'SCHEDULE_LINE', ?, ?) returning id",
                [$balance, $line->id, $qty],
            )->id;
            $this->audit->record($db, 'stock_allocation.created', 'stock_allocation', $id, null, ['balanceId' => $balance, 'scheduleLineId' => (string) $line->id, 'qty' => $qty]);
            $consumed[] = [(object) ['id' => $id, 'qty' => $qty], $qty];
        }
        // derived from the one key of the request, so a retry finds the documents of the first try
        $own = static fn (string $step): string => 'direct-'.$step.'-'.hash('sha256', $key);
        $note = self::optionalText($data['note'] ?? null);
        $pickNo = null;
        if ($pick !== []) {
            $staging = $this->location($db, $plant, 'STAGING', null, 'plantId');
            $legs = [];
            foreach ($pick as [$line, $b, $qty]) {
                array_push($legs, ...self::legs('PICK', (string) $b->location_id, $staging, $b, $qty, self::SCHEDULE_LINE, (string) $line->id));
                array_push($ship, ...self::legs('SHIP', $staging, $to, $b, $qty, self::SCHEDULE_LINE, (string) $line->id));
            }
            $this->consume($db, $consumed);
            $ids = '{'.implode(',', array_map(static fn (array $c): string => (string) $c[0]->id, $consumed)).'}';
            $pickNo = $this->postings->post($db, new PostingCommand('PICK', $plant, $own('pick'), $legs, note: $note, requestHash: $hash),
                function (string $document) use ($db, $ids): void {
                    $db->update('update stock_allocations set consumed_by_document_id = ? where id = any(?::uuid[])', [$document, $ids]);
                })->docNo;
            // the pick ran the commit checks now; the shipment is checked as a whole again, after its legs are written
            $db->statement('set constraints all deferred');
        }
        $vehicle = self::optionalText($data['vehicleNo'] ?? null);
        $driver = self::optionalText($data['driverName'] ?? null);
        $shipment = $this->postings->post($db, new PostingCommand('SHIPMENT', $plant, $own('ship'), $ship, note: $note, sourceType: 'customer', sourceId: $customer, requestHash: $hash),
            function (string $document) use ($db, $vehicle, $driver): void {
                $db->insert('insert into shipment_details (tenant_id, document_id, vehicle_no, driver_name) values ((select c.tenant from ctx_api.context() c), ?, ?, ?)', [$document, $vehicle, $driver]);
            });

        return ['documentId' => $shipment->documentId, 'docNo' => $shipment->docNo, 'pickNo' => $pickNo];
    }

    /**
     * The schedule lines of the request, held until commit: open, of the customer, at the plant. Locked first and read in a
     * statement of its own, so what was delivered or committed by a posting it waited for counts (READ COMMITTED).
     *
     * @param  list<array<string, mixed>>  $asked
     * @return array<string, stdClass>
     */
    private function lockedLines(EoraPostgresConnection $db, string $plant, string $customer, array $asked): array
    {
        $ids = '{'.implode(',', array_map(static fn (array $l): string => strtolower((string) $l['scheduleLineId']), $asked)).'}';
        $db->select('select s.id from delivery_schedule_lines s where s.id = any (?::uuid[]) and s.plant_id = ? order by s.id for update of s', [$ids, $plant]);
        $lines = [];
        foreach ($db->select(
            'select s.id, trim_scale(s.required_qty)::text as required, trim_scale('.self::DELIVERED.")::text as delivered,
                    l.item_id, i.code as item_code, u.code as uom, u.decimals
               from delivery_schedule_lines s join sales_order_lines l on l.id = s.so_line_id join items i on i.id = l.item_id join uoms u on u.id = s.uom_id
              where s.id = any (?::uuid[]) and s.plant_id = ? and l.customer_id = ? and s.status in ('FIRM', 'PARTIALLY_FULFILLED')",
            [$ids, $plant, $customer],
        ) as $s) {
            $lines[(string) $s->id] = $s;
        }
        foreach ($asked as $i => $l) {
            if (! isset($lines[strtolower((string) $l['scheduleLineId'])])) {
                throw ValidationException::withMessages(["lines.{$i}.scheduleLineId" => Message::of('ship.openSchedule')]);
            }
        }

        return $lines;
    }

    /**
     * The active allocations of the lines, by line and balance, and the FG rack balances of the request with all that is allocated
     * there. Allocations are locked before balances, as a pick does, and balances in the ledger's own order.
     *
     * @param  list<string>  $lines
     * @param  list<array<string, mixed>>  $asked
     * @return array{array<string, array<string, list<stdClass>>>, array<string, stdClass>}
     */
    private function lockedStock(EoraPostgresConnection $db, string $plant, array $lines, array $asked): array
    {
        $lineIds = '{'.implode(',', $lines).'}';
        $stockIds = '{'.implode(',', array_unique(array_map(static fn (array $s): string => strtolower((string) $s['stockLineId']), array_merge(...array_map(static fn (array $l): array => array_values($l['stock']), $asked))))).'}';
        $db->select("select a.id from stock_allocations a where a.demand_type = 'SCHEDULE_LINE' and a.demand_id = any (?::uuid[]) and a.status = 'ACTIVE' order by a.id for update of a", [$lineIds]);
        $db->select(
            "select b.id from stock_balances b join locations l on l.id = b.location_id
              where b.id = any (?::uuid[]) and b.plant_id = ? and b.stock_status = 'UNRESTRICTED' and l.location_type = 'FG_WAREHOUSE'
              order by b.location_id::text collate \"C\", b.item_id::text collate \"C\", coalesce(b.lot_id::text, '') collate \"C\" for update of b",
            [$stockIds, $plant],
        );
        $allocations = $balances = [];
        foreach ($db->select(
            "select a.id, a.balance_id, a.demand_id, trim_scale(a.qty)::text as qty from stock_allocations a
              where a.demand_type = 'SCHEDULE_LINE' and a.demand_id = any (?::uuid[]) and a.status = 'ACTIVE' order by a.created_at, a.id",
            [$lineIds],
        ) as $a) {
            $allocations[(string) $a->demand_id][(string) $a->balance_id][] = $a;
        }
        foreach ($db->select(
            "select b.id, b.location_id, b.item_id, b.lot_id, lt.owner_customer_id, trim_scale(b.qty)::text as qty,
                    coalesce((select sum(a.qty) from stock_allocations a where a.balance_id = b.id and a.status = 'ACTIVE'), 0)::text as allocated
               from stock_balances b join locations l on l.id = b.location_id left join lots lt on lt.id = b.lot_id
              where b.id = any (?::uuid[]) and b.plant_id = ? and b.stock_status = 'UNRESTRICTED' and l.location_type = 'FG_WAREHOUSE'",
            [$stockIds, $plant],
        ) as $b) {
            $balances[(string) $b->id] = $b;
        }

        return [$allocations, $balances];
    }

    /** @return list<stdClass> what a customer is still owed up to a day, the oldest first */
    private function dueLines(EoraPostgresConnection $db, string $plant, string $customer, string $date): array
    {
        return array_values($db->select(
            'select q.*, trim_scale(q.required::numeric - q.delivered::numeric)::text as outstanding from (
               select s.id, h.so_no, l.customer_po_no, ci.customer_part_no, i.id as item_id, i.code as item_code, i.name as item_name, s.requirement_date::text as day,
                      trim_scale(s.required_qty)::text as required, trim_scale('.self::DELIVERED.")::text as delivered, u.code as uom, u.decimals, s.schedule_no
                 from delivery_schedule_lines s join sales_order_lines l on l.id = s.so_line_id join sales_order_headers h on h.id = l.sales_order_id
                 join customer_items ci on ci.id = l.customer_item_id join items i on i.id = l.item_id join uoms u on u.id = s.uom_id
                where s.plant_id = ? and l.customer_id = ? and s.status in ('FIRM', 'PARTIALLY_FULFILLED') and s.requirement_date <= ?::date) q
              where q.required::numeric > q.delivered::numeric order by q.day, q.item_name, q.so_no, q.schedule_no limit ".(self::MAX_LINES + 1),
            [$plant, $customer, $date],
        ));
    }

    /**
     * What is staged for or allocated to each line, staged goods first, then the oldest lot.
     *
     * @param  list<string>  $lines
     * @return array<string, list<array{stockLineId: string, staged: bool, locationCode: string, lotNo: string|null, qty: string}>>
     */
    private function held(EoraPostgresConnection $db, array $lines): array
    {
        $held = [];
        $ids = '{'.implode(',', $lines).'}';
        foreach ($lines === [] ? [] : $db->select(
            "select q.line, q.balance_id, q.staged, l.code as location_code, lt.lot_no, trim_scale(q.qty)::text as qty from (
               select a.demand_id as line, a.balance_id, false as staged, sum(a.qty) as qty from stock_allocations a
                where a.demand_type = 'SCHEDULE_LINE' and a.demand_id = any (?::uuid[]) and a.status = 'ACTIVE' group by 1, 2
               union all
               select m.schedule_line_id, b.id, true, sum(m.qty_signed) from inventory_movements m
                 join locations sl on sl.id = m.location_id and sl.location_type = 'STAGING'
                 join stock_balances b on b.location_id = m.location_id and b.item_id = m.item_id and b.lot_id is not distinct from m.lot_id and b.stock_status = 'UNRESTRICTED'
                where m.schedule_line_id = any (?::uuid[]) group by 1, 2 having sum(m.qty_signed) > 0) q
               join stock_balances b on b.id = q.balance_id join locations l on l.id = b.location_id left join lots lt on lt.id = b.lot_id
              order by q.staged desc, lt.created_at nulls last, lt.lot_no nulls last, l.code",
            [$ids, $ids],
        ) as $r) {
            $held[(string) $r->line][] = ['stockLineId' => (string) $r->balance_id, 'staged' => (bool) $r->staged, 'locationCode' => (string) $r->location_code, 'lotNo' => $r->lot_no === null ? null : (string) $r->lot_no, 'qty' => (string) $r->qty];
        }

        return $held;
    }

    /**
     * Free FG of the parts, oldest lot first (D-115): company stock and the customer's own.
     *
     * @param  list<string>  $items
     * @return list<array{stockLineId: string, itemId: string, locationCode: string, lotNo: string|null, freeQty: string}>
     */
    private function freeStock(EoraPostgresConnection $db, string $plant, string $customer, array $items): array
    {
        return array_map(static fn (stdClass $r): array => [
            'stockLineId' => (string) $r->id, 'itemId' => (string) $r->item_id, 'locationCode' => (string) $r->location_code, 'lotNo' => $r->lot_no === null ? null : (string) $r->lot_no, 'freeQty' => (string) $r->free,
        ], array_values($db->select(
            "select q.id, q.item_id, q.location_code, q.lot_no, trim_scale(q.free)::text as free from (
               select b.id, b.item_id, l.code as location_code, lt.lot_no, lt.created_at,
                      b.qty - coalesce((select sum(a.qty) from stock_allocations a where a.balance_id = b.id and a.status = 'ACTIVE'), 0) as free
                 from stock_balances b join locations l on l.id = b.location_id left join lots lt on lt.id = b.lot_id
                where b.plant_id = ? and b.item_id = any (?::uuid[]) and b.stock_status = 'UNRESTRICTED' and b.qty > 0 and l.location_type = 'FG_WAREHOUSE' and l.status = 'ACTIVE'
                  and (lt.owner_customer_id is null or lt.owner_customer_id = ?::uuid)) q
              where q.free > 0 order by q.created_at nulls last, q.lot_no nulls last, q.location_code",
            [$plant, '{'.implode(',', $items).'}', $customer],
        )));
    }
}
