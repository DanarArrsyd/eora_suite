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
use App\Platform\Access\SelfApproval;
use App\Platform\Approvals\Approvals;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Http\Concurrency;
use App\Platform\Messages\Message;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * Delivery → Customer Returns (A10, doc 45 §3.1–§3.4a, D-152).
 *
 * - Return (`delivery.customer_return.post`, DLV / FGW, Idempotency-Key, R-4): goods of one posted shipment and one item
 *   come back from the customer into a QC area of the plant as HOLD, lot and owner unchanged (R-3, D-135). Per lot (an
 *   item without lots: per item) at most what the shipment delivered minus what earlier returns brought back. What the
 *   schedule line delivered does not change (R-2). Reason codes R-7 (OTHER with a note).
 * - One replacement obligation per return (§3.2): the quantity owed, its need date (default today, changed by delivery /
 *   planning with `delivery.replacement.create`); cancelled when the customer wants no replacement — asked by delivery /
 *   planning, decided by a second person with `delivery.replacement.approve` (R-5, D-060).
 * - A wrong return is reversed through the usual reversal flow (§3.4a; the shipment only after its returns).
 */
final class CustomerReturnController
{
    use PostingRequests;

    public const array REASONS = ['RUST', 'DENT', 'DIMENSION', 'SURFACE', 'WRONG_ITEM', 'QTY_DIFF', 'OTHER'];

    private const string POST = 'delivery.customer_return.post';

    private const string VIEW = 'delivery.customer_return.view';

    private const string CHANGE = 'delivery.replacement.create';

