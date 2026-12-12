<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Http;

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Modules\Inventory\Http\PostingRequests;
use App\Modules\Inventory\Http\ReceiptController;
use App\Platform\Access\Authorizer;
use App\Platform\Access\Scope;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * Delivery → FG allocation and pick (doc 33 §1.7, D-115, doc 04 rows 2 and 11, BR-FG-02, BR-DEM-09/10).
 *
 * - Proposal: the oldest available FG lots first (FIFO by lot, then location), up to what the schedule line still needs.
 * - Allocation (`delivery.shipment.create`, DLV, Idempotency-Key): reserves UNRESTRICTED FG of FG warehouse locations for
 *   one firm schedule line; on-hand stays, available drops. Released by delivery with the reason.
 * - Pick (`delivery.shipment.post`, FGW, Idempotency-Key): allocated FG moves to a staging location, part or all of each
 *   allocation (the rest stays allocated). Unpick: staged goods of a schedule line go back to an FG rack, unallocated.
 * - Replacement obligations (A10, doc 45 §3.3, D-152) go the same way instead of a schedule line: allocated, picked and shipped
 *   up to what they owe, in a shipment of their own; no schedule line changes.
 */
final class DeliveryController
{
    use PostingRequests;

    private const string SCHEDULE_LINE = 'SCHEDULE_LINE';

    private const string REPLACEMENT = 'REPLACEMENT';

    /** The movement column naming each kind of demand. */
    private const array COLUMN = [self::SCHEDULE_LINE => 'schedule_line_id', self::REPLACEMENT => 'replacement_obligation_id'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly InventoryPostingService $postings,
        private readonly AuditRecorder $audit,
    ) {}

    /** One schedule line for delivery: what it requires and has allocated, staged and delivered, with its allocations and staged goods. */
    public function show(string $line): JsonResponse
    {
        $db = $this->db();
        $s = $this->scheduleLine($db, $line, 'delivery.shipment.view');
        $head = $db->selectOne(
            'select s.id, s.status, s.requirement_date::text as requirement_date, s.schedule_no, h.id as so_id, h.so_no, c.code as customer_code, c.name as customer_name,
                    ol.line_no, ol.customer_po_no, i.code as item_code, i.name as item_name, p.code as plant_code
               from delivery_schedule_lines s join sales_order_lines ol on ol.id = s.so_line_id join sales_order_headers h on h.id = ol.sales_order_id
               join customers c on c.id = ol.customer_id join items i on i.id = ol.item_id join plants p on p.id = s.plant_id where s.id = ?',
            [$s->id],
        );

        return response()->json(['data' => [
            'id' => (string) $s->id, 'status' => (string) $head->status, 'plantId' => (string) $s->plant_id, 'plantCode' => (string) $head->plant_code,
            'salesOrderId' => (string) $head->so_id, 'soNo' => (string) $head->so_no, 'lineNo' => (int) $head->line_no, 'scheduleNo' => (int) $head->schedule_no,
            'customerPoNo' => $head->customer_po_no, 'customerCode' => (string) $head->customer_code, 'customerName' => (string) $head->customer_name,
            'itemId' => (string) $s->item_id, 'itemCode' => (string) $head->item_code, 'itemName' => (string) $head->item_name, 'requirementDate' => (string) $head->requirement_date,
            'requiredQty' => (string) $s->required, 'uomCode' => (string) $s->uom, 'uomDecimals' => (int) $s->decimals,
        ] + $this->progress($db, $s)]);
    }

    /** What the schedule line still needs and the FIFO proposal of available FG to allocate for it. */
    public function proposal(string $line): JsonResponse
    {
        $db = $this->db();
        $s = $this->scheduleLine($db, $line, 'delivery.shipment.view');

        return response()->json(['data' => ['scheduleLineId' => (string) $s->id] + $this->fifo($db, $s)]);
    }

    /** One replacement obligation for delivery (A10, doc 45 §3.3): what it owes and has allocated, staged and shipped. */
    public function replacement(string $obligation): JsonResponse
    {
        $db = $this->db();
        $s = $this->obligation($db, $obligation, 'delivery.shipment.view');

        return response()->json(['data' => [
            'id' => (string) $s->id, 'status' => (string) $s->status, 'cancelAsked' => $s->cancel_requested_by !== null, 'plantId' => (string) $s->plant_id, 'plantCode' => (string) $s->plant_code,
            'returnId' => (string) $s->return_document_id, 'returnCode' => (string) $s->return_no, 'customerCode' => (string) $s->customer_code, 'customerName' => (string) $s->customer_name,
            'itemId' => (string) $s->item_id, 'itemCode' => (string) $s->item_code, 'itemName' => (string) $s->item_name, 'needDate' => (string) $s->need_date,
            'requiredQty' => (string) $s->required, 'uomCode' => (string) $s->uom, 'uomDecimals' => (int) $s->decimals,
        ] + $this->progress($db, $s)]);
    }

