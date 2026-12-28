<?php

declare(strict_types=1);

namespace App\Modules\Planning\Http;

use App\Modules\Planning\Queries\WorkOrdersQuery;
use App\Modules\Planning\Recovery\RecoveryCalculation;
use App\Modules\Planning\Routing\StageItems;
use App\Modules\Planning\Routing\StagePlan;
use App\Modules\Planning\Routing\StageRecipe;
use App\Modules\Production\Application\WorkOrderStages;
use App\Modules\Traceability\Variance\WorkOrderReconciler;
use App\Platform\Access\Authorizer;
use App\Platform\Access\Scope;
use App\Platform\Access\SelfApproval;
use App\Platform\Approvals\Approvals;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Http\Concurrency;
use App\Platform\Http\MasterWrites;
use App\Platform\Messages\Message;
use App\Platform\Outbox\OutboxPublisher;
use App\Platform\Query\QueryRunner;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * PPIC → Work Orders (doc 33 §1.2, D-107, D-109, G-MPS-6, BR-PLN-01, doc 16 §1): manual WOs outside MPS. Owner rules of
 * 2026-11-12: PPC drafts a WO for a finished item with a fixed planning-exception reason, optionally pegged to a firm
 * schedule line of the same plant and item (the WO quantity is free; demand never changes, D-034), and asks for release;
 * a second person with `planning.wo.approve` releases it or returns it with a reason, never the requester. Release
 * snapshots the approved BOM version and the approved version of the primary routing at the plant in force on the
 * plant's today (both required), the validated net weight and, per material line, the validated conversion profile
 * version when they exist (not blocking). Every write takes If-Match on the WO and is audited.
 */
final class WorkOrderController
{
    use MasterWrites;

    private const string VIEW = 'planning.wo.view';

    private const string CREATE = 'planning.wo.create';

    private const string SUBMIT = 'planning.wo.submit';

    private const string POST = 'planning.wo.post';

    private const string APPROVE = 'planning.wo.approve';

    /** G-MPS-6 planning-exception reasons (D-109; tenant configuration later); OTHER needs a note. */
    public const array REASONS = ['URGENT_ORDER', 'NO_MPS_YET', 'SAMPLE_TRIAL', 'NG_REPLACEMENT', 'OTHER'];

    /** Reasons a work order shows: the exceptions, PLANNED for one released from the plan (D-125), SPK for one made by Generate SPK (D-139), UNPLANNED for one made by an unplanned output report (D-162). */
    public const array ALL_REASONS = [...self::REASONS, 'PLANNED', 'SPK', 'UNPLANNED'];

    public const string QTY = '/^\d{1,14}(\.\d{1,6})?$/';

    /** Statuses a work order is closed from (D-117). */
    public const array CLOSABLE = ['RELEASED', 'IN_PROGRESS', 'ON_HOLD', 'PRODUCTION_COMPLETE'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditRecorder $audit,
        private readonly QueryRunner $rows,
        private readonly BusinessCalendar $calendar,
        private readonly OutboxPublisher $outbox,
        private readonly WorkOrderReconciler $reconciler,
        private readonly WorkOrderStages $stages,
    ) {}

    /** A new DRAFT WO; its number `WO-<plant>-<year>-NNNN` is taken now and never reused (D-049). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            'itemId' => ['required', 'uuid'],
            'qty' => ['required', 'string', 'regex:'.WorkOrderController::QTY],
            'dueDate' => ['required', 'date_format:Y-m-d'],
            'reasonCode' => ['required', Rule::in(WorkOrderController::REASONS)],
            'note' => ['nullable', 'string', 'max:500'],
            'scheduleLineId' => ['nullable', 'uuid'],
            'productionCustomerId' => ['nullable', 'uuid'],
        ]);

        return $this->createDraft($data);
    }

    /** @param array<string,mixed> $data */
    public function createDraft(array $data): JsonResponse
    {
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $plant = $db->selectOne('select id, code, company_id from plants where id = ?', [strtolower($data['plantId'])])
            ?? throw ValidationException::withMessages(['plantId' => 'Unknown plant.']);
        $this->authorizer->authorize($db, self::CREATE, Scope::plant((string) $plant->id, (string) $plant->company_id));
        $db->select('select pg_advisory_xact_lock(hashtextextended(?,0))', ['daily-recovery:'.$plant->id]);
        $fields = $this->checked($db, (string) $plant->id, $data);

        $year = (int) substr($this->today($db, (string) $plant->id), 0, 4);
        $number = (int) $db->selectOne(
            "insert into document_counters (tenant_id, plant_id, doc_type, year, last_no) values ((select c.tenant from ctx_api.context() c), ?, 'WORK_ORDER', ?, 1)
             on conflict (tenant_id, plant_id, doc_type, year) do update set last_no = document_counters.last_no + 1 returning last_no",
            [$plant->id, $year],
        )->last_no;
        $woNo = sprintf('WO-%s-%d-%04d', $plant->code, $year, $number);
        $id = (string) $db->selectOne(
            'insert into work_orders (tenant_id, plant_id, wo_no, item_id, uom_id, qty, due_date, reason_code, note, schedule_line_id, production_customer_id)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) returning id',
            [$plant->id, $woNo, $fields['item_id'], $fields['uom_id'], $fields['qty'], $fields['due_date'], $fields['reason_code'], $fields['note'], $fields['schedule_line_id'], $fields['production_customer_id']],
        )->id;
        $this->audit->record($db, 'work_order.created', 'work_order', $id, null, $this->state($db, 'work_orders', $id), ['woNo' => $woNo], (string) $plant->id);

        return $this->respondOrder($db, $id, 201, self::roundedFrom((string) $data['qty'], $fields));
    }