    private const string APPROVE = 'delivery.replacement.approve';

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly InventoryPostingService $postings,
        private readonly AuditRecorder $audit,
        private readonly BusinessCalendar $calendar,
    ) {}

    /** What a posted shipment delivered per item and lot, what came back already and what may still come back. */
    public function returnable(string $shipment): JsonResponse
    {
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::POST);
        $s = $this->shipment($db, $shipment, self::POST, false);

        return response()->json(['data' => ['shipmentId' => (string) $s->id, 'code' => (string) $s->doc_no, 'customerId' => (string) $s->source_id,
            'customerCode' => (string) $s->customer_code, 'plantId' => (string) $s->plant_id, 'lines' => array_map(static fn (stdClass $r) => [
                'itemId' => (string) $r->item_id, 'itemCode' => (string) $r->item_code, 'itemName' => (string) $r->item_name,
                'lotId' => $r->lot_id === null ? null : (string) $r->lot_id, 'lotNo' => $r->lot_no === null ? null : (string) $r->lot_no,
                'uomCode' => (string) $r->uom, 'uomDecimals' => (int) $r->decimals,
                'shippedQty' => (string) $r->shipped, 'returnedQty' => (string) $r->returned, 'returnableQty' => (string) $r->returnable,
            ], $this->lines($db, (string) $s->id))]]);
    }

    /**
     * Post a customer return (Idempotency-Key header required): 201 when posted, 200 when the same request was posted
     * before under the key.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shipmentId' => ['required', 'uuid'],
            'itemId' => ['required', 'uuid'],
            'qcLocationId' => ['nullable', 'uuid'],
            'reasonCode' => ['required', Rule::in(CustomerReturnController::REASONS)],
            'reasonNote' => ['nullable', 'string', 'min:3', 'max:500'],
            'customerDocNo' => ['nullable', 'string', 'max:60'],
            'needDate' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.lotId' => ['nullable', 'uuid'],
            'lines.*.qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::POST);
        $hash = hash('sha256', json_encode(['CUSTOMER_RETURN', $data], JSON_THROW_ON_ERROR));
        $previous = $this->postings->claim($db, $key, $hash);
        if ($previous !== null) {
            return $this->answer($db, $previous);
        }
        // held until commit: two returns of one shipment are counted one after the other, and it is not reversed meanwhile
        $s = $this->shipment($db, $data['shipmentId'], self::POST, true);
        // returns of one shipment are counted one after the other; the database cap at commit is a backstop for other writers
        $db->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['customer-return:'.$s->id]);
        $plant = (string) $s->plant_id;
        $item = strtolower($data['itemId']);
        $reasonNote = self::optionalText($data['reasonNote'] ?? null);
        if ($data['reasonCode'] === 'OTHER' && $reasonNote === null) {
            throw ValidationException::withMessages(['reasonNote' => Message::of('reason.explainOther')]);
        }
        $available = [];
        $unit = null;
        foreach ($this->lines($db, (string) $s->id) as $r) {
            if ((string) $r->item_id === $item) {
                $available[(string) $r->lot_id] = $r;
                $unit = $r;
            }
        }
        if ($unit === null) {
            throw ValidationException::withMessages(['itemId' => Message::of('customerReturn.item')]);
        }
        $from = (string) ($db->selectOne("select id from locations where plant_id = ? and location_type = 'V_CUSTOMER'", [$plant])
            ?? throw DomainProblem::because(409, 'NO_VIRTUAL_LOCATION', Message::of('plant.noLocation', ['type' => 'V_CUSTOMER'])))->id;
        $to = $this->qcArea($db, $plant, $data['qcLocationId'] ?? null);
        $legs = [];
        $total = '0';
        foreach (array_values($data['lines']) as $i => $l) {
            $lot = isset($l['lotId']) ? strtolower((string) $l['lotId']) : '';
            $line = $available[$lot] ?? throw ValidationException::withMessages(["lines.{$i}.lotId" => Message::of($lot === '' ? 'customerReturn.chooseLot' : 'customerReturn.lotOfItem')]);
            unset($available[$lot]); // each lot once
            self::requireUnitPrecision($l['qty'], $line, "lines.{$i}.qty");
            $qty = self::num($l['qty']);
            if (bccomp($qty, '0', 6) <= 0 || bccomp($qty, self::num((string) $line->returnable), 6) > 0) {
                throw ValidationException::withMessages(["lines.{$i}.qty" => Message::of('customerReturn.qty', ['qty' => $line->returnable, 'unit' => $line->uom])]);
            }
            $total = bcadd($total, $qty, 6);
            $lotId = $lot === '' ? null : $lot;
            $legs[] = new PostingLeg('RETURN_FROM_CUSTOMER', $from, $item, $lotId, 'UNRESTRICTED', '-'.$qty);
            $legs[] = new PostingLeg('RETURN_FROM_CUSTOMER', $to, $item, $lotId, 'HOLD', $qty);
        }
        $today = $this->calendar->resolve($db, $plant, new DateTimeImmutable)->calendarDate;
        $need = $data['needDate'] ?? $today;
        $lines = $db->select('select distinct m.schedule_line_id from inventory_movements m where m.document_id = ? and m.item_id = ? and m.schedule_line_id is not null', [$s->id, $item]);
        $scheduleLine = count($lines) === 1 ? (string) $lines[0]->schedule_line_id : null;
        $customer = (string) $s->source_id;
        $docNo = self::optionalText($data['customerDocNo'] ?? null);

        return $this->answer($db, $this->postings->post($db, new PostingCommand('CUSTOMER_RETURN', $plant, $key, $legs, note: self::optionalText($data['note'] ?? null),
            sourceType: 'customer', sourceId: $customer, requestHash: $hash),
            function (string $document) use ($db, $plant, $customer, $s, $item, $data, $reasonNote, $docNo, $scheduleLine, $total, $need): void {
                $db->insert(
                    'insert into customer_returns (tenant_id, document_id, plant_id, customer_id, shipment_document_id, item_id, reason_code, reason_note, customer_doc_no)
                     values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$document, $plant, $customer, $s->id, $item, $data['reasonCode'], $reasonNote, $docNo],
                );
                $id = (string) $db->selectOne(
                    "insert into replacement_obligations (tenant_id, plant_id, customer_id, item_id, return_document_id, schedule_line_id, qty, need_date, status)
                     values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, 'OPEN') returning id",
                    [$plant, $customer, $item, $document, $scheduleLine, $total, $need],
                )->id;
                $this->audit->record($db, 'replacement_obligation.opened', 'replacement_obligation', $id, null,
                    (array) $db->selectOne('select * from replacement_obligations where id = ?', [$id]), [], $plant);
            }));
    }

    /** A customer return with its lines and its replacement obligation. */
    public function show(string $return): JsonResponse
    {
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::VIEW);
        $id = strtolower($return);
        $r = self::isUuid($id) ? $db->selectOne(
            'select d.id, d.doc_no, d.status, d.plant_id, p.code as plant_code, p.company_id, d.posted_at, up.display_name as posted_by, d.note,
                    r.reason_code, r.reason_note, r.customer_doc_no, c.id as customer_id, c.code as customer_code, c.name as customer_name,
                    s.id as shipment_id, s.doc_no as shipment_no, i.id as item_id, i.code as item_code, i.name as item_name, u.code as uom
               from customer_returns r join inventory_documents d on d.id = r.document_id join plants p on p.id = d.plant_id
               join customers c on c.id = r.customer_id join inventory_documents s on s.id = r.shipment_document_id
               join items i on i.id = r.item_id join uoms u on u.id = i.base_uom_id left join users up on up.id = d.posted_by
              where r.document_id = ?',
            [$id],
        ) : null;
        if ($r === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->authorizer->authorize($db, self::VIEW, Scope::plant((string) $r->plant_id, (string) $r->company_id));

        return response()->json(['data' => $this->returnView($db, $r)]);
    }

    /** Change the need date of an open obligation (If-Match). */
    public function update(Request $request, string $obligation): JsonResponse
    {
        $data = $request->validate(['needDate' => ['required', 'date_format:Y-m-d']]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $o = $this->obligation($db, $obligation, self::CHANGE);
        $this->requireOpen($o);
        $this->change($db, $o, $expected, 'need_date = ?', [$data['needDate']], 'replacement_obligation.updated');

        return $this->respondObligation($db, (string) $o->id);
    }

    /** Ask to cancel an open obligation the customer wants no replacement for (If-Match); a second person decides. */
    public function requestCancel(Request $request, string $obligation): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $o = $this->obligation($db, $obligation, self::CHANGE);
        $this->requireOpen($o);
        if ($o->cancel_requested_by !== null) {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('obligation.asked'));
        }
        if ((bool) $db->selectOne('select eora_replacement_committed(?, ?) > 0 as busy', [$o->tenant_id, $o->id])->busy) {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('obligation.underWay'));
        }
        $this->change($db, $o, $expected, 'cancel_reason = ?, cancel_requested_by = (select c.actor from ctx_api.context() c), cancel_requested_at = now()',
            [trim($data['reason'])], 'replacement_obligation.cancel_requested');

        return $this->respondObligation($db, (string) $o->id);
    }

    /** Cancel the obligation as asked (If-Match), by a second person (403 SOD_VIOLATION for who asked). */
    public function approveCancel(Request $request, string $obligation): JsonResponse
    {
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $o = $this->decidable($db, $obligation);
        $this->change($db, $o, $expected, "status = 'CANCELLED', cancel_decided_by = (select c.actor from ctx_api.context() c), cancel_decided_at = now()",
            [], 'replacement_obligation.cancelled');

        return $this->respondObligation($db, (string) $o->id);
    }

    /** Refuse the cancellation with the reason (If-Match): the obligation stays open, the request is cleared. */
    public function rejectCancel(Request $request, string $obligation): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $o = $this->decidable($db, $obligation);
        $this->change($db, $o, $expected, 'cancel_reason = null, cancel_requested_by = null, cancel_requested_at = null', [],
            'replacement_obligation.cancel_rejected', ['reason' => trim($data['reason'])]);
        app(Approvals::class)->cancellationRefused($db, (string) $o->cancel_requested_by, (string) $o->return_document_id,
            (string) $db->selectOne('select doc_no from inventory_documents where id = ?', [$o->return_document_id])->doc_no, trim($data['reason']));

        return $this->respondObligation($db, (string) $o->id);
    }

    /** @return list<stdClass> per item and lot of the shipment: shipped, returned by posted returns, still returnable */
    private function lines(EoraPostgresConnection $db, string $shipment): array
    {
        return array_values($db->select(
            "select m.item_id, i.code as item_code, i.name as item_name, m.lot_id, lt.lot_no, u.code as uom, u.decimals,
                    trim_scale(sum(m.qty_signed))::text as shipped, trim_scale(coalesce(rt.qty, 0))::text as returned,
                    trim_scale(greatest(sum(m.qty_signed) - coalesce(rt.qty, 0), 0))::text as returnable
               from inventory_movements m join locations l on l.id = m.location_id and l.location_type = 'V_CUSTOMER'
               join items i on i.id = m.item_id join uoms u on u.id = i.base_uom_id left join lots lt on lt.id = m.lot_id
               left join lateral (select -sum(x.qty_signed) as qty from customer_returns r join inventory_documents d on d.id = r.document_id and d.status = 'POSTED'
                                   join inventory_movements x on x.document_id = d.id and x.qty_signed < 0
                                  where r.shipment_document_id = m.document_id and x.item_id = m.item_id and x.lot_id is not distinct from m.lot_id) rt on true
              where m.document_id = ? and m.qty_signed > 0
              group by m.item_id, i.code, i.name, m.lot_id, lt.lot_no, u.code, u.decimals, rt.qty
              order by i.code, lt.lot_no nulls first",
            [$shipment],
        ));
    }

    /** The posted shipment, in a plant where the actor holds $permission (404 otherwise; 409 when reversed). */
    private function shipment(EoraPostgresConnection $db, string $id, string $permission, bool $lock): stdClass
    {
        $id = strtolower($id);
        $s = self::isUuid($id) ? $db->selectOne(
            "select d.id, d.doc_no, d.status, d.plant_id, d.source_id, p.company_id, c.code as customer_code from inventory_documents d
               join plants p on p.id = d.plant_id join customers c on c.id = d.source_id where d.id = ? and d.doc_type = 'SHIPMENT'".($lock ? ' for share of d' : ''),
            [$id],
        ) : null;
        if ($s === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->authorizer->authorize($db, $permission, Scope::plant((string) $s->plant_id, (string) $s->company_id));
        if ($s->status !== 'POSTED') {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('customerReturn.shipmentReversed', ['shipment' => $s->doc_no]));
        }

        return $s;
    }

    private function qcArea(EoraPostgresConnection $db, string $plant, ?string $id): string
    {
        $row = $id !== null
            ? $db->selectOne("select id from locations where id = ? and plant_id = ? and location_type = 'QC_AREA' and status = 'ACTIVE' for share", [strtolower($id), $plant])
            : $db->selectOne("select id from locations where plant_id = ? and location_type = 'QC_AREA' and status = 'ACTIVE' order by code limit 1 for share", [$plant]);

        return (string) ($row ?? throw ValidationException::withMessages(['qcLocationId' => Message::of('location.qcActive')]))->id;
    }

    /** The obligation, locked, when the actor holds $permission in its plant (404 otherwise). */
    private function obligation(EoraPostgresConnection $db, string $id, string $permission): stdClass
    {
        $id = strtolower($id);
        $o = self::isUuid($id) ? $db->selectOne(
            'select o.*, p.company_id from replacement_obligations o join plants p on p.id = o.plant_id where o.id = ? for update of o', [$id]) : null;
        if ($o === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->authorizer->authorize($db, $permission, Scope::plant((string) $o->plant_id, (string) $o->company_id));

        return $o;
    }

    private function decidable(EoraPostgresConnection $db, string $id): stdClass
    {
        $o = $this->obligation($db, $id, self::APPROVE);
        $this->requireOpen($o);
        if ($o->cancel_requested_by === null) {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('obligation.nothingAsked'));
        }
        // D-167: the Supervisor in single-operator mode decides their own request
        if ((string) $o->cancel_requested_by === (string) $db->selectOne('select c.actor from ctx_api.context() c')->actor && ! app(SelfApproval::class)->allowed($db)) {
            throw DomainProblem::because(403, 'SOD_VIOLATION', Message::of('obligation.secondPerson'));
        }

        return $o;
    }

    private function requireOpen(stdClass $o): void
    {
        if ($o->status !== 'OPEN') {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('obligation.notOpen'));
        }
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  array<string, mixed>  $context
     */
    private function change(EoraPostgresConnection $db, stdClass $o, int $expected, string $set, array $bindings, string $event, array $context = []): void
    {
        $before = (array) $db->selectOne('select * from replacement_obligations where id = ?', [$o->id]);
        if ($db->update("update replacement_obligations set {$set} where id = ? and version = ?", [...$bindings, $o->id, $expected]) === 0) {
            throw Concurrency::conflict();
        }
        $this->audit->record($db, $event, 'replacement_obligation', (string) $o->id, $before,
            (array) $db->selectOne('select * from replacement_obligations where id = ?', [$o->id]), $context, (string) $o->plant_id);
    }

    private function respondObligation(EoraPostgresConnection $db, string $id): JsonResponse
    {
        return response()->json(['data' => self::obligationView($db->selectOne(self::OBLIGATION.' where o.id = ?', [$id]) ?? throw new LogicException('Written row not visible.'))]);
    }

    private const string OBLIGATION = "select o.id, o.status, trim_scale(o.qty)::text as qty, o.need_date::text as need_date, o.version, o.cancel_reason,
                    trim_scale(coalesce((select sum(m.qty_signed) from inventory_movements m join locations l on l.id = m.location_id and l.location_type = 'V_CUSTOMER'
                                          where m.replacement_obligation_id = o.id), 0))::text as replaced,
                    o.cancel_requested_at, rq.display_name as cancel_requested_by_name, o.cancel_requested_by, o.cancel_decided_at, dc.display_name as cancel_decided_by_name
               from replacement_obligations o left join users rq on rq.id = o.cancel_requested_by left join users dc on dc.id = o.cancel_decided_by";

    /** @return array<string, mixed> */
    private static function obligationView(stdClass $o): array
    {
        return ['id' => (string) $o->id, 'status' => (string) $o->status, 'qty' => (string) $o->qty, 'replacedQty' => (string) $o->replaced, 'needDate' => (string) $o->need_date, 'version' => (int) $o->version,
            'cancelReason' => $o->cancel_reason, 'cancelRequestedById' => $o->cancel_requested_by === null ? null : (string) $o->cancel_requested_by,
            'cancelRequestedByName' => $o->cancel_requested_by_name, 'cancelRequestedAt' => $o->cancel_requested_at,
            'cancelDecidedByName' => $o->cancel_decided_by_name, 'cancelDecidedAt' => $o->cancel_decided_at];
    }

    /** @return array<string, mixed> */
    private function returnView(EoraPostgresConnection $db, stdClass $r): array
    {
        $o = $db->selectOne(self::OBLIGATION.' where o.return_document_id = ?', [$r->id]);

        return ['id' => (string) $r->id, 'code' => (string) $r->doc_no, 'status' => (string) $r->status, 'plantId' => (string) $r->plant_id, 'plantCode' => (string) $r->plant_code,
            'customerId' => (string) $r->customer_id, 'customerCode' => (string) $r->customer_code, 'customerName' => (string) $r->customer_name,
            'shipmentId' => (string) $r->shipment_id, 'shipmentCode' => (string) $r->shipment_no,
            'itemId' => (string) $r->item_id, 'itemCode' => (string) $r->item_code, 'itemName' => (string) $r->item_name, 'uomCode' => (string) $r->uom,
            'reasonCode' => (string) $r->reason_code, 'reasonNote' => $r->reason_note, 'customerDocNo' => $r->customer_doc_no, 'note' => $r->note,
            'postedAt' => $r->posted_at, 'postedByName' => $r->posted_by,
            'lines' => array_map(static fn (stdClass $l) => ['lotId' => $l->lot_id === null ? null : (string) $l->lot_id, 'lotNo' => $l->lot_no,
                'locationCode' => (string) $l->location_code, 'qty' => (string) $l->qty], $db->select(
                    'select m.lot_id, lt.lot_no, l.code as location_code, trim_scale(m.qty_signed)::text as qty from inventory_movements m
                       join locations l on l.id = m.location_id left join lots lt on lt.id = m.lot_id where m.document_id = ? and m.qty_signed > 0 order by m.leg_no',
                    [$r->id],
                )),
            'obligation' => $o === null ? null : self::obligationView($o)];
    }

    private static function isUuid(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1;
    }

    /** @return numeric-string */
    private static function num(mixed $value): string
    {
        return is_string($value) && is_numeric($value) ? $value : throw new LogicException('Not a quantity.');
    }
}