    /** What the obligation still needs and the FIFO proposal of available FG to allocate for it. */
    public function replacementProposal(string $obligation): JsonResponse
    {
        $db = $this->db();
        $s = $this->obligation($db, $obligation, 'delivery.shipment.view');

        return response()->json(['data' => ['replacementObligationId' => (string) $s->id] + $this->fifo($db, $s)]);
    }

    /**
     * Allocate available FG to one firm schedule line, or to one open replacement obligation (A10): Idempotency-Key header
     * required. 201 with the allocations, 200 when
     * the same request was made before under the key, 409 when the key was used for another request.
     */
    public function allocate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scheduleLineId' => ['required_without:replacementObligationId', 'uuid'],
            // instead of a schedule line: goods that replace what the customer sent back (doc 45 §3.3)
            'replacementObligationId' => ['sometimes', 'prohibits:scheduleLineId', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:20'],
            'lines.*.stockLineId' => ['required', 'uuid', 'distinct:ignore_case'],
            'lines.*.qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $s = isset($data['replacementObligationId'])
            ? $this->obligation($db, $data['replacementObligationId'], 'delivery.shipment.create')
            : $this->scheduleLine($db, $data['scheduleLineId'], 'delivery.shipment.create');
        $hash = hash('sha256', json_encode(['delivery.allocate', $data], JSON_THROW_ON_ERROR));
        $result = $this->postings->once($db, $key, 'delivery.allocate', $hash, function () use ($db, $data, $s): array {
            $field = $s->type === self::REPLACEMENT ? 'replacementObligationId' : 'scheduleLineId';
            // held until commit: the schedule line or obligation keeps its status and what it needs
            if ($s->type === self::REPLACEMENT) {
                $this->openObligation($db, (string) $s->id);
            } else {
                $line = $db->selectOne('select status from delivery_schedule_lines where id = ? for update', [$s->id]);
                if (! in_array($line?->status, ['FIRM', 'PARTIALLY_FULFILLED'], true)) {
                    throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Schedule line not open', 'Only a firm schedule line still to deliver gets FG allocated.');
                }
            }
            $left = $this->toAllocate($db, $s);
            $ids = [];
            foreach (array_values($data['lines']) as $i => $l) {
                $b = $db->selectOne(
                    "select b.id, trim_scale(b.qty)::text as qty, lt.owner_customer_id from stock_balances b join locations l on l.id = b.location_id
                      left join lots lt on lt.id=b.lot_id
                      where b.id = ? and b.plant_id = ? and b.item_id = ? and b.stock_status = 'UNRESTRICTED' and l.location_type = 'FG_WAREHOUSE' for update of b",
                    [strtolower($l['stockLineId']), $s->plant_id, $s->item_id],
                ) ?? throw ValidationException::withMessages(["lines.{$i}.stockLineId" => "Choose unrestricted {$s->item_code} in an FG warehouse location of this plant."]);
                if ($b->owner_customer_id !== null && $b->owner_customer_id !== $s->customer_id) {
                    throw ValidationException::withMessages(["lines.{$i}.stockLineId" => 'This lot belongs to another customer. Choose company stock or stock of this delivery\'s customer.']);
                }
                self::requireUnitPrecision($l['qty'], $s, "lines.{$i}.qty");
                $qty = self::num($l['qty']);
                if (bccomp($qty, '0', 6) <= 0) {
                    throw ValidationException::withMessages(["lines.{$i}.qty" => 'Enter a quantity above zero.']);
                }
                $allocated = self::num((string) $db->selectOne("select coalesce(sum(qty), 0)::text as q from stock_allocations where balance_id = ? and status = 'ACTIVE'", [$b->id])->q);
                $available = bcsub(self::num((string) $b->qty), $allocated, 6);
                if (bccomp($qty, $available, 6) > 0) {
                    throw new DomainProblem(409, 'INSUFFICIENT_AVAILABLE', 'Not available', 'Only '.self::plain($available)." {$s->uom} is available there.");
                }
                if (bccomp($qty, $left, 6) > 0) {
                    throw new DomainProblem(409, 'OVER_ALLOCATION', 'More than needed', ($s->type === self::REPLACEMENT ? 'The replacement' : 'The schedule line')." needs only {$this->plainOf($left)} {$s->uom} more (allocated, staged and delivered count).");
                }
                $left = bcsub($left, $qty, 6);
                $id = (string) $db->selectOne(
                    'insert into stock_allocations (tenant_id, balance_id, demand_type, demand_id, qty) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?) returning id',
                    [$b->id, $s->type, $s->id, $qty],
                )->id;
                $this->audit->record($db, 'stock_allocation.created', 'stock_allocation', $id, null, ['balanceId' => (string) $b->id, $field => (string) $s->id, 'qty' => $qty]);
                $ids[] = $id;
            }

            return [$field => (string) $s->id, 'allocationIds' => $ids];
        });

        return response()->json(['data' => $result['response'] + ['replayed' => $result['replayed']]], $result['replayed'] ? 200 : 201);
    }

