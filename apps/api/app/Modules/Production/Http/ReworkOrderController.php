<?php

declare(strict_types=1);

namespace App\Modules\Production\Http;

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Application\NgPlaces;
use App\Modules\Inventory\Application\StockOrigins;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Modules\Inventory\Http\PostingRequests;
use App\Modules\Inventory\Http\ReceiptController;
use App\Modules\Production\Application\WorkOrderStages;
use App\Modules\Quality\Http\QualityController;
use App\Platform\Access\Authorizer;
use App\Platform\Access\Scope;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Http\Concurrency;
use App\Platform\Messages\Message;
use App\Platform\Outbox\OutboxPublisher;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * Production → Rework Orders: repair before the final QC (A17, doc 54, D-165).
 *
 * - Order (`production.rework.create`: repair, production leader, quality supervisor; Idempotency-Key): a quantity of one
 *   REWORK stock line of an NG area that no open order asks for yet. Goods back from the customer have their own order.
 * - Result (`production.rework.post`: repair, production leader; Idempotency-Key, W-4): Good goes back to a QC area as
 *   PENDING_QC for the final QC, Reject to an NG area with its reason; the rest stays for the next result. The order is
 *   completed by its last piece. A wrong result is reversed through the usual reversal flow, which opens the order again.
 * - Cancel (`production.rework.create`, If-Match): gives up the rest; what was posted stays.
 */
final class ReworkOrderController
{
    use PostingRequests;

    private const string VIEW = 'production.rework.view';

    private const string CREATE = 'production.rework.create';

