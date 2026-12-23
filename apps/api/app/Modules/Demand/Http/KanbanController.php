<?php

declare(strict_types=1);

namespace App\Modules\Demand\Http;

use App\Modules\Core\Queries\PartIdentity;
use App\Platform\Access\Authorizer;
use App\Platform\Access\Scope;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Http\MasterWrites;
use App\Platform\Messages\Message;
use App\Platform\Outbox\OutboxPublisher;
use App\Platform\Query\QueryRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * Demand → Kanban (D-171, doc 57 §4): the Delivery Schedule Lines of confirmed Sales Orders as a table of part × day. A row
 * is one active order line (part + customer PO, D-034), a cell what that line asks for on that day. Nothing is stored
 * besides the schedule lines: a save turns each changed cell into an added, revised (D-122) or cancelled line.
 */
final class KanbanController
{
    use MasterWrites;
    use SalesOrderWrites;

    private const string VIEW = 'demand.sales_order.view';

    private const string CREATE = 'demand.sales_order.create';

    private const string POST = 'demand.sales_order.post';

    /** A line without a delivery in the month stays listed this long, so the next kanban uses the same PO. */
    private const string RECENT = '3 months';

    private const int MAX_ROWS = 1000;

    /** Changed cells of one save: a month of 160 parts, about 15 seconds when all of them are revisions. */
    private const int MAX_CELLS = 5000;

    /** Cells named in one audit event, whose detail holds 4 kB: a whole month takes several events. */
    private const int AUDITED = 25;