    /** Release an active allocation with the reason (delivery): available again, nothing moves. 204, also when already released. */
    public function release(Request $request, string $allocation): Response
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $db = $this->db();
        $a = $this->allocation($db, $allocation, 'delivery.shipment.create');
        if ($a->status === 'RELEASED') {
            return response()->noContent();
        }
        if ($a->status !== 'ACTIVE') {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Allocation not active', 'This allocation was already picked.');
        }
        $db->update(
            "update stock_allocations set status = 'RELEASED', release_reason = ?, released_by = (select c.actor from ctx_api.context() c), released_at = now() where id = ?",
            [trim($data['reason']), $a->id],
        );
        $this->audit->record($db, 'stock_allocation.released', 'stock_allocation', (string) $a->id, ['status' => 'ACTIVE'], ['status' => 'RELEASED', 'reason' => trim($data['reason'])]);

        return response()->noContent();
    }

    /**
     * Pick allocated FG to staging (Idempotency-Key header required): part or all of each allocation; the rest stays
     * allocated. 201 when posted, 200 when the same request was posted before under the key.
     */
    public function pick(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            // the staging location picked to; the first active one of the plant when omitted
            'stagingLocationId' => ['nullable', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:20'],
            'lines.*.allocationId' => ['required', 'uuid', 'distinct:ignore_case'],
            'lines.*.qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $plant = $this->plant($db, $data['plantId'], 'delivery.shipment.post');
        $hash = hash('sha256', json_encode(['PICK', $plant, $data], JSON_THROW_ON_ERROR));
        $previous = $this->postings->claim($db, $key, $hash);
        if ($previous !== null) {
            return $this->answer($db, $previous);
        }
        $staging = $this->location($db, $plant, 'STAGING', $data['stagingLocationId'] ?? null, 'stagingLocationId');

        $legs = [];
        $consumed = [];
        foreach (array_values($data['lines']) as $i => $l) {
            $a = $db->selectOne(
                'select a.id, a.status, a.demand_type, a.demand_id, trim_scale(a.qty)::text as qty, b.location_id, b.item_id, b.lot_id, u.code as uom, u.decimals
                   from stock_allocations a join stock_balances b on b.id = a.balance_id join items i on i.id = b.item_id join uoms u on u.id = i.base_uom_id
                  where a.id = ? and b.plant_id = ? for update of a',
                [strtolower($l['allocationId']), $plant],
            );
            if ($a === null || $a->status !== 'ACTIVE') {
                throw ValidationException::withMessages(["lines.{$i}.allocationId" => 'Choose an active allocation of this plant.']);
            }
            self::requireUnitPrecision($l['qty'], $a, "lines.{$i}.qty");
            $qty = self::num($l['qty']);
            if (bccomp($qty, '0', 6) <= 0 || bccomp($qty, self::num((string) $a->qty), 6) > 0) {
                throw ValidationException::withMessages(["lines.{$i}.qty" => "Pick above zero and at most the {$a->qty} {$a->uom} allocated."]);
            }
            $consumed[] = [$a, $qty];
            array_push($legs, ...self::legs('PICK', (string) $a->location_id, $staging, $a, $qty, (string) $a->demand_type, (string) $a->demand_id));
        }
        // consumed before the posting, so the picked quantity is no longer held back as allocated; the rest of a partly
        // picked allocation stays allocated as its own row
        foreach ($consumed as [$a, $qty]) {
            $db->update("update stock_allocations set status = 'CONSUMED' where id = ?", [$a->id]);
            $rest = bcsub(self::num((string) $a->qty), $qty, 6);
            if (bccomp($rest, '0', 6) > 0) {
                $db->insert(
                    'insert into stock_allocations (tenant_id, balance_id, demand_type, demand_id, qty, split_from)
                     select tenant_id, balance_id, demand_type, demand_id, ?, id from stock_allocations where id = ?',
                    [$rest, $a->id],
                );
            }
        }
        $ids = '{'.implode(',', array_map(static fn (array $c) => (string) $c[0]->id, $consumed)).'}';
        $result = $this->postings->post($db, new PostingCommand('PICK', $plant, $key, $legs, note: self::optionalText($data['note'] ?? null), requestHash: $hash),
            function (string $document) use ($db, $ids): void {
                $db->update('update stock_allocations set consumed_by_document_id = ? where id = any(?::uuid[])', [$document, $ids]);
            });

        return $this->answer($db, $result);
    }

    /**
     * Put staged goods of schedule lines or replacement obligations back into an FG rack, unallocated (Idempotency-Key header required). 201 when
     * posted, 200 when the same request was posted before under the key.
     */
    public function unpick(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            // the FG warehouse location the goods go back to; the first active one of the plant when omitted
            'locationId' => ['nullable', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:20'],
            'lines.*.scheduleLineId' => ['required_without:lines.*.replacementObligationId', 'uuid'],
            'lines.*.replacementObligationId' => ['sometimes', 'prohibits:lines.*.scheduleLineId', 'uuid'],
            'lines.*.stockLineId' => ['required', 'uuid'],
            'lines.*.qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $plant = $this->plant($db, $data['plantId'], 'delivery.shipment.post');
        $hash = hash('sha256', json_encode(['UNPICK', $plant, $data], JSON_THROW_ON_ERROR));
        $previous = $this->postings->claim($db, $key, $hash);
        if ($previous !== null) {
            return $this->answer($db, $previous);
        }
        $to = $this->location($db, $plant, 'FG_WAREHOUSE', $data['locationId'] ?? null, 'locationId');

        $legs = [];
        $seen = [];
        foreach (array_values($data['lines']) as $i => $l) {
            [$type, $line] = isset($l['replacementObligationId']) ? [self::REPLACEMENT, strtolower($l['replacementObligationId'])] : [self::SCHEDULE_LINE, strtolower($l['scheduleLineId'])];
            $stock = strtolower($l['stockLineId']);
            if (isset($seen["{$line}|{$stock}"])) {
                throw ValidationException::withMessages(["lines.{$i}.stockLineId" => 'Enter each schedule line and staged lot once.']);
            }
            $seen["{$line}|{$stock}"] = true;
            $b = $this->stagedFor($db, $type, $line, $stock, $plant, "lines.{$i}.stockLineId");
            self::requireUnitPrecision($l['qty'], $b, "lines.{$i}.qty");
            $qty = self::num($l['qty']);
            if (bccomp($qty, '0', 6) <= 0 || bccomp($qty, self::num((string) $b->staged), 6) > 0) {
                throw ValidationException::withMessages(["lines.{$i}.qty" => "Put back above zero and at most the {$b->staged} {$b->uom} staged for it."]);
            }
            array_push($legs, ...self::legs('PICK', (string) $b->location_id, $to, $b, $qty, $type, $line));
        }

        return $this->answer($db, $this->postings->post($db, new PostingCommand('PICK', $plant, $key, $legs, note: self::optionalText($data['note'] ?? null), requestHash: $hash)));
    }

    /**
     * What is staged for a customer's open schedule lines at a plant, ready to ship: one row per schedule line and staged
     * lot, with what the line still needs delivered (D-116).
     */
    public function staged(Request $request): JsonResponse
    {
        $data = $request->validate(['plantId' => ['required', 'uuid'], 'customerId' => ['required', 'uuid']]);
        $db = $this->db();
        $plant = $this->plant($db, $data['plantId'], 'delivery.shipment.view');
        $rows = $db->select(
            "select s.id as schedule_line_id, h.so_no, ol.line_no, s.schedule_no, s.requirement_date::text as requirement_date, ol.customer_po_no,
                    i.code as item_code, i.name as item_name, u.code as uom, u.decimals, b.id as stock_line_id, l.code as location_code, lt.lot_no,
                    trim_scale(sum(m.qty_signed))::text as staged,
                    trim_scale(greatest(s.required_qty - coalesce((select sum(d.qty_signed) from inventory_movements d join locations dl on dl.id = d.location_id
                                                                    where d.schedule_line_id = s.id and dl.location_type = 'V_CUSTOMER'), 0), 0))::text as outstanding
               from inventory_movements m
               join locations l on l.id = m.location_id and l.location_type = 'STAGING'
               join delivery_schedule_lines s on s.id = m.schedule_line_id and s.status in ('FIRM', 'PARTIALLY_FULFILLED')
               join sales_order_lines ol on ol.id = s.so_line_id join sales_order_headers h on h.id = ol.sales_order_id
               join items i on i.id = m.item_id join uoms u on u.id = i.base_uom_id left join lots lt on lt.id = m.lot_id
               join stock_balances b on b.location_id = m.location_id and b.item_id = m.item_id and b.lot_id is not distinct from m.lot_id and b.stock_status = 'UNRESTRICTED'
              where m.plant_id = ? and ol.customer_id = ?
              group by s.id, h.so_no, ol.line_no, s.schedule_no, s.requirement_date, ol.customer_po_no, i.code, i.name, u.code, u.decimals, b.id, l.code, lt.lot_no
             having sum(m.qty_signed) > 0
              order by s.requirement_date, h.so_no, ol.line_no, s.schedule_no, l.code, lt.lot_no",
            [$plant, strtolower($data['customerId'])],
        );

        return response()->json(['data' => array_map(static fn (stdClass $r) => [
            'scheduleLineId' => (string) $r->schedule_line_id, 'soNo' => (string) $r->so_no, 'lineNo' => (int) $r->line_no, 'scheduleNo' => (int) $r->schedule_no,
            'requirementDate' => (string) $r->requirement_date, 'customerPoNo' => $r->customer_po_no, 'itemCode' => (string) $r->item_code, 'itemName' => (string) $r->item_name,
            'stockLineId' => (string) $r->stock_line_id, 'locationCode' => (string) $r->location_code, 'lotNo' => $r->lot_no,
            'stagedQty' => (string) $r->staged, 'outstandingQty' => (string) $r->outstanding, 'uomCode' => (string) $r->uom, 'uomDecimals' => (int) $r->decimals,
        ], $rows)]);
    }

    /** What is staged for a customer's open replacement obligations at a plant, ready to ship (A10, doc 45 §3.3). */
    public function stagedReplacements(Request $request): JsonResponse
    {
        $data = $request->validate(['plantId' => ['required', 'uuid'], 'customerId' => ['required', 'uuid']]);
        $db = $this->db();
        $plant = $this->plant($db, $data['plantId'], 'delivery.shipment.view');
        $rows = $db->select(
            "select o.id, d.doc_no as return_no, o.need_date::text as need_date, i.code as item_code, i.name as item_name, u.code as uom, u.decimals,
                    b.id as stock_line_id, l.code as location_code, lt.lot_no, trim_scale(sum(m.qty_signed))::text as staged,
                    trim_scale(greatest(o.qty - coalesce((select sum(x.qty_signed) from inventory_movements x join locations xl on xl.id = x.location_id
                                                           where x.replacement_obligation_id = o.id and xl.location_type = 'V_CUSTOMER'), 0), 0))::text as outstanding
               from inventory_movements m
               join locations l on l.id = m.location_id and l.location_type = 'STAGING'
               join replacement_obligations o on o.id = m.replacement_obligation_id and o.status in ('OPEN', 'PARTIALLY_REPLACED')
               join inventory_documents d on d.id = o.return_document_id
               join items i on i.id = m.item_id join uoms u on u.id = i.base_uom_id left join lots lt on lt.id = m.lot_id
               join stock_balances b on b.location_id = m.location_id and b.item_id = m.item_id and b.lot_id is not distinct from m.lot_id and b.stock_status = 'UNRESTRICTED'
              where m.plant_id = ? and o.customer_id = ?
              group by o.id, d.doc_no, o.need_date, i.code, i.name, u.code, u.decimals, b.id, l.code, lt.lot_no
             having sum(m.qty_signed) > 0
              order by o.need_date, d.doc_no, l.code, lt.lot_no",
            [$plant, strtolower($data['customerId'])],
        );

        return response()->json(['data' => array_map(static fn (stdClass $r) => [
            'replacementObligationId' => (string) $r->id, 'returnCode' => (string) $r->return_no, 'needDate' => (string) $r->need_date,
            'itemCode' => (string) $r->item_code, 'itemName' => (string) $r->item_name, 'stockLineId' => (string) $r->stock_line_id, 'locationCode' => (string) $r->location_code,
            'lotNo' => $r->lot_no, 'stagedQty' => (string) $r->staged, 'outstandingQty' => (string) $r->outstanding, 'uomCode' => (string) $r->uom, 'uomDecimals' => (int) $r->decimals,
        ], $rows)]);
    }

    /**
     * Ship staged goods of one customer's schedule lines, or of its replacement obligations (A10; a shipment is one kind, never
     * both): Idempotency-Key header required. STAGING → the customer, with the transport. 201 when posted, 200 when the same request was posted before under the key.
     */
    public function ship(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            'customerId' => ['required', 'uuid'],
            'vehicleNo' => ['nullable', 'string', 'max:30'],
            'driverName' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.scheduleLineId' => ['required_without:lines.*.replacementObligationId', 'uuid'],
            'lines.*.replacementObligationId' => ['sometimes', 'prohibits:lines.*.scheduleLineId', 'uuid'],
            'lines.*.stockLineId' => ['required', 'uuid'],
            'lines.*.qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $plant = $this->plant($db, $data['plantId'], 'delivery.shipment.post');
        $hash = hash('sha256', json_encode(['SHIPMENT', $plant, $data], JSON_THROW_ON_ERROR));
        $previous = $this->postings->claim($db, $key, $hash);
        if ($previous !== null) {
            return $this->answer($db, $previous);
        }
        $customer = strtolower($data['customerId']);
        $db->selectOne('select 1 as ok from customers where id = ?', [$customer]) ?? throw ValidationException::withMessages(['customerId' => 'Unknown customer.']);
        $to = (string) ($db->selectOne("select id from locations where plant_id = ? and location_type = 'V_CUSTOMER'", [$plant])
            ?? throw new DomainProblem(409, 'NO_VIRTUAL_LOCATION', 'Plant not set up', 'This plant has no V_CUSTOMER location.'))->id;

        $legs = [];
        $seen = [];
        $kinds = [];
        foreach (array_values($data['lines']) as $i => $l) {
            [$type, $line] = isset($l['replacementObligationId']) ? [self::REPLACEMENT, strtolower($l['replacementObligationId'])] : [self::SCHEDULE_LINE, strtolower($l['scheduleLineId'])];
            $stock = strtolower($l['stockLineId']);
            if (isset($seen["{$line}|{$stock}"])) {
                throw ValidationException::withMessages(["lines.{$i}.stockLineId" => 'Enter each schedule line and staged lot once.']);
            }
            $seen["{$line}|{$stock}"] = true;
            $kinds[$type] = true;
            if (count($kinds) > 1) {
                throw ValidationException::withMessages(["lines.{$i}.replacementObligationId" => 'Ship replacements in a shipment of their own.']);
            }
            if ($type === self::REPLACEMENT) {
                // held until commit: what it still owes is counted one shipment after the other
                $db->selectOne("select o.id from replacement_obligations o where o.id = ? and o.plant_id = ? and o.customer_id = ? and o.status in ('OPEN', 'PARTIALLY_REPLACED') for update",
                    [$line, $plant, $customer]) ?? throw ValidationException::withMessages(["lines.{$i}.replacementObligationId" => 'Choose an open replacement of this customer at this plant.']);
            }
            // held until commit: the schedule line keeps its status while it ships
            $s = $type === self::REPLACEMENT ? null : $db->selectOne(
                'select s.id, s.status, trim_scale(s.required_qty)::text as required, ol.customer_id from delivery_schedule_lines s join sales_order_lines ol on ol.id = s.so_line_id
                  where s.id = ? and s.plant_id = ? for update of s',
                [$line, $plant],
            );
            if ($type === self::SCHEDULE_LINE && ($s === null || (string) $s->customer_id !== $customer || ! in_array($s->status, ['FIRM', 'PARTIALLY_FULFILLED'], true))) {
                throw ValidationException::withMessages(["lines.{$i}.scheduleLineId" => 'Choose an open schedule line of this customer at this plant.']);
            }
            $b = $this->stagedFor($db, $type, $line, $stock, $plant, "lines.{$i}.stockLineId");
            self::requireUnitPrecision($l['qty'], $b, "lines.{$i}.qty");
            $qty = self::num($l['qty']);
            if (bccomp($qty, '0', 6) <= 0 || bccomp($qty, self::num((string) $b->staged), 6) > 0) {
                throw ValidationException::withMessages(["lines.{$i}.qty" => "Ship above zero and at most the {$b->staged} {$b->uom} staged for it."]);
            }
            array_push($legs, ...self::legs($type === self::REPLACEMENT ? 'SHIP_REPLACEMENT' : 'SHIP', (string) $b->location_id, $to, $b, $qty, $type, $line));
        }
        $vehicle = self::optionalText($data['vehicleNo'] ?? null);
        $driver = self::optionalText($data['driverName'] ?? null);

        return $this->answer($db, $this->postings->post($db, new PostingCommand('SHIPMENT', $plant, $key, $legs, note: self::optionalText($data['note'] ?? null),
            sourceType: 'customer', sourceId: $customer, requestHash: $hash),
            function (string $document) use ($db, $vehicle, $driver): void {
                $db->insert('insert into shipment_details (tenant_id, document_id, vehicle_no, driver_name) values ((select c.tenant from ctx_api.context() c), ?, ?, ?)',
                    [$document, $vehicle, $driver]);
            }));
    }

    /** The schedule line with its item, plant and unit, when the actor holds $permission in its plant (404 otherwise). */
    private function scheduleLine(EoraPostgresConnection $db, string $id, string $permission): stdClass
    {
        $id = strtolower($id);
        $s = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1 ? $db->selectOne(
            'select s.id, \'SCHEDULE_LINE\' as type, s.plant_id, s.status, trim_scale(s.required_qty)::text as required, ol.item_id, i.code as item_code, u.code as uom, u.decimals, p.company_id, h.customer_id
               from delivery_schedule_lines s join sales_order_lines ol on ol.id = s.so_line_id join items i on i.id = ol.item_id
               join sales_order_headers h on h.id=ol.sales_order_id
               join uoms u on u.id = s.uom_id join plants p on p.id = s.plant_id where s.id = ?',
            [$id],
        ) : null;
        if ($s === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->authorizer->authorize($db, $permission, Scope::plant((string) $s->plant_id, (string) $s->company_id));

        return $s;
    }

    /** The replacement obligation with its return, customer, item and unit, when the actor holds $permission in its plant (404 otherwise). */
    private function obligation(EoraPostgresConnection $db, string $id, string $permission): stdClass
    {
        $id = strtolower($id);
        $o = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1 ? $db->selectOne(
            "select o.id, 'REPLACEMENT' as type, o.plant_id, o.status, o.cancel_requested_by, trim_scale(o.qty)::text as required, o.need_date::text as need_date, o.item_id,
                    o.return_document_id, d.doc_no as return_no, i.code as item_code, i.name as item_name, u.code as uom, u.decimals, p.code as plant_code, p.company_id,
                    o.customer_id, c.code as customer_code, c.name as customer_name
               from replacement_obligations o join inventory_documents d on d.id = o.return_document_id join items i on i.id = o.item_id join uoms u on u.id = i.base_uom_id
               join customers c on c.id = o.customer_id join plants p on p.id = o.plant_id where o.id = ?",
            [$id],
        ) : null;
        if ($o === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->authorizer->authorize($db, $permission, Scope::plant((string) $o->plant_id, (string) $o->company_id));

        return $o;
    }

    /** Holds the obligation until commit; 409 unless it still owes goods and nobody asked to cancel it. */
    private function openObligation(EoraPostgresConnection $db, string $id): void
    {
        $o = $db->selectOne('select status, cancel_requested_by from replacement_obligations where id = ? for update', [$id]);
        if (! in_array($o?->status, ['OPEN', 'PARTIALLY_REPLACED'], true)) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Replacement not open', 'Only an open replacement gets FG allocated.');
        }
        if ($o->cancel_requested_by !== null) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Cancellation asked', 'A cancellation of this replacement is waiting for its decision.');
        }
    }

    /**
     * What a schedule line or obligation has allocated, staged and delivered, and what it still needs.
     *
     * @return array<string, mixed>
     */
    private function progress(EoraPostgresConnection $db, stdClass $s): array
    {
        $column = self::COLUMN[(string) $s->type];
        $sum = fn (string $place) => self::plain(self::num((string) $db->selectOne(
            "select coalesce(sum(m.qty_signed), 0)::text as q from inventory_movements m join locations l on l.id = m.location_id where m.{$column} = ? and l.location_type = ?", [$s->id, $place])->q));
        $allocations = $db->select(
            "select a.id, a.balance_id, l.code as location_code, lt.lot_no, trim_scale(a.qty)::text as qty, a.created_at
               from stock_allocations a join stock_balances b on b.id = a.balance_id join locations l on l.id = b.location_id left join lots lt on lt.id = b.lot_id
              where a.demand_type = ? and a.demand_id = ? and a.status = 'ACTIVE' order by lt.created_at nulls last, l.code",
            [$s->type, $s->id],
        );
        $staged = $db->select(
            "select b.id, l.code as location_code, lt.lot_no, trim_scale(sum(m.qty_signed))::text as qty
               from inventory_movements m join locations l on l.id = m.location_id and l.location_type = 'STAGING'
               join stock_balances b on b.location_id = m.location_id and b.item_id = m.item_id and b.lot_id is not distinct from m.lot_id and b.stock_status = 'UNRESTRICTED'
               left join lots lt on lt.id = m.lot_id
              where m.{$column} = ? group by b.id, l.code, lt.lot_no having sum(m.qty_signed) > 0 order by l.code, lt.lot_no",
            [$s->id],
        );
        $allocated = (string) $db->selectOne("select trim_scale(coalesce(sum(qty), 0))::text as q from stock_allocations where demand_type = ? and demand_id = ? and status = 'ACTIVE'", [$s->type, $s->id])->q;

        return [
            'allocatedQty' => $allocated, 'stagedQty' => $sum('STAGING'), 'deliveredQty' => $sum('V_CUSTOMER'), 'toAllocateQty' => self::plain($this->toAllocate($db, $s)),
            'allocations' => array_map(static fn (stdClass $a) => ['id' => (string) $a->id, 'stockLineId' => (string) $a->balance_id, 'locationCode' => (string) $a->location_code,
                'lotNo' => $a->lot_no, 'qty' => (string) $a->qty, 'createdAt' => (string) $a->created_at], $allocations),
            'staged' => array_map(static fn (stdClass $b) => ['stockLineId' => (string) $b->id, 'locationCode' => (string) $b->location_code, 'lotNo' => $b->lot_no,
                'qty' => (string) $b->qty], $staged),
        ];
    }

    /**
     * The FIFO proposal (oldest lot first, then location) of available FG for what a schedule line or obligation still needs.
     *
     * @return array<string, mixed>
     */
    private function fifo(EoraPostgresConnection $db, stdClass $s): array
    {
        $need = $this->toAllocate($db, $s);
        $rows = $db->select(
            "select b.id, b.location_id, l.code as location_code, b.lot_id, lt.lot_no,
                    trim_scale(b.qty - coalesce((select sum(a.qty) from stock_allocations a where a.balance_id = b.id and a.status = 'ACTIVE'), 0))::text as available
               from stock_balances b join locations l on l.id = b.location_id left join lots lt on lt.id = b.lot_id
              where b.plant_id = ? and b.item_id = ? and b.stock_status = 'UNRESTRICTED' and l.location_type = 'FG_WAREHOUSE' and l.status = 'ACTIVE'
                and (lt.owner_customer_id is null or lt.owner_customer_id = ?::uuid)
                and b.qty > coalesce((select sum(a.qty) from stock_allocations a where a.balance_id = b.id and a.status = 'ACTIVE'), 0)
              order by lt.created_at nulls last, lt.lot_no nulls last, l.code",
            [$s->plant_id, $s->item_id, $s->customer_id],
        );
        $left = $need;
        $lines = [];
        foreach ($rows as $r) {
            $take = bccomp($left, self::num((string) $r->available), 6) < 0 ? $left : self::num((string) $r->available);
            $lines[] = [
                'stockLineId' => (string) $r->id, 'locationId' => (string) $r->location_id, 'locationCode' => (string) $r->location_code,
                'lotId' => $r->lot_id, 'lotNo' => $r->lot_no, 'availableQty' => (string) $r->available,
                'proposedQty' => self::plain(bccomp($take, '0', 6) > 0 ? $take : '0'),
            ];
            $left = bccomp($left, $take, 6) > 0 ? bcsub($left, $take, 6) : '0';
        }

        return ['toAllocate' => self::plain($need), 'uomCode' => (string) $s->uom, 'lines' => $lines];
    }

    /** The staged stock line with its unit and what is staged there for the schedule line or obligation (422 otherwise). */
    private function stagedFor(EoraPostgresConnection $db, string $type, string $demand, string $stock, string $plant, string $field): stdClass
    {
        $column = self::COLUMN[$type];

        return $db->selectOne(
            "select b.location_id, b.item_id, b.lot_id, u.code as uom, u.decimals,
                    trim_scale(coalesce((select sum(m.qty_signed) from inventory_movements m where m.{$column} = ? and m.location_id = b.location_id
                                            and m.item_id = b.item_id and m.lot_id is not distinct from b.lot_id), 0))::text as staged
               from stock_balances b join locations l on l.id = b.location_id join items i on i.id = b.item_id join uoms u on u.id = i.base_uom_id
              where b.id = ? and b.plant_id = ? and l.location_type = 'STAGING' and b.stock_status = 'UNRESTRICTED'",
            [$demand, $stock, $plant],
        ) ?? throw ValidationException::withMessages([$field => 'Choose goods at a staging location of this plant.']);
    }

    /**
     * Both legs of a move of unrestricted goods serving a schedule line or an obligation.
     *
     * @param  numeric-string  $qty
     * @return list<PostingLeg>
     */
    private static function legs(string $code, string $from, string $to, stdClass $stock, string $qty, string $type, string $demand): array
    {
        $line = $type === self::SCHEDULE_LINE ? $demand : null;
        $obligation = $type === self::REPLACEMENT ? $demand : null;

        return [
            new PostingLeg($code, $from, (string) $stock->item_id, $stock->lot_id, 'UNRESTRICTED', '-'.$qty, scheduleLineId: $line, replacementObligationId: $obligation),
            new PostingLeg($code, $to, (string) $stock->item_id, $stock->lot_id, 'UNRESTRICTED', $qty, scheduleLineId: $line, replacementObligationId: $obligation),
        ];
    }

    /**
     * What the schedule line or obligation still needs allocated: required − (allocated + staged + delivered), never below zero.
     *
     * @return numeric-string
     */
    private function toAllocate(EoraPostgresConnection $db, stdClass $s): string
    {
        $committed = self::num((string) $db->selectOne(
            'select '.($s->type === self::REPLACEMENT ? 'eora_replacement_committed' : 'eora_schedule_line_committed').'((select c.tenant from ctx_api.context() c), ?)::text as q', [$s->id])->q);
        $need = bcsub(self::num((string) $s->required), $committed, 6);

        return bccomp($need, '0', 6) > 0 ? $need : '0';
    }

    private function allocation(EoraPostgresConnection $db, string $id, string $permission): stdClass
    {
        $id = strtolower($id);
        $a = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1 ? $db->selectOne(
            'select a.id, a.status, b.plant_id, p.company_id from stock_allocations a join stock_balances b on b.id = a.balance_id join plants p on p.id = b.plant_id
              where a.id = ? for update of a',
            [$id],
        ) : null;
        if ($a === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->authorizer->authorize($db, $permission, Scope::plant((string) $a->plant_id, (string) $a->company_id));

        return $a;
    }

    private function location(EoraPostgresConnection $db, string $plant, string $type, ?string $id, string $field): string
    {
        $row = $id !== null
            ? $db->selectOne("select id from locations where id = ? and plant_id = ? and location_type = ? and status = 'ACTIVE' for share", [strtolower($id), $plant, $type])
            : $db->selectOne("select id from locations where plant_id = ? and location_type = ? and status = 'ACTIVE' order by code limit 1 for share", [$plant, $type]);

        return (string) ($row ?? throw ValidationException::withMessages([$field => 'Choose an active '.strtolower(str_replace('_', ' ', $type)).' location of this plant.']))->id;
    }

    /** @return numeric-string */
    private static function num(mixed $value): string
    {
        return is_string($value) && is_numeric($value) ? $value : throw new LogicException('Not a quantity.');
    }

    private static function plain(string $qty): string
    {
        return str_contains($qty, '.') ? (rtrim(rtrim($qty, '0'), '.') ?: '0') : $qty;
    }

    private function plainOf(string $qty): string
    {
        return self::plain($qty);
    }
}