    private const string POST = 'production.rework.post';

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly InventoryPostingService $postings,
        private readonly BusinessCalendar $calendar,
        private readonly AuditRecorder $audit,
        private readonly OutboxPublisher $outbox,
    ) {}

    /**
     * Order the repair of part or all of one REWORK stock line (Idempotency-Key header required): 201 when made, 200 when
     * the same request was made before under the key.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'stockLineId' => ['required', 'uuid'],
            'qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $line = $db->selectOne(
            'select b.id, b.plant_id, b.location_id, b.item_id, b.lot_id, b.stock_status, l.location_type, u.code as uom, u.decimals, p.code as plant_code, p.company_id
               from stock_balances b join locations l on l.id = b.location_id join items i on i.id = b.item_id join uoms u on u.id = i.base_uom_id
               join plants p on p.id = b.plant_id where b.id = ?',
            [strtolower($data['stockLineId'])],
        ) ?? throw ValidationException::withMessages(['stockLineId' => Message::of('stock.unknownLine')]);
        $this->authorizer->authorize($db, self::CREATE, Scope::plant((string) $line->plant_id, (string) $line->company_id));
        $hash = hash('sha256', json_encode(['REWORK_ORDER', $data], JSON_THROW_ON_ERROR));

        $made = $this->postings->once($db, $key, 'production.rework_order', $hash, function () use ($db, $data, $line): array {
            if ($line->location_type !== 'NG_AREA' || $line->stock_status !== 'REWORK') {
                throw ValidationException::withMessages(['stockLineId' => Message::of('rework.goods')]);
            }
            self::requireUnitPrecision($data['qty'], $line, 'qty');
            // orders and decisions on this item and lot are counted one after the other
            StockOrigins::lock($db, (string) $line->item_id, $line->lot_id);
            $free = $db->selectOne(
                'select trim_scale(eora_rework_free(s.l, s.i, s.b, true))::text as returned, trim_scale(eora_rework_free(s.l, s.i, s.b, false))::text as production
                   from (select ?::uuid as l, ?::uuid as i, ?::uuid as b) s',
                [$line->location_id, $line->item_id, $line->lot_id],
            );
            // W-6: goods back from the customer are repaired on their own, first
            $returned = bccomp(self::num((string) $free->returned), '0', 6) > 0;
            $left = self::num((string) ($returned ? $free->returned : $free->production));
            if (bccomp(self::num($data['qty']), $left, 6) > 0) {
                throw ValidationException::withMessages(['qty' => match (true) {
                    $returned => Message::of('rework.returnedFirst', ['qty' => $left, 'unit' => $line->uom]),
                    bccomp($left, '0', 6) <= 0 => Message::of('rework.allOrdered'),
                    default => Message::of('rework.onlyFree', ['qty' => $left, 'unit' => $line->uom]),
                }]);
            }
            $plant = (string) $line->plant_id;
            $day = $this->calendar->resolve($db, $plant, new DateTimeImmutable((string) $db->selectOne('select now()::text as t')->t))->productionDate;
            $year = (int) substr($day, 0, 4);
            $number = (int) $db->selectOne(
                "insert into document_counters (tenant_id, plant_id, doc_type, year, last_no) values ((select c.tenant from ctx_api.context() c), ?, 'REWORK_ORDER', ?, 1)
                 on conflict (tenant_id, plant_id, doc_type, year) do update set last_no = document_counters.last_no + 1 returning last_no",
                [$plant, $year],
            )->last_no;
            $id = (string) $db->selectOne(
                "insert into rework_orders (tenant_id, plant_id, rwo_no, item_id, lot_id, location_id, qty, customer_return, status, note)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, 'OPEN', ?) returning id",
                [$plant, sprintf('RWO-%s-%d-%04d', $line->plant_code, $year, $number), $line->item_id, $line->lot_id, $line->location_id, $data['qty'],
                    $returned ? 'true' : 'false', self::optionalText($data['note'] ?? null)],
            )->id;
            $this->audit->record($db, 'rework_order.created', 'rework_order', $id, null, $this->row($db, $id), [], $plant);
            $this->outbox->publish($db, 'production.rework_ordered', 'rework_order', $id, ['plantId' => $plant]);

            return ['id' => $id];
        });

        return $this->respond($db, (string) $made['response']['id'], $made['replayed'] ? 200 : 201);
    }

    /** A rework order with its results. */
    public function show(string $order): JsonResponse
    {
        $db = $this->db();

        return $this->respond($db, (string) $this->order($db, $order, self::VIEW)->id, 200);
    }

    /**
     * Post what was repaired (Idempotency-Key header required): 201 when posted, 200 when the same request was posted
     * before under the key.
     */
    public function post(Request $request, string $order): JsonResponse
    {
        $data = $request->validate([
            // zero or absent: none of it; something must be repaired overall (checked below)
            'goodQty' => ['nullable', 'string', 'regex:'.ProductionController::MEASURED],
            'rejectQty' => ['nullable', 'string', 'regex:'.ProductionController::MEASURED],
            'rejectReasonCode' => ['nullable', Rule::in(QualityController::REASONS)],
            'rejectNote' => ['nullable', 'string', 'min:3', 'max:500'],
            'qcLocationId' => ['nullable', 'uuid'],
            'ngLocationId' => ['nullable', 'uuid'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $o = $this->order($db, $order, self::POST);
        $hash = hash('sha256', json_encode(['REWORK_POSTING', $o->id, $data], JSON_THROW_ON_ERROR));
        $previous = $this->postings->claim($db, $key, $hash);
        if ($previous !== null) {
            return $this->answer($db, $previous);
        }

        $good = self::num($data['goodQty'] ?? '0');
        $reject = self::num($data['rejectQty'] ?? '0');
        self::requireUnitPrecision($good, $o, 'goodQty');
        self::requireUnitPrecision($reject, $o, 'rejectQty');
        $total = bcadd($good, $reject, 6);
        if (bccomp($total, '0', 6) <= 0) {
            throw ValidationException::withMessages(['goodQty' => Message::of('rework.nothing')]);
        }
        $reason = $data['rejectReasonCode'] ?? null;
        $rejectNote = self::optionalText($data['rejectNote'] ?? null);
        if (bccomp($reject, '0', 6) > 0) {
            if ($reason === null) {
                throw ValidationException::withMessages(['rejectReasonCode' => Message::of('reason.choose')]);
            }
            if ($reason === 'OTHER' && mb_strlen((string) $rejectNote) < 3) {
                throw ValidationException::withMessages(['rejectNote' => Message::of('reason.explainOther')]);
            }
        } elseif ($reason !== null || $rejectNote !== null) {
            throw ValidationException::withMessages(['rejectQty' => Message::of('rework.rejectQty')]);
        }

        // one after the other per item and lot, then per order, until the posting commits
        StockOrigins::lock($db, (string) $o->item_id, $o->lot_id);
        $status = (string) $db->selectOne('select status from rework_orders where id = ? for update', [$o->id])->status;
        if ($status !== 'OPEN') {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('rework.closed', ['order' => $o->rwo_no, 'status' => $status]));
        }
        $now = $db->selectOne(
            "select trim_scale(o.qty - eora_rework_posted(o.id))::text as remaining,
                    trim_scale(case when o.customer_return then p.returned else p.balance - p.returned end)::text as there
               from rework_orders o cross join lateral eora_stock_pools(o.location_id, o.item_id, o.lot_id, 'REWORK') p where o.id = ?",
            [$o->id],
        );
        if (bccomp($total, self::num((string) $now->remaining), 6) > 0) {
            throw ValidationException::withMessages(['goodQty' => Message::of('rework.atMost', ['qty' => $now->remaining, 'unit' => $o->uom, 'order' => $o->rwo_no])]);
        }
        if (bccomp($total, self::num((string) $now->there), 6) > 0) {
            throw DomainProblem::because(409, 'INSUFFICIENT_STOCK', Message::of('rework.stillThere', ['qty' => $now->there, 'unit' => $o->uom]));
        }

        $plant = (string) $o->plant_id;
        $item = (string) $o->item_id;
        $legs = [new PostingLeg('REWORK_OUT', (string) $o->location_id, $item, $o->lot_id, 'REWORK', '-'.$total)];
        if (bccomp($good, '0', 6) > 0) {
            [$to, $wo] = $this->backToProcess($db, $o) ?? [null, null];
            $legs[] = $to === null
                ? new PostingLeg('REWORK_IN', $this->qcArea($db, $plant, $data['qcLocationId'] ?? null), $item, $o->lot_id, 'PENDING_QC', $good)
                : new PostingLeg('REWORK_IN', $to, $item, $o->lot_id, 'UNRESTRICTED', $good, woId: $wo);
        }
        if (bccomp($reject, '0', 6) > 0) {
            $legs[] = new PostingLeg('REWORK_IN', NgPlaces::reject($db, $plant, $data['ngLocationId'] ?? null), $item, $o->lot_id, 'REJECTED', $reject,
                reasonCode: $reason, reasonNote: $rejectNote);
        }
        $mark = StockOrigins::mark($db, (bool) $o->customer_return ? StockOrigins::RETURNED : StockOrigins::REPAIRED);
        $done = bccomp($total, self::num((string) $now->remaining), 6) === 0;

        return $this->answer($db, $this->postings->post($db, new PostingCommand('REWORK_POSTING', $plant, $key, $legs, note: self::optionalText($data['note'] ?? null),
            sourceType: 'rework_order', sourceId: (string) $o->id, requestHash: $hash),
            function (string $document) use ($db, $o, $mark, $done, $plant): void {
                $mark !== null && $mark($document);
                if ($done) {
                    $before = $this->row($db, (string) $o->id);
                    $db->update("update rework_orders set status = 'COMPLETED' where id = ?", [$o->id]);
                    $this->audit->record($db, 'rework_order.completed', 'rework_order', (string) $o->id, $before, $this->row($db, (string) $o->id), [], $plant);
                }
            }));
    }

    /**
     * Repaired pieces of a process go back to it, not to final QC (D-173 (4)): to the line of the process that works on
     * them while their work order runs, else to a materials rack. Null for anything else.
     *
     * @return ?array{string, ?string} the location and the work order
     */
    private function backToProcess(EoraPostgresConnection $db, stdClass $o): ?array
    {
        if ($db->selectOne('select 1 as ok from item_stages where stage_item_id = ?', [$o->item_id]) === null) {
            return null;
        }
        // the run that made the lot, or the lot it was split from
        $wo = $db->selectOne(
            "with recursive line(id) as (select ?::uuid union select l.parent_lot_id from lots l join line on l.id = line.id where l.parent_lot_id is not null)
             select r.work_order_id as id from inventory_movements m join line on line.id = m.lot_id join inventory_documents d on d.id = m.document_id and d.doc_type = 'PRODUCTION_POSTING'
               join production_runs r on r.id = d.source_id where m.item_id = ? and m.movement_code = 'OUTPUT_NG_REWORK' limit 1",
            [$o->lot_id, $o->item_id],
        );
        // held until the posting commits, so it does not close in between
        $running = $wo === null ? null : $db->selectOne("select id from work_orders where id = ? and status in ('RELEASED', 'IN_PROGRESS') for share", [$wo->id]);
        $stage = $running === null ? null : WorkOrderStages::using($db, (string) $running->id, (string) $o->item_id);
        if ($running !== null && $stage !== null) {
            $line = $db->selectOne("select id from locations where plant_id = ? and location_type = 'MAT_AT_PROD' and work_center_id = ?", [$o->plant_id, $stage->workCenterId]);

            return [(string) ($line ?? throw new LogicException('A work center has its line location.'))->id, (string) $running->id];
        }
        $rack = $db->selectOne("select id from locations where plant_id = ? and location_type = 'RM_WAREHOUSE' and status = 'ACTIVE' order by code limit 1 for share", [$o->plant_id])
            ?? throw ValidationException::withMessages(['goodQty' => Message::of('location.ofType', ['type' => 'RM_WAREHOUSE'])]);

        return [(string) $rack->id, null];
    }

    /** Give up what is left of an open rework order, with the reason (If-Match). */
    public function cancel(Request $request, string $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $o = $this->order($db, $order, self::CREATE);
        StockOrigins::lock($db, (string) $o->item_id, $o->lot_id);
        $before = $this->row($db, (string) $o->id, true);
        if ((int) $before['version'] !== $expected) {
            throw Concurrency::conflict();
        }
        if ($before['status'] !== 'OPEN') {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('rework.cancelOpen'));
        }
        $db->update("update rework_orders set status = 'CANCELLED', cancel_reason = ?, cancelled_by = (select c.actor from ctx_api.context() c), cancelled_at = now() where id = ?",
            [trim($data['reason']), $o->id]);
        $this->audit->record($db, 'rework_order.cancelled', 'rework_order', (string) $o->id, $before, $this->row($db, (string) $o->id), ['reason' => trim($data['reason'])], (string) $o->plant_id);
        $this->outbox->publish($db, 'production.rework_cancelled', 'rework_order', (string) $o->id, ['plantId' => $o->plant_id]);

        return $this->respond($db, (string) $o->id, 200);
    }

    /** The rework order, when the actor holds $permission in its plant (404 for anything else). */
    private function order(EoraPostgresConnection $db, string $id, string $permission): stdClass
    {
        $this->authorizer->requireAnywhere($db, $permission);
        $id = strtolower($id);
        $o = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1 ? $db->selectOne(
            'select o.id, o.rwo_no, o.plant_id, o.item_id, o.lot_id, o.location_id, o.customer_return, u.code as uom, u.decimals, p.company_id
               from rework_orders o join plants p on p.id = o.plant_id join items i on i.id = o.item_id join uoms u on u.id = i.base_uom_id where o.id = ?',
            [$id],
        ) : null;
        if ($o === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->authorizer->authorize($db, $permission, Scope::plant((string) $o->plant_id, (string) $o->company_id));

        return $o;
    }

    private function qcArea(EoraPostgresConnection $db, string $plant, ?string $id): string
    {
        $row = $id !== null
            ? $db->selectOne("select id from locations where id = ? and plant_id = ? and location_type = 'QC_AREA' and status = 'ACTIVE' for share", [strtolower($id), $plant])
            : $db->selectOne("select id from locations where plant_id = ? and location_type = 'QC_AREA' and status = 'ACTIVE' order by code limit 1 for share", [$plant]);

        return (string) ($row ?? throw ValidationException::withMessages(['qcLocationId' => Message::of('location.qcArea')]))->id;
    }

    /** @return array<string, mixed> */
    private function row(EoraPostgresConnection $db, string $id, bool $lock = false): array
    {
        return (array) $db->selectOne('select * from rework_orders where id = ?'.($lock ? ' for update' : ''), [$id]);
    }

    private function respond(EoraPostgresConnection $db, string $id, int $status): JsonResponse
    {
        $o = $db->selectOne(
            'select o.*, trim_scale(o.qty)::text as q, trim_scale(eora_rework_posted(o.id))::text as done, p.code as plant_code, i.code as item_code, i.name as item_name,
                    lt.lot_no, l.code as location_code, u.code as uom, u.decimals, uc.display_name as created_by_name, ux.display_name as cancelled_by_name
               from rework_orders o join plants p on p.id = o.plant_id join items i on i.id = o.item_id join uoms u on u.id = i.base_uom_id
               join locations l on l.id = o.location_id left join lots lt on lt.id = o.lot_id
               left join users uc on uc.id = o.created_by left join users ux on ux.id = o.cancelled_by where o.id = ?',
            [$id],
        );
        $results = $db->select(
            "select d.id, d.doc_no, d.status, d.production_date::text as production_date, d.posted_at, up.display_name as posted_by, d.note,
                    trim_scale(coalesce(sum(m.qty_signed) filter (where m.movement_code = 'REWORK_IN' and m.stock_status in ('PENDING_QC', 'UNRESTRICTED')), 0))::text as good,
                    max(l.code) filter (where m.movement_code = 'REWORK_IN' and m.stock_status in ('PENDING_QC', 'UNRESTRICTED')) as good_to,
                    trim_scale(coalesce(sum(m.qty_signed) filter (where m.movement_code = 'REWORK_IN' and m.stock_status = 'REJECTED'), 0))::text as reject,
                    max(m.reason_code) as reason_code, max(m.reason_note) as reason_note
               from inventory_documents d join inventory_movements m on m.document_id = d.id join locations l on l.id = m.location_id left join users up on up.id = d.posted_by
              where d.doc_type = 'REWORK_POSTING' and d.source_type = 'rework_order' and d.source_id = ? group by d.id, up.display_name order by d.posted_at, d.doc_no",
            [$id],
        );
        $done = self::num((string) $o->done);
        $open = $o->status === 'OPEN';

        return Concurrency::withVersion(response()->json(['data' => [
            'id' => (string) $o->id, 'code' => (string) $o->rwo_no, 'status' => (string) $o->status, 'plantId' => (string) $o->plant_id, 'plantCode' => (string) $o->plant_code,
            'itemId' => (string) $o->item_id, 'itemCode' => (string) $o->item_code, 'itemName' => (string) $o->item_name,
            'lotId' => $o->lot_id === null ? null : (string) $o->lot_id, 'lotNo' => $o->lot_no === null ? null : (string) $o->lot_no,
            'locationId' => (string) $o->location_id, 'locationCode' => (string) $o->location_code, 'uomCode' => (string) $o->uom, 'uomDecimals' => (int) $o->decimals,
            // pieces of a process go back to it, never to final QC (D-173 (4))
            'ofProcess' => $db->selectOne('select 1 as ok from item_stages where stage_item_id = ?', [$o->item_id]) !== null,
            'customerReturn' => (bool) $o->customer_return, 'qty' => (string) $o->q, 'postedQty' => (string) $o->done,
            'remainingQty' => $open ? (string) $db->selectOne('select trim_scale(?::numeric - ?::numeric)::text as r', [$o->q, $done])->r : '0',
            'note' => $o->note === null ? null : (string) $o->note, 'createdByName' => $o->created_by_name === null ? null : (string) $o->created_by_name,
            'createdAt' => (string) $o->created_at, 'cancelReason' => $o->cancel_reason === null ? null : (string) $o->cancel_reason,
            'cancelledByName' => $o->cancelled_by_name === null ? null : (string) $o->cancelled_by_name, 'cancelledAt' => $o->cancelled_at === null ? null : (string) $o->cancelled_at,
            'version' => (int) $o->version,
            'results' => array_map(static fn (stdClass $r) => [
                'documentId' => (string) $r->id, 'code' => (string) $r->doc_no, 'status' => (string) $r->status, 'productionDate' => (string) $r->production_date,
                // final QC, or for pieces of a process the line that uses them or a materials rack (D-173)
                'goodQty' => (string) $r->good, 'goodLocationCode' => $r->good_to === null ? null : (string) $r->good_to, 'rejectQty' => (string) $r->reject, 'rejectReasonCode' => $r->reason_code === null ? null : (string) $r->reason_code,
                'rejectNote' => $r->reason_note === null ? null : (string) $r->reason_note, 'note' => $r->note === null ? null : (string) $r->note,
                'postedByName' => $r->posted_by === null ? null : (string) $r->posted_by, 'postedAt' => (string) $r->posted_at,
            ], $results),
        ]], $status), (int) $o->version);
    }

    /** @return numeric-string */
    private static function num(string $value): string
    {
        return is_numeric($value) ? $value : throw new LogicException("Not a quantity: {$value}");
    }
}