    /** What shipments posted on schedule line `s`, net of reversals. */
    private const string DELIVERED = "coalesce((select sum(m.qty_signed) from inventory_movements m join locations ml on ml.id = m.location_id
                                                 where m.schedule_line_id = s.id and ml.location_type = 'V_CUSTOMER'), 0)";

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditRecorder $audit,
        // read by the shared write helpers of MasterWrites
        protected readonly QueryRunner $rows,
        private readonly BusinessCalendar $calendar,
        private readonly OutboxPublisher $outbox,
    ) {}

    /** The kanban of a month at a plant, of one customer or of all. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            'customerId' => ['nullable', 'uuid'],
            'month' => ['required', 'date_format:Y-m'],
        ]);
        $db = $this->db();
        $plant = $this->plant($db, $data['plantId'], self::VIEW);
        $from = $data['month'].'-01';
        $customer = isset($data['customerId']) ? strtolower($data['customerId']) : null;
        $lines = $db->select(
            "with sp as materialized (select x.item_id, string_agg(distinct m.name, ' + ' order by m.name) as spec
                                        from ".PartIdentity::materials()." x join items m on m.id = x.material_id where x.plant_id = ? group by 1)
             select l.id, h.id as order_id, h.so_no, c.id as customer_id, c.code as customer_code, l.customer_item_id, ci.customer_part_no, i.id as item_id, i.code as item_code,
                    i.name as item_name, sp.spec, u.code as uom_code, u.decimals, l.customer_po_no, l.customer_po_line
               from sales_order_lines l join sales_order_headers h on h.id = l.sales_order_id join customers c on c.id = l.customer_id
               join customer_items ci on ci.id = l.customer_item_id join items i on i.id = l.item_id join uoms u on u.id = l.uom_id left join sp on sp.item_id = i.id
              where l.plant_id = ? and (?::uuid is null or l.customer_id = ?::uuid) and l.status = 'ACTIVE' and h.status = 'CONFIRMED'
                and exists (select 1 from delivery_schedule_lines s where s.so_line_id = l.id
                               and (s.requirement_date >= ?::date - interval '".self::RECENT."' or s.status in ('FIRM', 'PARTIALLY_FULFILLED')))
              order by c.code, i.name, ci.customer_part_no, l.customer_po_no, l.customer_po_line limit ".(self::MAX_ROWS + 1),
            [$plant->id, $plant->id, $customer, $customer, $from],
        );
        $truncated = count($lines) > self::MAX_ROWS;
        $lines = array_slice($lines, 0, self::MAX_ROWS);
        $days = [];
        foreach ($lines === [] ? [] : $db->select(
            'select q.so_line_id, q.day, trim_scale(sum(q.qty))::text as qty, trim_scale(sum(q.delivered))::text as delivered
               from (select s.so_line_id, s.requirement_date::text as day, case when s.status = \'SUPERSEDED\' then d.qty else s.required_qty end as qty, d.qty as delivered
                       from delivery_schedule_lines s cross join lateral (select '.self::DELIVERED." as qty) d
                      where s.so_line_id = any (?::uuid[]) and s.status in ('FIRM', 'PARTIALLY_FULFILLED', 'FULFILLED', 'SUPERSEDED')
                        and s.requirement_date >= ?::date and s.requirement_date < ?::date + interval '1 month') q
              group by 1, 2 having sum(q.qty) > 0 order by 2",
            [self::uuids(array_column($lines, 'id')), $from, $from],
        ) as $d) {
            $days[(string) $d->so_line_id][] = ['date' => (string) $d->day, 'qty' => (string) $d->qty, 'deliveredQty' => (string) $d->delivered];
        }

        return response()->json(['data' => [
            'month' => $data['month'],
            // the first day that may still change: today at the plant (D-044)
            'plantToday' => $this->today($db, (string) $plant->id),
            'truncated' => $truncated,
            'rows' => array_map(static fn (stdClass $l): array => [
                'lineId' => (string) $l->id,
                'orderId' => (string) $l->order_id,
                'orderCode' => (string) $l->so_no,
                'customerId' => (string) $l->customer_id,
                'customerCode' => (string) $l->customer_code,
                'customerItemId' => (string) $l->customer_item_id,
                'customerPartNo' => (string) $l->customer_part_no,
                'itemId' => (string) $l->item_id,
                'itemCode' => (string) $l->item_code,
                'itemName' => (string) $l->item_name,
                'spec' => $l->spec === null ? null : (string) $l->spec,
                'uomCode' => (string) $l->uom_code,
                'uomDecimals' => (int) $l->decimals,
                'customerPoNo' => (string) $l->customer_po_no,
                'customerPoLine' => (string) $l->customer_po_line,
                'days' => $days[(string) $l->id] ?? [],
            ], $lines),
        ]]);
    }

    /**
     * Save changed cells, all or none. A cell names the quantity it had (`was`) and the quantity it should have (`qty`): one
     * already at `qty` stays as it is, so the same request twice gives the same demand; one that is at neither was changed
     * by someone else (409). A row is an order line (`lineId`), or a part with its customer PO number (R-7).
     */
    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*.lineId' => ['nullable', 'uuid'],
            'rows.*.customerItemId' => ['nullable', 'required_without:rows.*.lineId', 'uuid'],
            'rows.*.customerPoNo' => ['nullable', 'required_without:rows.*.lineId', 'string', 'max:40'],
            'rows.*.customerPoLine' => ['nullable', 'string', 'max:20'],
            'rows.*.cells' => ['required', 'array', 'min:1', 'max:31'],
            'rows.*.cells.*.date' => ['required', 'date_format:Y-m-d'],
            'rows.*.cells.*.was' => ['required', 'string', 'regex:'.SalesOrderController::QTY],
            'rows.*.cells.*.qty' => ['required', 'string', 'regex:'.SalesOrderController::QTY],
        ]);
        if (array_sum(array_map(static fn (array $r): int => count($r['cells']), $data['rows'])) > self::MAX_CELLS) {
            throw ValidationException::withMessages(['rows' => Message::of('kanban.tooMany', ['max' => self::MAX_CELLS])]);
        }
        $db = $this->db();
        $plant = $this->plant($db, $data['plantId'], self::POST);
        $reason = self::optionalText($data['reason'] ?? null);
        $today = $this->today($db, (string) $plant->id);
        /** @var array<string, list<Message>> $errors */
        $errors = [];

        if (array_filter($data['rows'], static fn (array $r): bool => ! isset($r['lineId'])) !== []) {
            // one save at a time opens order lines at a plant, so two people never open the same PO or part twice
            $db->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['kanban:'.$plant->id]);
        }
        [$known, $new] = $this->resolve($db, $plant, array_values($data['rows']), $errors);
        if ($new !== []) {
            $this->authorizer->authorize($db, self::CREATE, Scope::plant((string) $plant->id, (string) $plant->company_id));
        }
        $lines = $this->locked($db, (string) $plant->id, array_keys($known), $new);
        $state = $this->days($db, array_keys($known), $today);

        $changes = [];
        foreach ($known as $lineId => $cells) {
            $line = $lines[$lineId] ?? throw DomainProblem::because(409, 'KANBAN_CHANGED', Message::of('kanban.lineGone'));
            foreach ($cells as $date => $cell) {
                $change = $this->change($db, $line, (string) $date, $cell, $state[$lineId][$date] ?? [], $today, $errors);
                if ($change !== null) {
                    $changes[$lineId][] = $change;
                }
            }
        }
        $firm = array_filter(array_merge(...array_values($changes)), static fn (array $c): bool => $c['open'] !== []);
        if ($firm !== [] && $reason === null) {
            $errors['reason'][] = Message::of('kanban.reason');
        }
        $fresh = $this->freshLines($db, $plant, $new, $today, $errors);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $count = ['added' => 0, 'revised' => 0, 'cancelled' => 0];
        $log = [];
        $next = $this->nextNumbers($db, array_keys($changes));
        // what is added comes before what is cancelled, so a move between two days never closes the order line
        foreach ([false, true] as $cancelling) {
            foreach ($changes as $lineId => $list) {
                foreach ($list as $c) {
                    if (($c['open'] !== [] && bccomp($c['left'], '0', 6) === 0) !== $cancelling) {
                        continue;
                    }
                    $count[$this->apply($db, $lines[$lineId], $c, $next[$lineId], (string) $reason)]++;
                    $log[(string) $lines[$lineId]->sales_order_id][] = self::logged((int) $lines[$lineId]->line_no, $c['date'], $c['was'], $c['qty']);
                }
            }
        }
        $this->closeEmptyLines($db, array_keys($changes));
        $created = [];
        foreach ($fresh as $row) {
            $order = $this->orderFor($db, $plant, $row['mapping']->customer_id, $row['poNo'], $created);
            $no = (int) $db->selectOne('select coalesce(max(line_no), 0) + 1 as n from sales_order_lines where sales_order_id = ?', [$order->id])->n;
            $this->insertLine($db, $order, $no, $row, 'FIRM');
            foreach ($row['schedules'] as $s) {
                $count['added']++;
                $log[(string) $order->id][] = self::logged($no, $s['date'], '0', $s['qty']);
            }
        }
        foreach ($log as $orderId => $cells) {
            // the order's version moves with every change of its lines, as on its own page
            $db->update('update sales_order_headers set note = note where id = ?', [$orderId]);
            foreach (array_chunk($cells, self::AUDITED) as $part) {
                $this->audit->record($db, 'sales_order.kanban_saved', 'sales_order', (string) $orderId, null, null, ['reason' => $firm === [] ? null : $reason, 'cells' => $part], (string) $plant->id);
            }
            $this->outbox->publish($db, 'demand.schedule_changed', 'sales_order', (string) $orderId, ['plantId' => $plant->id, 'change' => 'KANBAN']);
        }

        return response()->json(['data' => [...$count, 'ordersCreated' => array_map(static fn (stdClass $o): string => (string) $o->so_no, array_values($created))]]);
    }

    private function plant(EoraPostgresConnection $db, string $id, string $permission): stdClass
    {
        $this->authorizer->requireAnywhere($db, $permission);
        $plant = $db->selectOne('select id, code, company_id from plants where id = ?', [strtolower($id)])
            ?? throw ValidationException::withMessages(['plantId' => Message::of('plant.unknown')]);
        $this->authorizer->authorize($db, $permission, Scope::plant((string) $plant->id, (string) $plant->company_id));

        return $plant;
    }

    /**
     * The request by order line, and the rows that need a new one. A part named with a PO number that already has an order
     * line at the plant is that line (R-7), so sending a new row twice never makes a second demand.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, list<Message>>  $errors
     * @return array{array<string, array<string, array{was: string, qty: string, at: string}>>, array<string, array{at: string, customerItemId: string, customerPoNo: string, customerPoLine: string|null, cells: array<string, array{was: string, qty: string, at: string}>}>}
     */
    private function resolve(EoraPostgresConnection $db, stdClass $plant, array $rows, array &$errors): array
    {
        $known = $new = [];
        foreach ($rows as $i => $row) {
            $lineId = isset($row['lineId']) ? strtolower((string) $row['lineId']) : null;
            $key = null;
            if ($lineId === null) {
                $item = strtolower((string) $row['customerItemId']);
                $po = trim((string) $row['customerPoNo']);
                $poLine = self::optionalText($row['customerPoLine'] ?? null);
                $found = $db->select(
                    "select l.id from sales_order_lines l join sales_order_headers h on h.id = l.sales_order_id
                      where l.plant_id = ? and l.customer_item_id = ? and upper(l.customer_po_no) = upper(?) and (?::text is null or upper(l.customer_po_line) = upper(?::text))
                        and l.status = 'ACTIVE' and h.status = 'CONFIRMED'",
                    [$plant->id, $item, $po, $poLine, $poLine],
                );
                if (count($found) > 1) {
                    $errors["rows.{$i}.customerPoLine"][] = Message::of('kanban.whichPoLine', ['po' => $po]);

                    continue;
                }
                $lineId = $found === [] ? null : (string) $found[0]->id;
                $key = $item.'|'.mb_strtoupper($po).'|'.mb_strtoupper((string) $poLine);
                if ($lineId === null) {
                    $new[$key] ??= ['at' => "rows.{$i}", 'customerItemId' => $item, 'customerPoNo' => $po, 'customerPoLine' => $poLine, 'cells' => []];
                }
            }
            foreach (array_values($row['cells']) as $j => $cell) {
                $date = (string) $cell['date'];
                $at = "rows.{$i}.cells.{$j}.qty";
                if ($lineId === null ? isset($new[$key]['cells'][$date]) : isset($known[$lineId][$date])) {
                    $errors[$at][] = Message::of('kanban.twice');

                    continue;
                }
                $entry = ['was' => (string) $cell['was'], 'qty' => (string) $cell['qty'], 'at' => $at];
                if ($lineId === null) {
                    $new[$key]['cells'][$date] = $entry;
                } else {
                    $known[$lineId][$date] = $entry;
                }
            }
        }

        return [$known, $new];
    }

    /**
     * The order lines of the save, their orders locked first and always in the same order.
     *
     * @param  list<string>  $ids
     * @param  array<string, array{customerPoNo: string, customerItemId: string}>  $new
     * @return array<string, stdClass>
     */
    private function locked(EoraPostgresConnection $db, string $plant, array $ids, array $new): array
    {
        $db->select(
            "select h.id from sales_order_headers h
              where h.plant_id = ? and h.status = 'CONFIRMED'
                and h.id in (select l.sales_order_id from sales_order_lines l where l.id = any (?::uuid[])
                             union select l.sales_order_id from sales_order_lines l join customer_items ci on ci.customer_id = l.customer_id
                                    where ci.id = any (?::uuid[]) and upper(l.customer_po_no) = any (?::text[]))
              order by h.id for update of h",
            [$plant, self::uuids($ids), self::uuids(array_column($new, 'customerItemId')), self::texts(array_map(static fn (array $n): string => mb_strtoupper($n['customerPoNo']), array_values($new)))],
        );
        $lines = [];
        foreach ($ids === [] ? [] : $db->select(
            "select l.id, l.sales_order_id, l.plant_id, l.line_no, l.uom_id, u.code as uom, u.decimals, h.so_no
               from sales_order_lines l join sales_order_headers h on h.id = l.sales_order_id join uoms u on u.id = l.uom_id
              where l.id = any (?::uuid[]) and l.plant_id = ? and l.status = 'ACTIVE' and h.status = 'CONFIRMED'",
            [self::uuids($ids), $plant],
        ) as $l) {
            $lines[(string) $l->id] = $l;
        }

        return $lines;
    }

    /**
     * The schedule lines of the order lines from today on, locked, by order line and day.
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, list<stdClass>>>
     */
    private function days(EoraPostgresConnection $db, array $ids, string $today): array
    {
        if ($ids === []) {
            return [];
        }
        // locked first and read in a statement of its own: a shipment posting meanwhile holds the line, and one statement that
        // waited for it would see the line's new status beside the delivered quantity of before (READ COMMITTED)
        $db->select("select s.id from delivery_schedule_lines s where s.so_line_id = any (?::uuid[]) and s.requirement_date >= ?::date order by s.id for update of s", [self::uuids($ids), $today]);
        $days = [];
        foreach ($db->select(
            'select s.id, s.so_line_id, s.requirement_date::text as day, s.status, s.revision, s.source_document_no, s.source_line_ref, s.required_qty::text as required, ('.self::DELIVERED.")::text as delivered
               from delivery_schedule_lines s
              where s.so_line_id = any (?::uuid[]) and s.requirement_date >= ?::date and s.status in ('FIRM', 'PARTIALLY_FULFILLED', 'FULFILLED', 'SUPERSEDED')
              order by s.id",
            [self::uuids($ids), $today],
        ) as $s) {
            $days[(string) $s->so_line_id][(string) $s->day][] = $s;
        }

        return $days;
    }

    /**
     * What a cell changes, or null when it is there already; what forbids it goes to `$errors`.
     *
     * @param  array{was: string, qty: string, at: string}  $cell
     * @param  list<stdClass>  $schedules  the day's lines
     * @param  array<string, list<Message>>  $errors
     * @return array{date: string, was: string, qty: string, left: numeric-string, open: list<stdClass>}|null
     */
    private function change(EoraPostgresConnection $db, stdClass $line, string $date, array $cell, array $schedules, string $today, array &$errors): ?array
    {
        if ($date < $today) {
            $errors[$cell['at']][] = Message::of('kanban.pastDay', ['today' => $today]);

            return null;
        }
        $total = $delivered = '0';
        $open = [];
        foreach ($schedules as $s) {
            $sent = self::decimal((string) $s->delivered);
            $delivered = bcadd($delivered, $sent, 6);
            $total = bcadd($total, $s->status === 'SUPERSEDED' ? $sent : self::decimal((string) $s->required), 6);
            if (in_array($s->status, ['FIRM', 'PARTIALLY_FULFILLED'], true)) {
                $open[] = $s;
            }
        }
        $qty = self::decimal($cell['qty']);
        if (bccomp($qty, $total, 6) === 0) {
            return null;
        }
        if (bccomp(self::decimal($cell['was']), $total, 6) !== 0) {
            throw DomainProblem::because(409, 'KANBAN_CHANGED', Message::of('kanban.changed', ['date' => $date, 'qty' => self::trimQty($total)]));
        }
        // nothing open means everything asked for was delivered, so only more can be asked
        if (bccomp($qty, $delivered, 6) < 0 || ($open === [] && bccomp($qty, $delivered, 6) <= 0)) {
            $errors[$cell['at']][] = Message::of('kanban.belowDelivered', ['qty' => self::trimQty($delivered)]);

            return null;
        }
        if (bccomp($qty, '0', 6) > 0) {
            try {
                $this->checkedSchedule(['requirementDate' => $date, 'qty' => $cell['qty']], $line, $today, '');
            } catch (ValidationException $e) {
                $errors[$cell['at']] = array_merge(...array_values($this->told($e)));

                return null;
            }
        }
        foreach ($open as $s) {
            // D-115: allocated or picked (staged) goods hold the line until they are released or put back
            $committed = (string) $db->selectOne('select eora_schedule_line_committed((select c.tenant from ctx_api.context() c), ?)::text as q', [$s->id])->q;
            if (bccomp(self::decimal($committed), self::decimal((string) $s->delivered), 6) > 0) {
                $errors[$cell['at']][] = Message::of('kanban.allocated');

                return null;
            }
        }

        return ['date' => $date, 'was' => self::trimQty($total), 'qty' => self::trimQty($qty), 'left' => bcsub($qty, $delivered, 6), 'open' => $open];
    }

    /**
     * Writes one change: a new line, a revision of the day's open lines, or their end.
     *
     * @param  array{date: string, was: string, qty: string, left: numeric-string, open: list<stdClass>}  $c
     * @return 'added'|'revised'|'cancelled'
     */
    private function apply(EoraPostgresConnection $db, stdClass $line, array $c, int &$next, string $reason): string
    {
        if ($c['open'] === []) {
            $this->insertSchedule($db, $line, (string) $line->id, (int) $line->line_no, (string) $line->uom_id, $next++, ['date' => $c['date'], 'qty' => $c['left']], 'FIRM');

            return 'added';
        }
        if (bccomp($c['left'], '0', 6) === 0) {
            $closed = false;
            foreach ($c['open'] as $s) {
                if (bccomp(self::decimal((string) $s->delivered), '0', 6) > 0) {
                    // nothing left to deliver: the line keeps what it delivered and has no successor (migration 008300)
                    $db->update("update delivery_schedule_lines set status = 'SUPERSEDED' where id = ?", [$s->id]);
                    $closed = true;
                } else {
                    $db->update("update delivery_schedule_lines set status = 'CANCELLED', cancelled_at = now(), cancelled_by = ?, cancel_reason = ? where id = ?", [$this->actor($db), $reason, $s->id]);
                }
            }

            return $closed ? 'revised' : 'cancelled';
        }
        // one line carries the day's outstanding on: the first line's reference, the next revision of all it replaces (D-122)
        $id = (string) $db->selectOne(
            "insert into delivery_schedule_lines (tenant_id, so_line_id, plant_id, schedule_no, schedule_type, source_document_type, source_document_no, source_line_ref,
                                                  requirement_date, required_qty, uom_id, status, revision)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, 'MANUAL', 'SALES_ORDER', ?, ?, ?, ?, ?, 'FIRM', ?) returning id",
            [$line->id, $line->plant_id, $next++, $c['open'][0]->source_document_no, $c['open'][0]->source_line_ref, $c['date'], $c['left'], $line->uom_id,
                max(array_map(static fn (stdClass $s): int => (int) $s->revision, $c['open'])) + 1],
        )->id;
        $room = $c['left'];
        foreach ($c['open'] as $s) {
            $db->update("update delivery_schedule_lines set status = 'SUPERSEDED', superseded_by = ? where id = ?", [$id, $s->id]);
            $was = bcsub(self::decimal((string) $s->required), self::decimal((string) $s->delivered), 6);
            $moved = bccomp($was, $room, 6) < 0 ? $was : $room;
            if (bccomp($moved, '0', 6) > 0) {
                $db->insert('insert into schedule_reallocations (tenant_id, from_line_id, to_line_id, qty, reason) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?)', [$s->id, $id, $moved, $reason]);
                $room = bcsub($room, $moved, 6);
            }
        }

        return 'revised';
    }

    /**
     * The rows of parts without an order line for their PO, checked as the order page checks a line.
     *
     * @param  array<string, array{at: string, customerItemId: string, customerPoNo: string, customerPoLine: string|null, cells: array<string, array{was: string, qty: string, at: string}>}>  $new
     * @param  array<string, list<Message>>  $errors
     * @return list<array{mapping: stdClass, poNo: string, poLine: string, schedules: list<array{date: string, qty: string}>}>
     */
    private function freshLines(EoraPostgresConnection $db, stdClass $plant, array $new, string $today, array &$errors): array
    {
        $fresh = $taken = [];
        foreach ($new as $row) {
            $cells = array_filter($row['cells'], static fn (array $c): bool => bccomp(self::decimal($c['qty']), '0', 6) > 0);
            foreach ($row['cells'] as $date => $cell) {
                if (bccomp(self::decimal($cell['was']), '0', 6) !== 0) {
                    throw DomainProblem::because(409, 'KANBAN_CHANGED', Message::of('kanban.changed', ['date' => (string) $date, 'qty' => '0']));
                }
            }
            if ($cells === []) {
                continue;
            }
            $part = $db->selectOne('select customer_id, customer_part_no from customer_items where id = ?', [$row['customerItemId']]);
            $poLine = $row['customerPoLine'] ?? (string) $part?->customer_part_no;
            if (mb_strlen($poLine) > 20) {
                $errors["{$row['at']}.customerPoLine"][] = Message::of('order.poLine');

                continue;
            }
            // two parts of a customer may share a part number: on one PO each needs its own PO line
            $reference = mb_strtoupper(($part === null ? '' : $part->customer_id).'|'.$row['customerPoNo'].'|'.trim($poLine));
            if (isset($taken[$reference])) {
                $errors["{$row['at']}.customerPoLine"][] = Message::of('kanban.poLineTaken', ['po' => $row['customerPoNo'], 'line' => $poLine]);

                continue;
            }
            $taken[$reference] = true;
            $fields = ['customerItemId' => $row['customerItemId'], 'customerPoNo' => $row['customerPoNo'], 'customerPoLine' => $poLine,
                'schedules' => array_map(static fn (string $d, array $c): array => ['requirementDate' => $d, 'qty' => $c['qty']], array_keys($cells), array_values($cells))];
            try {
                // the mapping's own customer: a part unknown here fails as one of another customer
                $fresh[] = $this->checkedLine($db, (object) ['id' => null, 'customer_id' => $part === null ? '' : $part->customer_id], $fields, $row['at'], $today, false);
            } catch (ValidationException $e) {
                foreach ($this->told($e) as $field => $messages) {
                    // the shared check numbers the filled days; the table shows the message in the day's cell
                    $day = preg_match('/\.schedules\.(\d+)\./', $field, $m) === 1 ? (array_values($cells)[(int) $m[1]]['at'] ?? $field) : $field;
                    $errors[$day] = [...$errors[$day] ?? [], ...$messages];
                }
            }
        }

        return $fresh;
    }

    /**
     * The confirmed order a new line joins: the customer's order that already carries this PO, else a new one.
     *
     * @param  array<string, stdClass>  $created  orders opened in this save, by customer and PO
     */
    private function orderFor(EoraPostgresConnection $db, stdClass $plant, string $customer, string $po, array &$created): stdClass
    {
        $key = $customer.'|'.mb_strtoupper($po);
        if (isset($created[$key])) {
            return $created[$key];
        }
        $columns = 'h.id, h.so_no, h.customer_id, h.plant_id';
        $order = $db->selectOne(
            "select {$columns} from sales_order_headers h where h.plant_id = ? and h.customer_id = ? and h.status = 'CONFIRMED'
                and exists (select 1 from sales_order_lines l where l.sales_order_id = h.id and l.status = 'ACTIVE' and upper(l.customer_po_no) = upper(?))
              order by h.created_at desc, h.id desc limit 1 for update of h",
            [$plant->id, $customer, $po],
        );
        if ($order !== null) {
            return $order;
        }
        if ($db->selectOne("select 1 as ok from customers where id = ? and status = 'ACTIVE'", [$customer]) === null) {
            throw ValidationException::withMessages(['customerId' => Message::of('customer.active')]);
        }
        $id = $this->openOrder($db, $plant, $customer, null);
        $before = $this->state($db, 'sales_order_headers', $id);
        $db->update("update sales_order_headers set status = 'CONFIRMED', confirmed_at = now(), confirmed_by = ? where id = ?", [$this->actor($db), $id]);
        $this->audit->record($db, 'sales_order.confirmed', 'sales_order', $id, $before, $this->state($db, 'sales_order_headers', $id), [], (string) $plant->id);

        $opened = $db->selectOne("select {$columns} from sales_order_headers h where h.id = ?", [$id]);

        return $created[$key] = $opened instanceof stdClass ? $opened : throw new LogicException('Written order not visible.');
    }

    /**
     * The next schedule number of each order line.
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    private function nextNumbers(EoraPostgresConnection $db, array $ids): array
    {
        $next = array_fill_keys($ids, 1);
        foreach ($ids === [] ? [] : $db->select('select so_line_id, max(schedule_no) + 1 as n from delivery_schedule_lines where so_line_id = any (?::uuid[]) group by 1', [self::uuids($ids)]) as $r) {
            $next[(string) $r->so_line_id] = (int) $r->n;
        }

        return $next;
    }

    /**
     * An order line whose deliveries are all cancelled is cancelled too, as on the order page: its customer PO line is free.
     *
     * @param  list<string>  $ids
     */
    private function closeEmptyLines(EoraPostgresConnection $db, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $db->update(
            "update sales_order_lines l set status = 'CANCELLED' where l.id = any (?::uuid[]) and l.status = 'ACTIVE'
                and not exists (select 1 from delivery_schedule_lines s where s.so_line_id = l.id and s.status <> 'CANCELLED'
                                   and not (s.status = 'SUPERSEDED' and ".self::DELIVERED.' = 0))',
            [self::uuids($ids)],
        );
    }

    private static function logged(int $line, string $date, string $from, string $to): string
    {
        return "line {$line} {$date}: {$from} > {$to}";
    }

    /** @return array<string, list<Message>> the messages of a refused check, by field */
    private function told(ValidationException $e): array
    {
        /** @var array<string, list<Message>> $messages */
        $messages = $e->validator->errors()->getMessages();

        return $messages;
    }

    /** @param  array<int, mixed>  $ids */
    private static function uuids(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }

    /** @param  list<string>  $texts */
    private static function texts(array $texts): string
    {
        return '{'.implode(',', array_map(static fn (string $t): string => '"'.addcslashes($t, '"\\').'"', $texts)).'}';
    }
}