    /** One WO with its pegged schedule line, release snapshot and material lines (404 outside the reader's plants). */
    public function show(string $order): JsonResponse
    {
        $db = $this->db();

        return $this->respondOrder($db, (string) $this->visible($db, $order)->id);
    }

    /** Edit a DRAFT WO (If-Match); omitted fields stay. */
    public function updateDraft(Request $request, string $order): JsonResponse
    {
        $data = $request->validate([
            'itemId' => ['sometimes', 'uuid'],
            'qty' => ['sometimes', 'string', 'regex:'.WorkOrderController::QTY],
            'dueDate' => ['sometimes', 'date_format:Y-m-d'],
            'reasonCode' => ['sometimes', Rule::in(WorkOrderController::REASONS)],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'scheduleLineId' => ['sometimes', 'nullable', 'uuid'],
            'productionCustomerId' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $wo = $this->writable($db, $order, ['DRAFT']);
        $this->authorizer->authorize($db, self::CREATE, $this->plantScope($db, (string) $wo->plant_id));
        // a work order from the plan keeps its item and its source (D-125)
        if ($wo->mrp_order_id !== null) {
            if (isset($data['itemId']) && strtolower($data['itemId']) !== (string) $wo->item_id) {
                throw ValidationException::withMessages(['itemId' => 'A work order from the plan keeps its item.']);
            }
            if (isset($data['reasonCode'])) {
                throw ValidationException::withMessages(['reasonCode' => 'A work order from the plan has no planning-exception reason.']);
            }
            if (isset($data['qty'])) {
                $pair = $db->selectOne('select v.pairs_per_sheet from mrp_orders o join routing_versions v on v.id = o.paired_routing_version_id where o.id = ?', [$wo->mrp_order_id]);
                if ($pair !== null && bccomp(bcmod($data['qty'], (string) $pair->pairs_per_sheet, 6), '0', 6) !== 0) {
                    throw ValidationException::withMessages(['qty' => "Both parts are made together, {$pair->pairs_per_sheet} of each per cycle (sheet or stroke): enter a multiple of {$pair->pairs_per_sheet}."]);
                }
            }
        }
        $merged = [
            'itemId' => $data['itemId'] ?? $wo->item_id,
            'qty' => $data['qty'] ?? self::plain((string) $wo->qty),
            'dueDate' => $data['dueDate'] ?? $wo->due_date,
            'reasonCode' => $data['reasonCode'] ?? $wo->reason_code,
            'note' => array_key_exists('note', $data) ? $data['note'] : $wo->note,
            'scheduleLineId' => array_key_exists('scheduleLineId', $data) ? $data['scheduleLineId'] : $wo->schedule_line_id,
            'productionCustomerId' => array_key_exists('productionCustomerId', $data) ? $data['productionCustomerId'] : $wo->production_customer_id,
        ];
        $fields = $this->checked($db, (string) $wo->plant_id, $merged, isset($data['qty']) || isset($data['itemId']));
        $this->update($db, 'work_orders', 'work_order', (string) $wo->id, $expected, $fields, 'work_order.updated', (string) $wo->plant_id);

        return $this->respondOrder($db, (string) $wo->id, roundedFrom: self::roundedFrom((string) $merged['qty'], $fields));
    }

    /** DRAFT → SUBMITTED (If-Match): the requester asks a second person to release it. */
    public function submit(Request $request, string $order): JsonResponse
    {
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $wo = $this->writable($db, $order, ['DRAFT']);
        $this->authorizer->authorize($db, self::SUBMIT, $this->plantScope($db, (string) $wo->plant_id));
        $this->checked($db, (string) $wo->plant_id, ['itemId' => $wo->item_id, 'qty' => self::plain((string) $wo->qty), 'dueDate' => $wo->due_date,
            'reasonCode' => $wo->reason_code, 'note' => $wo->note, 'scheduleLineId' => $wo->schedule_line_id, 'productionCustomerId' => $wo->production_customer_id]);
        $this->transition($db, $wo, $expected, "status = 'SUBMITTED', submitted_by = ?, submitted_at = now(), return_reason = null", [$this->actor($db)], 'work_order.submitted');
        $this->outbox->publish($db, 'wo.release_requested', 'work_order', (string) $wo->id, ['plantId' => $wo->plant_id]);
        app(Approvals::class)->requested($db, 'work_order', (string) $wo->id); // D-129

        return $this->respondOrder($db, (string) $wo->id);
    }

    /** SUBMITTED → DRAFT by its requester (If-Match). */
    public function withdraw(Request $request, string $order): JsonResponse
    {
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $wo = $this->writable($db, $order, ['SUBMITTED']);
        $this->authorizer->authorize($db, self::SUBMIT, $this->plantScope($db, (string) $wo->plant_id));
        if ((string) $wo->submitted_by !== $this->actor($db)) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Not your request', 'Only the person who asked for the release withdraws it.');
        }
        $this->transition($db, $wo, $expected, "status = 'DRAFT', submitted_by = null, submitted_at = null", [], 'work_order.withdrawn');

        return $this->respondOrder($db, (string) $wo->id);
    }

    /** SUBMITTED → DRAFT with a reason, by an approver who is not the requester (If-Match). */
    public function returnToDraft(Request $request, string $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $wo = $this->writable($db, $order, ['SUBMITTED']);
        $this->authorizer->authorize($db, self::APPROVE, $this->plantScope($db, (string) $wo->plant_id));
        $this->refuseRequester($db, $wo);
        // told while the requester is still on the order (D-129)
        app(Approvals::class)->decided($db, 'work_order', (string) $wo->id, 'returned', trim($data['reason']));
        $this->transition($db, $wo, $expected, "status = 'DRAFT', submitted_by = null, submitted_at = null, return_reason = ?", [trim($data['reason'])], 'work_order.returned');
        $this->outbox->publish($db, 'wo.release_returned', 'work_order', (string) $wo->id, ['plantId' => $wo->plant_id]);

        return $this->respondOrder($db, (string) $wo->id);
    }

    /**
     * SUBMITTED → RELEASED by a second person (If-Match): snapshots the approved BOM and primary routing versions in
     * force today at the plant (409 WO_MASTER_MISSING without them), the validated (or retired but still in force that day, D-080) net weight and conversion profile
     * versions when there are, and writes the material lines (quantity × BOM gross quantity per piece).
     */
    public function release(Request $request, string $order): JsonResponse
    {
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $wo = $this->writable($db, $order, ['SUBMITTED']);
        $this->authorizer->authorize($db, self::APPROVE, $this->plantScope($db, (string) $wo->plant_id));
        $this->refuseRequester($db, $wo);
        $this->snapshotRelease($db, $wo, $expected);

        return $this->respondOrder($db, (string) $wo->id);
    }

    /**
     * Generate SPK (D-139 G-2) and the unplanned output report (D-162): a work order drafted with reason SPK or UNPLANNED
     * is asked for and released at once by who made it — no second person, no approval notice; the database checks the
     * generated record or the report and the maker's permission. Same snapshot as any release (BR-PLN-01).
     */
    public function releaseGenerated(EoraPostgresConnection $db, string $id): void
    {
        $wo = $db->selectOne('select w.*, w.due_date::text as due_date from work_orders w where w.id = ? for update', [$id]) ?? throw new LogicException('Generated WO not visible.');
        $this->transition($db, $wo, (int) $wo->version, "status = 'SUBMITTED', submitted_by = ?, submitted_at = now(), return_reason = null", [$this->actor($db)], 'work_order.submitted');
        $wo = $db->selectOne('select w.*, w.due_date::text as due_date from work_orders w where w.id = ?', [$id]) ?? throw new LogicException('Generated WO not visible.');
        $this->snapshotRelease($db, $wo, (int) $wo->version);
    }

    /** Generate SPK (D-139): a generated WO no SPK plans any more is cancelled while nothing was issued or run for it. */
    public function cancelGenerated(EoraPostgresConnection $db, string $id, string $reason): bool
    {
        $wo = $db->selectOne("select w.*, w.due_date::text as due_date from work_orders w where w.id = ? and w.reason_code = 'SPK' for update", [$id]);
        if ($wo === null || $wo->status !== 'RELEASED'
            || $db->selectOne("select 1 as posted from inventory_documents where doc_type = 'MAT_ISSUE' and status = 'POSTED' and source_id = ?", [$id]) !== null
            || $db->selectOne('select 1 as run from production_runs where work_order_id = ? limit 1', [$id]) !== null) {
            return false;
        }
        $this->transition($db, $wo, (int) $wo->version, "status = 'CANCELLED', cancelled_by = ?, cancelled_at = now(), cancel_reason = ?", [$this->actor($db), $reason], 'work_order.cancelled');
        $this->outbox->publish($db, 'wo.cancelled', 'work_order', (string) $wo->id, ['plantId' => $wo->plant_id]);

        return true;
    }

    /**
     * D-060: who asked for the release does not decide it (403 SOD_VIOLATION), except the Supervisor in single-operator
     * mode (D-167; the database records it as self-approved).
     */
    private function refuseRequester(EoraPostgresConnection $db, stdClass $wo): void
    {
        if ((string) $wo->submitted_by === $this->actor($db) && ! app(SelfApproval::class)->allowed($db)) {
            throw new DomainProblem(403, 'SOD_VIOLATION', 'Not allowed on your own request', 'A work order is released or returned by someone other than who asked for it.');
        }
    }

    /** SUBMITTED → RELEASED with the snapshot of the masters in force today (BR-PLN-01) and the material lines. */
    private function snapshotRelease(EoraPostgresConnection $db, stdClass $wo, int $expected): void
    {
        $today = $this->today($db, (string) $wo->plant_id);
        $bom = $db->selectOne(
            "select id, version_no from bom_versions where item_id = ? and status in ('APPROVED', 'SUPERSEDED')
                and effective_from <= ?::date and (effective_to is null or effective_to >= ?::date) order by effective_from desc limit 1",
            [$wo->item_id, $today, $today],
        );
        $routing = $db->selectOne(
            "select v.id, v.version_no, v.pairs_per_sheet, r.routing_code from routings r join routing_versions v on v.routing_id = r.id
              where r.plant_id = ? and r.item_id = ? and r.routing_kind = 'PRIMARY' and r.status = 'ACTIVE' and v.status in ('APPROVED', 'SUPERSEDED')
                and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date) order by v.effective_from desc limit 1",
            [$wo->plant_id, $wo->item_id, $today, $today],
        );
        if ($bom === null || $routing === null) {
            $missing = implode(' and no ', array_filter([$bom === null ? 'approved BOM version' : null, $routing === null ? 'approved primary routing version at this plant' : null]));
            throw new DomainProblem(409, 'WO_MASTER_MISSING', 'Engineering master missing', "The item has no {$missing} in force today ({$today}). Approve it in Master Data first.");
        }
        $planned = $wo->mrp_order_id === null ? null : $db->selectOne('select paired_routing_version_id from mrp_orders where id = ?', [$wo->mrp_order_id]);
        if ($planned !== null && $planned->paired_routing_version_id !== ($routing->pairs_per_sheet === null ? null : $routing->id)) {
            throw new DomainProblem(409, 'WO_MASTER_MISSING', 'Paired routing changed', 'Run MRP again with the routing now in force.');
        }
        if ($routing->pairs_per_sheet !== null && (bccomp(bcmod((string) $wo->qty, (string) $routing->pairs_per_sheet, 6), '0', 6) !== 0
            || $db->selectOne(
                "select 1 from bom_lines l join items i on i.id = l.component_item_id join uoms u on u.id = l.uom_id
                  where l.bom_version_id = ? having count(*) = 1 and bool_and(u.code in ('SHEET', 'KG') and u.id = i.base_uom_id and i.item_type = 'RAW')",
                [$bom->id],
            ) === null)) {
            // D-164 R-2: whole cycles (sheets, or coil strokes), one raw material in its base unit SHEET or KG
            throw new DomainProblem(409, 'WO_MASTER_MISSING', 'Paired output setup incomplete', 'Use a quantity of whole cycles and a BOM with one raw material in its base unit SHEET or KG (coil).');
        }
        $weight = $db->selectOne(
            "select id from item_weights where item_id = ? and status in ('VALIDATED', 'RETIRED') and effective_from <= ?::date and (effective_to is null or effective_to >= ?::date)
              order by effective_from desc limit 1",
            [$wo->item_id, $today, $today],
        );
        $this->transition(
            $db, $wo, $expected,
            "status = 'RELEASED', released_by = ?, released_at = now(), bom_version_id = ?, routing_version_id = ?, item_weight_id = ?",
            [$this->actor($db), $bom->id, $routing->id, $weight?->id],
            'work_order.released',
        );
        $needs = $this->stages->snapshot($db, (string) $wo->id, $today);
        $db->insert(
            "insert into work_order_materials (tenant_id, work_order_id, line_no, bom_line_id, component_item_id, uom_id, gross_qty_per, scrap_allowance, required_qty, pieces_per_sheet, conversion_profile_version_id, stage_id)
             select l.tenant_id, ?, l.line_no, l.id, l.component_item_id, l.uom_id, l.gross_qty_per, l.scrap_allowance,
                    -- D-173, D-174: what the plan of its process needs, in whole sheets
                    case when n.line is not null then n.required when v.pairs_per_sheet is null then round(?::numeric * l.gross_qty_per, 6)
                         when (select u.code from uoms u where u.id = l.uom_id) = 'SHEET' then w.qty / v.pairs_per_sheet
                         else round(w.qty / v.pairs_per_sheet * l.gross_qty_per, 6) end, n.per_sheet,
                    (select v.id from conversion_profile_versions v where v.profile_id = l.conversion_profile_id and v.status in ('VALIDATED', 'RETIRED')
                        and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date) order by v.effective_from desc limit 1),
                    -- D-173: the process its approved BOM-routing map names (not counted: the next counted one), else the first
                    (select s.id from work_order_stages s where s.work_order_id = w.id and s.op_seq >= coalesce((
                        select o.op_seq from bom_routing_maps mp join bom_routing_map_lines ml on ml.map_id = mp.id join routing_operations o on o.id = ml.routing_operation_id
                         where mp.bom_version_id = w.bom_version_id and mp.routing_version_id = w.routing_version_id and mp.status = 'APPROVED' and ml.bom_line_id = l.id limit 1), 0)
                      order by s.op_seq limit 1)
               from bom_lines l join work_orders w on w.bom_version_id = l.bom_version_id and w.id = ?
               left join unnest(?::uuid[], ?::numeric[], ?::numeric[]) as n (line, required, per_sheet) on n.line = l.id
               join routing_versions v on v.id = w.routing_version_id where l.bom_version_id = ? order by l.line_no",
            [$wo->id, (string) $wo->qty, $today, $today, $wo->id, '{'.implode(',', array_keys($needs)).'}', '{'.implode(',', array_column($needs, 'required')).'}',
                '{'.implode(',', array_map(static fn (array $n): string => $n['perSheet'] ?? 'NULL', $needs)).'}', $bom->id],
        );
        // D-173: the first process has no pieces to work on, so without a material no result could ever be entered
        $empty = $db->selectOne('select s.id, s.work_center_id from work_order_stages s where s.work_order_id = ? and s.stage_no = 1 and not exists (select 1 from work_order_materials m where m.stage_id = s.id)', [$wo->id]);
        if ($empty !== null) {
            throw DomainProblem::because(409, 'WO_MASTER_MISSING', Message::of('stage.noMaterial', ['process' => WorkOrderStages::at($db, (string) $wo->id, (string) $empty->work_center_id)[0]->processName]));
        }
        // the deferred database checks (every BOM line in the snapshot) run now, before the answer
        $db->statement('set constraints all immediate');
        $this->outbox->publish($db, 'wo.released', 'work_order', (string) $wo->id, ['plantId' => $wo->plant_id, 'itemId' => $wo->item_id]);
        app(Approvals::class)->decided($db, 'work_order', (string) $wo->id, 'approved'); // D-129: released
    }

    /**
     * Cancel with a reason (If-Match): a draft or a request with `planning.wo.create`, a released WO with
     * `planning.wo.post` while nothing was issued or run against it (doc 16 §1; issues and runs arrive in steps 3–4).
     */
    public function cancel(Request $request, string $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $wo = $this->writable($db, $order, ['DRAFT', 'SUBMITTED', 'RELEASED']);
        $this->authorizer->authorize($db, $wo->status === 'RELEASED' ? self::POST : self::CREATE, $this->plantScope($db, (string) $wo->plant_id));
        // doc 16: a released WO is cancelled only while no issue is posted for it (the database refuses it too)
        if ($db->selectOne("select 1 as posted from inventory_documents where doc_type = 'MAT_ISSUE' and status = 'POSTED' and source_id = ?", [$wo->id]) !== null) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Material issued',
                "Material is issued to {$wo->wo_no}. Return it and reverse its issues before cancelling the work order.");
        }
        $this->transition($db, $wo, $expected, "status = 'CANCELLED', cancelled_by = ?, cancelled_at = now(), cancel_reason = ?", [$this->actor($db), trim($data['reason'])], 'work_order.cancelled');
        $this->outbox->publish($db, 'wo.cancelled', 'work_order', (string) $wo->id, ['plantId' => $wo->plant_id]);

        return $this->respondOrder($db, (string) $wo->id);
    }

    /**
     * Close a released or in-production work order (If-Match required; BR-PLN-03, D-063, D-117): by a planner, once it has
     * no open run, no Material at Production left (returned, or closed by an approved exception) and no return or
     * exception still waiting. The database refuses it otherwise too.
     */
    public function close(Request $request, string $order): JsonResponse
    {
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $wo = $this->writable($db, $order, self::CLOSABLE);
        $this->authorizer->authorize($db, self::POST, $this->plantScope($db, (string) $wo->plant_id));
        foreach ($this->closeBlockers($db, (string) $wo->id) as $why) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Work order not closable', "{$wo->wo_no}: {$why}");
        }
        $this->transition($db, $wo, $expected, "status = 'CLOSED', closed_by = ?, closed_at = now()", [$this->actor($db)], 'work_order.closed');
        // M5-D7, D-145 C-5: the close reconciles the work order (FINAL when everything is measured and released)
        $this->reconciler->reconcile($db, (string) $wo->id);
        $this->outbox->publish($db, 'wo.closed', 'work_order', (string) $wo->id, ['plantId' => $wo->plant_id]);

        return $this->respondOrder($db, (string) $wo->id);
    }

    /**
     * An unplanned output report's work order stops at production complete once its run is closed (D-162, doc 49 U-9 as
     * decided 2026-12-15): no open run and nothing left at production; the database lets the reporter through for that work
     * order only. It is no supply for planning and its posting can still be reversed until the review.
     */
    public function completeReported(EoraPostgresConnection $db, string $id): void
    {
        $wo = $db->selectOne('select w.*, w.due_date::text as due_date from work_orders w where w.id = ? for update', [$id]) ?? throw new LogicException('Reported WO not visible.');
        foreach ($this->closeBlockers($db, $id, complete: true) as $why) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Work order not complete', "{$wo->wo_no}: {$why}");
        }
        $this->transition($db, $wo, (int) $wo->version, "status = 'PRODUCTION_COMPLETE'", [], 'work_order.production_complete');
        $this->outbox->publish($db, 'wo.production_complete', 'work_order', $id, ['plantId' => $wo->plant_id]);
    }

    /**
     * Close the work order of an unplanned output report on its accepted review (D-162): same blockers and reconciliation as
     * a planner's close; the database lets the reviewer through for that work order only.
     */
    public function closeReported(EoraPostgresConnection $db, string $id): void
    {
        $wo = $db->selectOne('select w.*, w.due_date::text as due_date from work_orders w where w.id = ? for update', [$id]) ?? throw new LogicException('Reported WO not visible.');
        foreach ($this->closeBlockers($db, $id) as $why) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Work order not closable', "{$wo->wo_no}: {$why}");
        }
        $this->transition($db, $wo, (int) $wo->version, "status = 'CLOSED', closed_by = ?, closed_at = now()", [$this->actor($db)], 'work_order.closed');
        $this->reconciler->reconcile($db, $id);
        $this->outbox->publish($db, 'wo.closed', 'work_order', $id, ['plantId' => $wo->plant_id]);
    }

    /**
     * What still keeps the work order open (BR-PLN-03): open runs, material left at production, a return or close
     * exception waiting.
     *
     * @return list<string>
     */
    private function closeBlockers(EoraPostgresConnection $db, string $id, bool $complete = false): array
    {
        $why = [];
        $runs = (int) $db->selectOne("select count(*) as n from production_runs where work_order_id = ? and status = 'OPEN'", [$id])->n;
        if ($runs > 0) {
            $why[] = "{$runs} production run(s) still open; close or cancel them first.";
        }
        if ($db->selectOne(
            "select 1 as ok from inventory_movements m join locations l on l.id = m.location_id and l.location_type = 'MAT_AT_PROD'
              where m.wo_id = ? group by m.location_id, m.item_id, m.lot_id having sum(m.qty_signed) <> 0 limit 1", [$id]) !== null) {
            $why[] = 'material is still at production; return it, or ask for a close exception.';
        }
        // production complete needs only the two above; a close also waits for what is decided about it
        if ($complete) {
            return $why;
        }
        // D-162 (4): an unplanned work order closes after its review and its correction
        $report = $db->selectOne(
            'select r.review_status, d.status as posting_status from unplanned_output_reports r left join inventory_documents d on d.id = r.posting_document_id where r.work_order_id = ?',
            [$id],
        );
        if ($report !== null && $report->review_status === 'PENDING') {
            $why[] = 'its unplanned output report waits for its review.';
        }
        if ($report !== null && $report->review_status === 'CORRECTION_NEEDED' && $report->posting_status === 'POSTED') {
            $why[] = 'its unplanned output report needs a correction; reverse its posting and post the correction first.';
        }
        if ($db->selectOne(
            "select 1 as ok from inventory_documents d where d.status = 'SUBMITTED'
                and ((d.doc_type = 'MAT_RETURN' and d.source_id = ?) or (d.doc_type = 'WO_CLOSE_EXCEPTION' and d.request -> 'legs' -> 0 ->> 'woId' = ?::text)
                     or (d.doc_type = 'REVERSAL' and exists (select 1 from inventory_documents o join production_runs r on r.id = o.source_id
                                                              join work_orders w on w.id = r.work_order_id and w.reason_code = 'UNPLANNED'
                                                              where o.id = d.reverses_document_id and o.doc_type = 'PRODUCTION_POSTING' and r.work_order_id = ?))) limit 1",
            [$id, $id, $id]) !== null) {
            $why[] = 'a return or close exception (or, for an unplanned work order, a reversal of its posting) is still waiting for its decision.';
        }

        return $why;
    }

    /**
     * The checked columns of a draft: an active finished item with its base unit, a quantity in that unit's decimals, a
     * due date today or later at the plant, a reason (OTHER with a note) and an optional firm schedule line of the same
     * plant and item.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function checked(EoraPostgresConnection $db, string $plant, array $data, bool $newQty = true): array
    {
        $item = $db->selectOne(
            'select i.id, i.item_type, i.status, i.base_uom_id, u.code as uom, u.decimals from items i join uoms u on u.id = i.base_uom_id where i.id = ?',
            [strtolower((string) $data['itemId'])],
        );
        if ($item === null || ! in_array($item->item_type, ['FINISHED', 'SEMI_FINISHED'], true) || $item->status !== 'ACTIVE') {
            throw ValidationException::withMessages(['itemId' => 'Choose an active finished or semi-finished item.']);
        }
        $qty = (string) $data['qty'];
        if (! is_numeric($qty) || bccomp($qty, '0', 6) <= 0) {
            throw ValidationException::withMessages(['qty' => 'Enter a quantity above zero.']);
        }
        $dot = strpos($qty, '.');
        if (($dot === false ? 0 : strlen(rtrim(substr($qty, $dot + 1), '0'))) > (int) $item->decimals) {
            throw ValidationException::withMessages(['qty' => (int) $item->decimals === 0 ? "Enter a whole number of {$item->uom}." : "Enter {$item->uom} with at most {$item->decimals} decimals."]);
        }
        $today = $this->today($db, $plant);
        if ($newQty && StageItems::enabled() && $data['reasonCode'] !== 'UNPLANNED') {
            // D-174: made for whole sheets when its last process uses them; the planner sees the quantity before the release
            $qty = RecoveryCalculation::plain(StagePlan::whole($qty, StageRecipe::inForce($db, $plant, (string) $item->id, $today)));
        }
        if ((string) $data['dueDate'] < $today) {
            throw ValidationException::withMessages(['dueDate' => "Choose today ({$today}) or a later day."]);
        }
        $note = self::optionalText($data['note'] ?? null);
        if ($data['reasonCode'] === 'OTHER' && mb_strlen((string) $note) < 3) {
            throw ValidationException::withMessages(['note' => 'Explain the work order when the reason is Other.']);
        }
        $customer = isset($data['productionCustomerId']) ? strtolower((string) $data['productionCustomerId']) : null;
        if ($customer !== null && $db->selectOne("select id from customers where id=? and status='ACTIVE'", [$customer]) === null) {
            throw ValidationException::withMessages(['productionCustomerId' => 'Choose an active production customer.']);
        }
        $schedule = null;
        if (($data['scheduleLineId'] ?? null) !== null) {
            $line = $db->selectOne(
                'select s.id, s.status, s.plant_id, l.item_id, h.customer_id from delivery_schedule_lines s join sales_order_lines l on l.id = s.so_line_id join sales_order_headers h on h.id=l.sales_order_id where s.id = ?',
                [strtolower((string) $data['scheduleLineId'])],
            );
            if ($line === null || (string) $line->plant_id !== $plant || (string) $line->item_id !== (string) $item->id
                || ! in_array($line->status, ['FIRM', 'PARTIALLY_FULFILLED'], true)) {
                throw ValidationException::withMessages(['scheduleLineId' => 'Choose a firm delivery of this item at this plant.']);
            }
            if ($customer !== null && $customer !== (string) $line->customer_id) {
                throw ValidationException::withMessages(['productionCustomerId' => 'Choose the customer of the selected delivery.']);
            }
            $schedule = (string) $line->id;
        }

        return ['item_id' => (string) $item->id, 'uom_id' => (string) $item->base_uom_id, 'qty' => $qty, 'due_date' => (string) $data['dueDate'],
            'reason_code' => (string) $data['reasonCode'], 'note' => $note, 'schedule_line_id' => $schedule, 'production_customer_id' => $customer];
    }

    /** @param  list<mixed>  $bindings */
    private function transition(EoraPostgresConnection $db, stdClass $wo, int $expected, string $set, array $bindings, string $action): void
    {
        $before = $this->state($db, 'work_orders', (string) $wo->id);
        if ($db->update("update work_orders set {$set} where id = ? and version = ?", [...$bindings, $wo->id, $expected]) === 0) {
            throw Concurrency::conflict();
        }
        $this->audit->record($db, $action, 'work_order', (string) $wo->id, $before, $this->state($db, 'work_orders', (string) $wo->id), [], (string) $wo->plant_id);
    }

    private function visible(EoraPostgresConnection $db, string $order, bool $lock = false): stdClass
    {
        $scopes = $this->authorizer->requireAnyOf($db, [self::VIEW, self::APPROVE]);
        $id = $this->existing($db, 'work_orders', $order);
        $wo = $db->selectOne('select w.*, w.due_date::text as due_date, p.company_id from work_orders w join plants p on p.id = w.plant_id where w.id = ?'.($lock ? ' for update of w' : ''), [$id])
            ?? throw new NotFoundHttpException;
        if (! array_filter($scopes, static fn (Scope $s) => $s->covers(Scope::plant((string) $wo->plant_id, (string) $wo->company_id)))) {
            throw new NotFoundHttpException;
        }

        return $wo;
    }

    /** @param  list<string>  $statuses */
    private function writable(EoraPostgresConnection $db, string $order, array $statuses): stdClass
    {
        $wo = $this->visible($db, $order, true);
        if (! in_array($wo->status, $statuses, true)) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Work order status does not allow this', 'This is possible on a '.strtolower(implode(' or ', $statuses)).' work order only.');
        }

        return $wo;
    }

    private function today(EoraPostgresConnection $db, string $plant): string
    {
        return $this->calendar->resolve($db, $plant, new DateTimeImmutable)->calendarDate;
    }

    private function actor(EoraPostgresConnection $db): string
    {
        return (string) $db->selectOne('select c.actor from ctx_api.context() c')->actor;
    }

    private static function plain(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }

    /** The WO (list representation) with its material lines; ETag = WO version. */
    /**
     * The quantity asked for, when whole sheets made it another one (D-174); the only thing `checked` changes in it.
     *
     * @param  array<string, mixed>  $fields
     */
    private static function roundedFrom(string $asked, array $fields): ?string
    {
        $made = $fields['qty'] ?? null;

        return is_numeric($asked) && is_string($made) && is_numeric($made) && bccomp($asked, $made, 6) !== 0 ? self::plain($asked) : null;
    }

    private function respondOrder(EoraPostgresConnection $db, string $id, int $status = 200, ?string $roundedFrom = null): JsonResponse
    {
        $row = $this->rows->find($db, new WorkOrdersQuery, $id) ?? throw new LogicException('Written row not visible.');
        // only in the answer of the save that rounded it
        $row['roundedFromQty'] = $roundedFrom;
        $pair = $db->selectOne(
            'select i.code, v.pairs_per_sheet from work_orders w left join mrp_orders mo on mo.id = w.mrp_order_id
               join routing_versions v on v.id = coalesce(w.routing_version_id, mo.paired_routing_version_id) join items i on i.id = v.paired_item_id
              where w.id = ?',
            [$id],
        );
        $row['pairedOutput'] = $pair === null ? null : ['itemCode' => (string) $pair->code, 'pairsPerSheet' => (int) $pair->pairs_per_sheet];
        $row['materials'] = array_map(static fn (stdClass $m) => [
            'lineNo' => (int) $m->line_no,
            'itemId' => (string) $m->component_item_id,
            'itemCode' => (string) $m->item_code,
            'itemName' => (string) $m->item_name,
            'uomCode' => (string) $m->uom_code,
            'grossQtyPer' => (string) $m->gross_qty_per,
            'requiredQty' => (string) $m->required_qty,
            // sheets only: how many pieces one gives; null when the BOM quantity is no whole number of pieces a sheet
            'piecesPerSheet' => $m->pieces_per_sheet === null ? null : (string) $m->pieces_per_sheet,
            'conversionProfileVersion' => $m->cp_version === null ? null : (int) $m->cp_version,
            // D-110: issued so far (issues less their reversals) and what is still at the work centers (less returns), in the
            // material's base unit — the unit the ledger posts in, which may differ from the BOM line's unit
            'issuedQty' => (string) $m->issued_qty,
            'atProductionQty' => (string) $m->at_production_qty,
            'baseUomCode' => (string) $m->base_uom_code,
            // D-173: the line of the process that uses it, the only one it is issued to; null without processes: any line
            'workCenterId' => $m->work_center_id === null ? null : (string) $m->work_center_id,
        ], $db->select(
            "select m.line_no, m.component_item_id, i.code as item_code, i.name as item_name, u.code as uom_code, trim_scale(m.gross_qty_per)::text as gross_qty_per,
                    trim_scale(m.required_qty)::text as required_qty, trim_scale(m.pieces_per_sheet)::text as pieces_per_sheet, v.version_no as cp_version,
                    trim_scale(coalesce(f.issued, 0))::text as issued_qty, trim_scale(coalesce(f.at_production, 0))::text as at_production_qty,
                    bu.code as base_uom_code, s.work_center_id
               from work_order_materials m left join work_order_stages s on s.id = m.stage_id join items i on i.id = m.component_item_id join uoms u on u.id = m.uom_id join uoms bu on bu.id = i.base_uom_id
               left join conversion_profile_versions v on v.id = m.conversion_profile_version_id
               left join lateral (select sum(g.qty_signed) filter (where g.movement_code = 'ISSUE_TO_PROD') as issued, sum(g.qty_signed) as at_production
                                    from inventory_movements g join locations gl on gl.id = g.location_id and gl.location_type = 'MAT_AT_PROD'
                                   where g.wo_id = m.work_order_id and g.item_id = m.component_item_id) f on true
              where m.work_order_id = ? order by m.line_no",
            [$id],
        ));
        // D-110: the work centers of the released routing, where its material is issued (first operation first)
        $row['workCenters'] = array_map(static fn (stdClass $w) => ['id' => (string) $w->id, 'code' => (string) $w->code, 'name' => (string) $w->name, 'opSeq' => (int) $w->op_seq],
            $db->select(
                'select wc.id, wc.code, wc.name, min(o.op_seq) as op_seq from work_orders w
                   join routing_operations o on o.routing_version_id = w.routing_version_id join work_centers wc on wc.id = o.work_center_id
                  where w.id = ? group by wc.id, wc.code, wc.name order by min(o.op_seq)',
                [$id],
            ));
        // D-173: what each counted process has to make, and what of its input comes from leftovers in a rack
        $row['stages'] = array_map(static fn (stdClass $s) => ['id' => (string) $s->id, 'no' => (int) $s->stage_no, 'processName' => (string) $s->process_name,
            'workCenterId' => (string) $s->work_center_id, 'workCenterCode' => (string) $s->work_center_code, 'outputItemCode' => $s->output_code === null ? null : (string) $s->output_code,
            'plannedQty' => (string) $s->planned_qty, 'fromStockQty' => (string) $s->from_stock_qty,
            // posted so far, and pieces of the process before that wait at its line
            'goodQty' => (string) $s->good_qty, 'ngQty' => (string) $s->ng_qty, 'atLineQty' => $s->at_line_qty === null ? null : (string) $s->at_line_qty], $db->select(
                'select s.id, s.stage_no, '.WorkOrderStages::NAME.' as process_name, s.work_center_id, wc.code as work_center_code, i.code as output_code,
                        trim_scale(coalesce(s.planned_qty, w.qty))::text as planned_qty, trim_scale(s.from_stock_qty)::text as from_stock_qty,
                        trim_scale(made.good)::text as good_qty, trim_scale(made.ng)::text as ng_qty,
                        case when p.id is not null then (select trim_scale(coalesce(sum(m.qty_signed), 0))::text from inventory_movements m join locations l on l.id = m.location_id and l.location_type = \'MAT_AT_PROD\'
                                                          where m.wo_id = s.work_order_id and m.item_id = p.output_item_id) end as at_line_qty
                   from work_order_stages s join work_orders w on w.id = s.work_order_id join routing_operations o on o.id = s.routing_operation_id join process_types t on t.id = o.process_type_id
                   join work_centers wc on wc.id = s.work_center_id left join items i on i.id = s.output_item_id
                   left join work_order_stages p on p.work_order_id = s.work_order_id and p.stage_no = s.stage_no - 1
                   cross join lateral (select coalesce(sum(m.qty_signed) filter (where m.movement_code = \'OUTPUT_GOOD\'), 0) as good,
                                              coalesce(sum(m.qty_signed) filter (where m.movement_code in (\'OUTPUT_NG_REWORK\', \'OUTPUT_NG_REJECT\')), 0) as ng
                                         from production_runs r join inventory_documents d on d.source_id = r.id and d.doc_type = \'PRODUCTION_POSTING\' and d.status = \'POSTED\'
                                         join inventory_movements m on m.document_id = d.id and m.qty_signed > 0 and m.item_id = coalesce(s.output_item_id, w.item_id)
                                        where r.stage_id = s.id) made
                  where s.work_order_id = ? order by s.stage_no',
                [$id],
            ));
        // pieces of a process it still has to fetch from a rack, at the work center that works on them
        $row['leftovers'] = array_map(static fn (stdClass $n) => ['itemId' => (string) $n->item_id, 'itemCode' => (string) $n->code, 'itemName' => (string) $n->name, 'uomCode' => (string) $n->uom,
            'workCenterId' => (string) $n->work_center_id, 'openQty' => (string) $n->open_qty], $db->select(
                'select n.item_id, i.code, i.name, u.code as uom, s.work_center_id, trim_scale(n.open_qty)::text as open_qty
                   from work_order_needs n join work_order_stages s on s.id = n.stage_id join items i on i.id = n.item_id join uoms u on u.id = n.uom_id
                  where n.work_order_id = ? and n.leftover and n.open_qty > 0 order by s.stage_no',
                [$id],
            ));
        $row['plantToday'] = $this->today($db, (string) $row['plantId']);
        // D-117: what still keeps it open, what is left at production, who closed it, and its latest close exception
        $row['closeBlockers'] = in_array($row['status'], self::CLOSABLE, true) ? $this->closeBlockers($db, $id) : [];
        $row['atProduction'] = array_map(static fn (stdClass $r) => ['locationCode' => (string) $r->location_code, 'itemCode' => (string) $r->item_code,
            'lotNo' => $r->lot_no, 'qty' => (string) $r->qty, 'uomCode' => (string) $r->uom], $db->select(
                "select l.code as location_code, i.code as item_code, lt.lot_no, trim_scale(sum(m.qty_signed))::text as qty, u.code as uom
                   from inventory_movements m join locations l on l.id = m.location_id and l.location_type = 'MAT_AT_PROD'
                   join items i on i.id = m.item_id join uoms u on u.id = i.base_uom_id left join lots lt on lt.id = m.lot_id
                  where m.wo_id = ? group by l.code, i.code, lt.lot_no, u.code having sum(m.qty_signed) <> 0 order by l.code, i.code, lt.lot_no",
                [$id],
            ));
        $closed = $db->selectOne('select w.closed_at, u.display_name from work_orders w left join users u on u.id = w.closed_by where w.id = ?', [$id]);
        $row['closedAt'] = $closed?->closed_at === null ? null : (new DateTimeImmutable((string) $closed->closed_at))->format(DATE_ATOM);
        $row['closedByName'] = $closed?->display_name;
        $exception = $db->selectOne(
            "select d.id, d.status, d.doc_no, d.note, d.reject_reason, coalesce(d.decided_at, d.posted_at, d.submitted_at) as at, d.requested_by, ur.display_name as requested_by_name,
                    ud.display_name as decided_by_name
               from inventory_documents d left join users ur on ur.id = d.requested_by left join users ud on ud.id = coalesce(d.decided_by, d.posted_by)
              where d.doc_type = 'WO_CLOSE_EXCEPTION' and d.request -> 'legs' -> 0 ->> 'woId' = ?::text order by d.submitted_at desc limit 1",
            [$id],
        );
        $row['closeException'] = $exception === null ? null : [
            'id' => (string) $exception->id, 'status' => (string) $exception->status, 'docNo' => $exception->doc_no, 'reason' => (string) $exception->note,
            'rejectReason' => $exception->reject_reason, 'requestedById' => (string) $exception->requested_by, 'requestedByName' => $exception->requested_by_name,
            'decidedByName' => $exception->decided_by_name, 'at' => (new DateTimeImmutable((string) $exception->at))->format(DATE_ATOM),
        ];

        return Concurrency::withVersion(response()->json(['data' => $row], $status), (int) $row['version']);
    }
}
