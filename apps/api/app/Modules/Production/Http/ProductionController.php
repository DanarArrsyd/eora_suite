<?php

declare(strict_types=1);

namespace App\Modules\Production\Http;

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Application\LotNumbers;
use App\Modules\Inventory\Application\MaterialOwnership;
use App\Modules\Inventory\Application\NgPlaces;
use App\Modules\Inventory\Contracts\GenealogyLink;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Modules\Inventory\Contracts\PostingResult;
use App\Modules\Inventory\Http\ReceiptController;
use App\Modules\Production\Application\CountDifferences;
use App\Modules\Production\Application\Stage;
use App\Modules\Production\Application\WorkOrderStages;
use App\Modules\Production\Queries\ProductionRunsQuery;
use App\Modules\Traceability\Application\ReconCases;
use App\Modules\Traceability\Variance\VarianceCalculator;
use App\Modules\Traceability\Variance\VarianceFormulas;
use App\Platform\Access\Authorizer;
use App\Platform\Access\Scope;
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
 * Production → runs and production postings (doc 33 §1.4, D-111, doc 04 rows 5 and 8, ADR-0003, ADR-0004).
 *
 * - A run (`production.run.post`, the production leader): a released work order at one work center of its routing,
 *   machine optional; the first run moves the WO to IN_PROGRESS. Closed once it has a posting; cancelled with a reason
 *   while it has none.
 * - A production posting (`production.posting.post`, Idempotency-Key): measured consumption per input lot of the WO's
 *   material at the run's work center (WEIGHED_REMAINING / COUNTED_REMAINING: what is left; WEIGHED_CONSUMED: what was
 *   used; evidence required), output Good / NG rework / NG reject pcs of the WO's item into one output lot, process scrap
 *   in kg of a scrap item with its reason. At most one regular posting per run, production date and shift (BR-OUT-08);
 *   a correction names the reversed posting it replaces. No backflush (BR-CON-05); over-report guard and variance are M5.
 */
final class ProductionController
{
    use MasterWrites;

    private const string RUN = 'production.run.post';

    private const string POST = 'production.posting.post';

    /** ADR-0003 methods; by difference (D-144 B-1) consumes all the WO has of the lot there and opens a reconciliation case. */
    public const array METHODS = ['WEIGHED_REMAINING', 'COUNTED_REMAINING', 'WEIGHED_CONSUMED', 'UNMEASURED_BY_DIFFERENCE'];

    public const string BY_DIFFERENCE = 'UNMEASURED_BY_DIFFERENCE';

    /** BR-OUT-04 scrap reasons (D-111; tenant configuration later); OTHER needs a note. */
    public const array SCRAP_REASONS = ['SKELETON', 'SETUP', 'EDGE_TRIM', 'DEFECT', 'OTHER'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditRecorder $audit,
        private readonly QueryRunner $rows,
        private readonly BusinessCalendar $calendar,
        private readonly OutboxPublisher $outbox,
        private readonly InventoryPostingService $postings,
        private readonly LotNumbers $lots,
        private readonly ReconCases $cases,
        private readonly VarianceCalculator $variance,
    ) {}

    /**
     * Open a run `RUN-<plant>-<year>-NNNN` for a released work order at a work center of its routing — or from a line of
     * a released SPK (doc 38 §3 step 4, slice 3): its work order, the SPK's line and the line's machine, and the run
     * remembers the line so its postings count as the line's actuals.
     */
    public function open(Request $request): JsonResponse
    {
        $data = $request->validate([
            // started from an SPK line, the run takes the line's work order, line and machine: none of them is named with it
            'spkLineId' => ['nullable', 'uuid', 'prohibits:workOrderId,workCenterId,machineId'],
            'workOrderId' => ['required_without:spkLineId', 'uuid'],
            'workCenterId' => ['required_without:spkLineId', 'uuid'],
            'machineId' => ['nullable', 'uuid'],
            // D-173: which process, when the work order has several at the work center
            'stageId' => ['nullable', 'uuid', 'prohibits:spkLineId'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $db = $this->db();
        $spkLine = null;
        if (isset($data['spkLineId'])) {
            // held until the run commits: a revision of the SPK is never released past a run being started from it
            $spkLine = $db->selectOne(
                'select l.id, l.line_key, l.work_order_id, l.routing_operation_id, l.machine_id, h.work_center_id, h.status, h.spk_no, h.plant_id from spk_lines l join spk_headers h on h.id = l.spk_id
                  where l.id = ? for share of h',
                [strtolower($data['spkLineId'])],
            ) ?? throw ValidationException::withMessages(['spkLineId' => Message::of('run.unknownSpkLine')]);
            $data['workOrderId'] = (string) $spkLine->work_order_id;
            $data['workCenterId'] = (string) $spkLine->work_center_id;
            $data['machineId'] = (string) $spkLine->machine_id;
        }
        $wo = $db->selectOne('select w.id, w.plant_id, w.wo_no, w.status, w.version, w.routing_version_id, p.code as plant_code, p.company_id
                                from work_orders w join plants p on p.id = w.plant_id where w.id = ? for update of w', [strtolower($data['workOrderId'])])
            ?? throw ValidationException::withMessages(['workOrderId' => Message::of('workOrder.unknown')]);
        $this->authorizer->authorize($db, self::RUN, Scope::plant((string) $wo->plant_id, (string) $wo->company_id));
        if ($spkLine !== null && $spkLine->status !== 'RELEASED') {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', $spkLine->spk_no === null
                ? Message::of('run.spkWithoutNumber', ['status' => (string) $spkLine->status])
                : Message::of('run.spkNotReleased', ['spk' => (string) $spkLine->spk_no, 'status' => (string) $spkLine->status]));
        }
        if (! in_array($wo->status, ['RELEASED', 'IN_PROGRESS'], true)) {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('run.notReleased', ['workOrder' => $wo->wo_no, 'status' => (string) $wo->status]));
        }
        if ($spkLine !== null) {
            // read after the work order is locked, so of two starts at the same moment the second sees the first (D-172)
            $open = $db->selectOne(
                "select r.run_no from spk_lines x join production_runs r on r.tenant_id = x.tenant_id and r.spk_line_id = x.id
                  where x.line_key = ? and r.status = 'OPEN' order by r.opened_at desc limit 1",
                [$spkLine->line_key],
            );
            if ($open !== null) {
                throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('run.lineRunning', ['run' => (string) $open->run_no]));
            }
        }
        $wc = strtolower($data['workCenterId']);
        $db->selectOne('select 1 as ok from routing_operations where routing_version_id = ? and work_center_id = ?', [$wo->routing_version_id, $wc])
            ?? throw ValidationException::withMessages(['workCenterId' => Message::of('workOrder.workCenter', ['workOrder' => $wo->wo_no])]);
        $machine = isset($data['machineId']) ? strtolower($data['machineId']) : null;
        if ($machine !== null && $db->selectOne("select 1 as ok from machines where id = ? and work_center_id = ? and status = 'ACTIVE'", [$machine, $wc]) === null) {
            throw ValidationException::withMessages(['machineId' => Message::of('machine.active')]);
        }

        $stage = $this->stageToRun($db, $wo, $wc, $spkLine, isset($data['stageId']) ? strtolower($data['stageId']) : null);
        $id = $this->startRun($db, $wo, $wc, $machine, self::optionalText($data['note'] ?? null), $spkLine, $stage?->id);

        return $this->respondRun($db, $id, 201);
    }

    /** The process a run works on (D-173): the SPK line's, the only one at the work center, or the one asked for. */
    private function stageToRun(EoraPostgresConnection $db, stdClass $wo, string $wc, ?stdClass $spkLine, ?string $asked): ?Stage
    {
        if ($spkLine !== null) {
            $stage = WorkOrderStages::reporting($db, (string) $wo->id, (string) $spkLine->routing_operation_id);
            if ($stage !== null && $stage->operationId !== (string) $spkLine->routing_operation_id) {
                throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('stage.notCounted', ['process' => $stage->processName]));
            }

            return $stage;
        }
        $here = WorkOrderStages::at($db, (string) $wo->id, $wc);
        if ($asked !== null) {
            return array_values(array_filter($here, static fn (Stage $s): bool => $s->id === $asked))[0]
                ?? throw ValidationException::withMessages(['stageId' => Message::of('stage.unknown')]);
        }
        if (count($here) > 1) {
            throw ValidationException::withMessages(['stageId' => Message::of('stage.choose', ['processes' => implode(', ', array_map(static fn (Stage $s): string => $s->processName, $here))])]);
        }

        return $here[0] ?? null;
    }

    /**
     * Open a run of a released work order at a work center of its routing (authorization and the checks of the request
     * are the caller's); the first run puts the work order into production (D-111). Also used by the unplanned output
     * report (D-162).
     */
    public function startRun(EoraPostgresConnection $db, stdClass $wo, string $wc, ?string $machine, ?string $note, ?stdClass $spkLine = null, ?string $stageId = null): string
    {
        $year = (int) substr($this->calendar->resolve($db, (string) $wo->plant_id, new DateTimeImmutable)->calendarDate, 0, 4);
        $number = (int) $db->selectOne(
            "insert into document_counters (tenant_id, plant_id, doc_type, year, last_no) values ((select c.tenant from ctx_api.context() c), ?, 'PRODUCTION_RUN', ?, 1)
             on conflict (tenant_id, plant_id, doc_type, year) do update set last_no = document_counters.last_no + 1 returning last_no",
            [$wo->plant_id, $year],
        )->last_no;
        $id = (string) $db->selectOne(
            'insert into production_runs (tenant_id, plant_id, run_no, work_order_id, work_center_id, machine_id, opened_by, opened_at, note, spk_line_id, stage_id)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, (select c.actor from ctx_api.context() c), now(), ?, ?, ?) returning id',
            [$wo->plant_id, sprintf('RUN-%s-%d-%04d', $wo->plant_code, $year, $number), $wo->id, $wc, $machine, $note, $spkLine?->id, $stageId],
        )->id;
        $this->audit->record($db, 'production_run.opened', 'production_run', $id, null, $this->state($db, 'production_runs', $id), [], (string) $wo->plant_id);
        // D-111: the first run puts the work order into production
        if ($wo->status === 'RELEASED') {
            $before = $this->state($db, 'work_orders', (string) $wo->id);
            $db->update("update work_orders set status = 'IN_PROGRESS' where id = ?", [$wo->id]);
            $this->audit->record($db, 'work_order.started', 'work_order', (string) $wo->id, $before, $this->state($db, 'work_orders', (string) $wo->id), [], (string) $wo->plant_id);
        }
        $this->outbox->publish($db, 'production.run_opened', 'production_run', $id, ['plantId' => $wo->plant_id, 'workOrderId' => $wo->id]);

        return $id;
    }

    /** One run with its postings and the work order's material at its work center (what a posting consumes). */
    public function show(string $run): JsonResponse
    {
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, 'production.run.view');

        return $this->respondRun($db, (string) $this->run($db, $run)->id);
    }

    /** Close an open run that has a posting (If-Match). */
    public function close(Request $request, string $run): JsonResponse
    {
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $r = $this->openRun($db, $run);
        if ($db->selectOne("select 1 as ok from inventory_documents where doc_type = 'PRODUCTION_POSTING' and source_id = ? and status = 'POSTED'", [$r->id]) === null) {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('run.nothingPosted'));
        }
        $this->transition($db, $r, $expected, "status = 'CLOSED', closed_by = (select c.actor from ctx_api.context() c), closed_at = now()", [], 'production_run.closed');
        $this->outbox->publish($db, 'production.run_closed', 'production_run', (string) $r->id, ['plantId' => $r->plant_id]);

        return $this->respondRun($db, (string) $r->id);
    }

    /** Cancel an open run with no posting, with the reason (If-Match). */
    public function cancel(Request $request, string $run): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $r = $this->openRun($db, $run);
        // a run whose postings were all reversed is cancelled too (it made nothing that stands)
        if ($db->selectOne("select 1 as ok from inventory_documents where doc_type = 'PRODUCTION_POSTING' and source_id = ? and status = 'POSTED'", [$r->id]) !== null) {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('run.hasPostings'));
        }
        $this->transition($db, $r, $expected, "status = 'CANCELLED', cancelled_by = (select c.actor from ctx_api.context() c), cancelled_at = now(), cancel_reason = ?",
            [trim($data['reason'])], 'production_run.cancelled');

        return $this->respondRun($db, (string) $r->id);
    }

    /**
     * Post production of an open run (Idempotency-Key header required): measured consumption, output and scrap in one
     * document. 201 when posted, 200 when the same request was posted before under the key, 409 when the key was used for
     * another request or the run already has its regular posting for this production date and shift.
     */
    public function post(Request $request): JsonResponse
    {
        $data = $request->validate([
            'runId' => ['required', 'uuid'],
            'consumptions' => ['required', 'array', 'min:1', 'max:20'],
            'consumptions.*.itemId' => ['required', 'uuid'],
            'consumptions.*.lotId' => ['nullable', 'uuid'],
            'consumptions.*.method' => ['required', Rule::in(ProductionController::METHODS)],
            // by difference (D-144 B-1) takes no quantity: it consumes all the work order has of the lot there
            'consumptions.*.qty' => ['nullable', 'required_unless:consumptions.*.method,UNMEASURED_BY_DIFFERENCE', 'prohibited_if:consumptions.*.method,UNMEASURED_BY_DIFFERENCE', 'string', 'regex:'.ProductionController::MEASURED],
            'consumptions.*.evidence' => ['required', 'string', 'min:1', 'max:200'],
            // a category may be zero (nothing of it made); something must be made overall (checked below)
            'goodQty' => ['nullable', 'string', 'regex:'.ProductionController::MEASURED],
            'ngReworkQty' => ['nullable', 'string', 'regex:'.ProductionController::MEASURED],
            'ngRejectQty' => ['nullable', 'string', 'regex:'.ProductionController::MEASURED],
            'pairedGoodQty' => ['nullable', 'string', 'regex:'.ProductionController::MEASURED],
            'pairedNgReworkQty' => ['nullable', 'string', 'regex:'.ProductionController::MEASURED],
            'pairedNgRejectQty' => ['nullable', 'string', 'regex:'.ProductionController::MEASURED],
            'scrap' => ['nullable', 'array', 'max:10'],
            'scrap.*.itemId' => ['required', 'uuid'],
            'scrap.*.qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
            'scrap.*.reasonCode' => ['required', Rule::in(ProductionController::SCRAP_REASONS)],
            'scrap.*.note' => ['nullable', 'string', 'max:500'],
            'qcLocationId' => ['nullable', 'uuid'],
            'semiFinishedLocationId' => ['nullable', 'uuid'],
            // D-165 (doc 54 W-2): NG to reject, and NG to rework in the repair area
            'ngLocationId' => ['nullable', 'uuid'],
            'reworkLocationId' => ['nullable', 'uuid'],
            'scrapLocationId' => ['nullable', 'uuid'],
            'correctsPostingId' => ['nullable', 'uuid'],
            'note' => ['nullable', 'string', 'max:500'],
            // BR-OUT-07 (D-144 B-2): why more pieces were reported than the consumed material allows
            'overReportReason' => ['nullable', 'string', 'max:500'],
            // D-144 B-5: the leader confirms that the run made no process scrap
            'noScrap' => ['nullable', 'boolean'],
            // D-173 (7): why pieces of the process before were not found; may stay empty and be filled in later
            'differenceCause' => ['nullable', 'required_with:differenceNote', Rule::in(CountDifferences::CAUSES)],
            'differenceNote' => ['nullable', 'string', 'max:500'],
        ]);
        $key = (string) $request->header('Idempotency-Key', '');
        if (preg_match('/^[A-Za-z0-9._:-]{8,200}$/', $key) !== 1) {
            throw new DomainProblem(400, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency key required', 'Send an Idempotency-Key header (8–200 letters, digits, . _ : -).');
        }
        $db = $this->db();
        $r = $this->runForPosting($db, strtolower($data['runId']));
        $this->authorizer->authorize($db, self::POST, Scope::plant((string) $r->plant_id, (string) $r->company_id));

        return $this->posted($db, $this->postRun($db, $r, $data, $key));
    }

    private function outputItem(EoraPostgresConnection $db, string $item): stdClass
    {
        return $db->selectOne(
            'select i.id as item_id, i.item_type, i.lot_controlled, i.inspection_required, i.base_uom_id, u.decimals, u.code as uom
               from items i join uoms u on u.id = i.base_uom_id where i.id = ?',
            [$item],
        ) ?? throw new LogicException('The item a run makes is not visible.');
    }

    /**
     * A process consumes its own materials and what the process before it made, and nothing of another one's although it
     * lies at the same work center (D-173 (2)). Good pieces need all of them, and so do pieces to repair, which become good later
     * (D-175): a welded part without a nut is not reported. Pieces rejected before the material went in may be.
     *
     * @param  array<string, mixed>  $data
     */
    private function checkStage(EoraPostgresConnection $db, string $run, ?Stage $stage, array $data): void
    {
        if ($stage === null) {
            return;
        }
        $inputs = WorkOrderStages::inputs($db, $stage);
        $usesInput = false;
        foreach (array_values($data['consumptions']) as $i => $line) {
            $item = strtolower((string) $line['itemId']);
            if (! isset($inputs[$item])) {
                throw ValidationException::withMessages(["consumptions.{$i}.itemId" => Message::of('stage.otherInput', ['process' => $stage->processName])]);
            }
            $usesInput = $usesInput || $item === $stage->inputItemId;
        }
        if ($stage->inputItemId !== null && ! $usesInput) {
            throw ValidationException::withMessages(['consumptions' => Message::of('stage.needsInput', ['process' => $stage->processName])]);
        }
        if (bccomp(bcadd(self::num($data['goodQty'] ?? '0'), self::num($data['ngReworkQty'] ?? '0'), 6), '0', 6) <= 0) {
            return;
        }
        $used = array_map(static fn (array $line): string => strtolower((string) $line['itemId']), $data['consumptions']);
        $unused = array_diff(array_keys($inputs), $used);
        if ($unused !== []) {
            // one result has one owner (D-135): beside a customer's material the company's cannot be entered, so it is not asked for
            $names = array_column($db->select(
                'select i.name from items i join production_runs r on r.id = ? where i.id = any(?::uuid[]) and not exists (
                        select 1 from lots c where c.id = any(?::uuid[]) and c.owner_customer_id is not null
                           and not '.WorkOrderStages::customerHas('i.id', 'c.owner_customer_id', 'r.plant_id', 'r.work_order_id', 'r.work_center_id').') order by i.name',
                [$run, '{'.implode(',', $unused).'}', '{'.implode(',', array_filter(array_column($data['consumptions'], 'lotId'))).'}'],
            ), 'name');
            if ($names === []) {
                return;
            }
            throw ValidationException::withMessages(['consumptions' => Message::of('stage.needsMaterial', ['process' => $stage->processName, 'materials' => implode(', ', $names)])]);
        }
    }

    /**
     * No more pieces than were used of the process before (D-173 (2)); there is no reason that explains it away.
     *
     * @param  list<PostingLeg>  $legs
     * @param  numeric-string  $used
     */
    private function checkPieces(array $legs, string $used): void
    {
        $made = self::pieces($legs);
        if (bccomp($made, $used, 6) > 0) {
            throw ValidationException::withMessages(['goodQty' => Message::of('stage.moreThanInput', ['made' => $this->plain($made), 'used' => $this->plain($used)])]);
        }
    }

    /**
     * Good and NG pieces of a posting's legs.
     *
     * @param  list<PostingLeg>  $legs
     * @return numeric-string
     */
    private static function pieces(array $legs): string
    {
        $sum = '0';
        foreach ($legs as $leg) {
            if (in_array($leg->movementCode, ['OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT'], true) && ! str_starts_with($leg->qty, '-')) {
                $sum = bcadd($sum, self::num($leg->qty), 6);
            }
        }

        return $sum;
    }

    /** A run with what a posting needs of it: its work order, item, unit, plant and Material at Production location. */
    public function runForPosting(EoraPostgresConnection $db, string $runId): stdClass
    {
        return $db->selectOne(
            "select r.id, r.plant_id, r.status, r.work_order_id, r.work_center_id, w.wo_no, w.status as wo_status, w.item_id, v.paired_item_id, i.item_type, i.lot_controlled, i.inspection_required, i.base_uom_id,
                    u.code as uom, u.decimals, p.company_id,
                    (select l.id from locations l where l.plant_id = r.plant_id and l.location_type = 'MAT_AT_PROD' and l.work_center_id = r.work_center_id) as map_id
               from production_runs r join work_orders w on w.id = r.work_order_id join routing_versions v on v.id = w.routing_version_id
               join items i on i.id = w.item_id join uoms u on u.id = i.base_uom_id join plants p on p.id = r.plant_id where r.id = ?",
            [$runId],
        ) ?? throw ValidationException::withMessages(['runId' => Message::of('run.unknown')]);
    }

    /**
     * Post production of a run (authorization is the caller's; the Idempotency-Key replays the stored result). Also used
     * by the unplanned output report (D-162).
     *
     * @param  array<string, mixed>  $data
     */
    public function postRun(EoraPostgresConnection $db, stdClass $r, array $data, string $key): PostingResult
    {
        $normalized = $data;
        unset($normalized['runId']);
        $hash = hash('sha256', json_encode(['PRODUCTION_POSTING', (string) $r->id, $normalized], JSON_THROW_ON_ERROR));
        // a retried request answers with what it posted, whatever the stock or the run did since
        $previous = $this->postings->claim($db, $key, $hash);
        if ($previous !== null) {
            return $previous;
        }

        // locked until the posting commits: the run stays as it is meanwhile; a closed run takes only a correction (D-111)
        $plant = (string) $r->plant_id;
        $corrects = isset($data['correctsPostingId']) ? strtolower($data['correctsPostingId']) : null;
        $runStatus = (string) $db->selectOne('select status from production_runs where id = ? for share', [$r->id])->status;
        if (! ($runStatus === 'OPEN' || ($runStatus === 'CLOSED' && $corrects !== null))) {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of($runStatus === 'CLOSED' ? 'run.closedCorrection' : 'run.openOnly'));
        }
        if ($corrects !== null && $db->selectOne("select 1 as ok from inventory_documents where id = ? and doc_type = 'PRODUCTION_POSTING' and source_id = ? and status = 'REVERSED'", [$corrects, $r->id]) === null) {
            throw ValidationException::withMessages(['correctsPostingId' => Message::of('run.corrects')]);
        }
        $virtual = fn (string $type) => (string) ($db->selectOne('select id from locations where plant_id = ? and location_type = ?', [$plant, $type])
            ?? throw DomainProblem::because(409, 'NO_VIRTUAL_LOCATION', Message::of('plant.noLocation', ['type' => $type])))->id;
        $consumed = $virtual('V_CONSUMED');
        $produced = $virtual('V_PRODUCED');

        $place = function (?string $id, string $type, string $field) use ($db, $plant): string {
            $row = $id !== null
                ? $db->selectOne("select id from locations where id = ? and plant_id = ? and location_type = ? and status = 'ACTIVE' for share", [strtolower($id), $plant, $type])
                : $db->selectOne("select id from locations where plant_id = ? and location_type = ? and status = 'ACTIVE' order by code limit 1 for share", [$plant, $type]);

            return (string) ($row ?? throw ValidationException::withMessages([$field => Message::of('location.ofType', ['type' => $type])]))->id;
        };
        // D-173: a process with a next one makes its semi-finished item, straight to that one's line for the same work order
        $stage = WorkOrderStages::ofRun($db, (string) $r->id);
        $this->checkStage($db, (string) $r->id, $stage, $data);
        $toNext = null;
        $items = ['' => $r];
        if ($stage?->outputItemId !== null) {
            $items = ['' => $this->outputItem($db, $stage->outputItemId)];
            $toNext = (string) $db->selectOne("select id from locations where plant_id = ? and location_type = 'MAT_AT_PROD' and work_center_id = ?", [$plant, $stage->nextWorkCenterId])->id;
        }
        if ($r->paired_item_id !== null) {
            $items['paired'] = $this->outputItem($db, (string) $r->paired_item_id);
        } elseif (isset($data['pairedGoodQty']) || isset($data['pairedNgReworkQty']) || isset($data['pairedNgRejectQty'])) {
            throw ValidationException::withMessages(['pairedGoodQty' => Message::of('output.onlyOne')]);
        }
        $scrap = array_values($data['scrap'] ?? []);
        $noScrap = (bool) ($data['noScrap'] ?? false);
        if ($noScrap && $scrap !== []) {
            throw ValidationException::withMessages(['noScrap' => Message::of('output.noScrap')]);
        }
        $scrapYard = $scrap !== [] ? $place($data['scrapLocationId'] ?? null, 'SCRAP_YARD', 'scrapLocationId') : null;
        $legs = [];
        $owner = MaterialOwnership::forProduction($db, (string) $r->work_order_id, (string) $r->map_id, (string) $r->company_id, $data['consumptions']);
        $customer = $db->selectOne('select c.code from work_orders w left join delivery_schedule_lines s on s.id=w.schedule_line_id
            left join sales_order_lines l on l.id=s.so_line_id left join sales_order_headers h on h.id=l.sales_order_id
            join customers c on c.id=coalesce(w.production_customer_id,h.customer_id) where w.id=?', [$r->work_order_id]);
        $lots = [];
        $pendingQc = false;
        foreach ($items as $prefix => $item) {
            $outputs = [];
            foreach (['goodQty' => 'OUTPUT_GOOD', 'ngReworkQty' => 'OUTPUT_NG_REWORK', 'ngRejectQty' => 'OUTPUT_NG_REJECT'] as $field => $code) {
                $field = $prefix === '' ? $field : $prefix.ucfirst($field);
                $qty = $data[$field] ?? null;
                if ($qty !== null && bccomp(self::num($qty), '0', 6) > 0) {
                    $this->precision($qty, $item, $field);
                    $outputs[$code] = $qty;
                }
            }
            if ($outputs === []) {
                continue;
            }
            $semiFinished = $item->item_type === 'SEMI_FINISHED';
            if (($semiFinished || $owner['customer'] !== null) && ! (bool) $item->lot_controlled) {
                throw ValidationException::withMessages(['runId' => Message::of('output.lotControlled')]);
            }
            $outputLot = null;
            if ((bool) $item->lot_controlled) {
                $day = $this->calendar->resolve($db, $plant, new DateTimeImmutable((string) $db->selectOne('select now()::text as t')->t))->productionDate;
                $lotNo = $customer !== null && $item->item_type === 'FINISHED'
                    ? $this->lots->daily($db, 'FG', (string) $customer->code, $day)
                    : $this->lots->next($db, (string) $item->item_id, $day);
                $outputLot = (string) $db->selectOne(
                    "insert into lots (tenant_id, item_id, lot_no, origin, owner_customer_id, owner_company_id) values ((select c.tenant from ctx_api.context() c), ?, ?, 'OUTPUT', ?, ?) returning id",
                    [$item->item_id, $lotNo, $owner['customer'], $owner['company']],
                )->id;
                $total = array_reduce(array_values($outputs), static fn (string $sum, string $q) => bcadd($sum, self::num($q), 6), '0');
                $lots[] = ['id' => $outputLot, 'qty' => $this->plain($total), 'uomId' => (string) $item->base_uom_id];
            }
            foreach ($outputs as $code => $qty) {
                if ($code === 'OUTPUT_GOOD') {
                    $inspect = (bool) $item->inspection_required;
                    $pendingQc = $pendingQc || $inspect;
                    if ($toNext !== null) {
                        $status = 'UNRESTRICTED';
                        $to = $toNext;
                    } elseif ($semiFinished && ! $inspect) {
                        $destination = $data['semiFinishedLocationId'] ?? throw ValidationException::withMessages([
                            'semiFinishedLocationId' => Message::of('output.whereReceived'),
                        ]);
                        $status = 'UNRESTRICTED';
                        $to = $place($destination, 'RM_WAREHOUSE', 'semiFinishedLocationId');
                    } else {
                        $status = $inspect ? 'PENDING_QC' : 'QC_RELEASED';
                        $to = $place($data['qcLocationId'] ?? null, 'QC_AREA', 'qcLocationId');
                    }
                } else {
                    $rework = $code === 'OUTPUT_NG_REWORK';
                    $status = $rework ? 'REWORK' : 'REJECTED';
                    $to = $rework
                        ? NgPlaces::rework($db, $plant, $data['reworkLocationId'] ?? null, $data['ngLocationId'] ?? null)
                        : NgPlaces::reject($db, $plant, $data['ngLocationId'] ?? null);
                }
                $legs[] = new PostingLeg($code, $produced, (string) $item->item_id, $outputLot, $status, '-'.$qty);
                $legs[] = new PostingLeg($code, $to, (string) $item->item_id, $outputLot, $status, $qty, woId: $code === 'OUTPUT_GOOD' && $toNext !== null ? (string) $r->work_order_id : null);
            }
        }
        if ($legs === [] && $scrap === []) {
            throw ValidationException::withMessages(['goodQty' => Message::of('output.nothing')]);
        }

        // ADR-0003: consumption per input lot of the WO's material at the run's work center, measured
        $lines = [];
        foreach (array_values($data['consumptions']) as $i => $c) {
            $item = strtolower($c['itemId']);
            $lot = isset($c['lotId']) ? strtolower($c['lotId']) : null;
            $k = "{$item}|{$lot}";
            if (isset($lines[$k])) {
                throw ValidationException::withMessages(["consumptions.{$i}.lotId" => Message::of('consume.lotOnce')]);
            }
            $lines[$k] = ['i' => $i, 'item' => $item, 'lot' => $lot] + $c;
        }
        ksort($lines);
        $genealogy = [];
        $unmeasured = false;
        $usedByItem = [];
        foreach ($lines as $line) {
            $i = $line['i'];
            $mu = $db->selectOne('select i.base_uom_id, u.code as uom, u.decimals from items i join uoms u on u.id = i.base_uom_id where i.id = ?', [$line['item']])
                ?? throw ValidationException::withMessages(["consumptions.{$i}.itemId" => Message::of('consume.unknown')]);
            $byDifference = $line['method'] === self::BY_DIFFERENCE;
            if (! $byDifference) {
                $this->precision((string) $line['qty'], $mu, "consumptions.{$i}.qty");
            } elseif (mb_strlen(trim((string) $line['evidence'])) < 3) {
                throw ValidationException::withMessages(["consumptions.{$i}.evidence" => Message::of('consume.whyUnmeasured')]);
            }
            // held until the posting commits, so what the WO has there cannot change in between (BR-INV-05 order: by key)
            $db->select("select id from stock_balances where location_id = ? and item_id = ? and lot_id is not distinct from ?::uuid and stock_status = 'UNRESTRICTED' for update",
                [$r->map_id, $line['item'], $line['lot']]);
            $there = self::num((string) $db->selectOne(
                "select coalesce(sum(qty_signed), 0)::text as q from inventory_movements
                  where wo_id = ? and location_id = ? and item_id = ? and lot_id is not distinct from ?::uuid and stock_status = 'UNRESTRICTED'",
                [$r->work_order_id, $r->map_id, $line['item'], $line['lot']],
            )->q);
            $measured = $byDifference ? null : self::num((string) $line['qty']);
            $used = match (true) {
                $measured === null => $there,
                $line['method'] === 'WEIGHED_CONSUMED' => $measured,
                default => bcsub($there, $measured, 6),
            };
            if (bccomp($used, '0', 6) <= 0) {
                throw ValidationException::withMessages(["consumptions.{$i}.qty" => match (true) {
                    bccomp($there, '0', 6) <= 0 => Message::of('consume.noneThere', ['workOrder' => $r->wo_no]),
                    $line['method'] === 'WEIGHED_CONSUMED' => Message::of('consume.enterQty'),
                    $measured !== null && $line['item'] === $stage?->inputItemId && bccomp($measured, $there, 6) > 0 => Message::of('count.more', ['workOrder' => $r->wo_no, 'qty' => $this->plain($there), 'unit' => $mu->uom]),
                    default => Message::of('consume.leftLess', ['qty' => $this->plain($there), 'unit' => $mu->uom, 'workOrder' => $r->wo_no]),
                }]);
            }
            if (bccomp($used, $there, 6) > 0) {
                // BR-CON-03, doc 14 #26: never more than the work order has of that lot at the work center
                throw DomainProblem::because(409, 'INSUFFICIENT_STOCK', Message::of('consume.onlyHas', ['workOrder' => $r->wo_no, 'there' => $this->plain($there), 'unit' => $mu->uom, 'used' => $this->plain($used)]));
            }
            $evidence = trim((string) $line['evidence']);
            $legs[] = new PostingLeg('CONSUME', (string) $r->map_id, $line['item'], $line['lot'], 'UNRESTRICTED', '-'.$this->plain($used), woId: (string) $r->work_order_id,
                measurementMethod: $line['method'], measuredQty: $measured === null ? null : $this->plain($measured), measurementEvidence: $evidence);
            $unmeasured = $unmeasured || $byDifference;
            $usedByItem[$line['item']] = bcadd($usedByItem[$line['item']] ?? '0', $used, 6);
            $legs[] = new PostingLeg('CONSUME', $consumed, $line['item'], $line['lot'], 'UNRESTRICTED', $this->plain($used));
            if ($line['lot'] !== null) {
                foreach ($lots as $lot) {
                    $genealogy[] = new GenealogyLink($line['lot'], $lot['id'], $this->plain($used), (string) $mu->base_uom_id, $lot['qty'], $lot['uomId']);
                }
            }
        }
        foreach ($scrap as $i => $s) {
            $item = $db->selectOne("select i.id, i.lot_controlled, u.code as uom, u.decimals from items i join uoms u on u.id = i.base_uom_id where i.id = ? and i.item_type = 'SCRAP'", [strtolower($s['itemId'])])
                ?? throw ValidationException::withMessages(["scrap.{$i}.itemId" => Message::of('scrap.item')]);
            $this->precision($s['qty'], $item, "scrap.{$i}.qty");
            $note = self::optionalText($s['note'] ?? null);
            if ($s['reasonCode'] === 'OTHER' && mb_strlen((string) $note) < 3) {
                throw ValidationException::withMessages(["scrap.{$i}.note" => Message::of('scrap.explain')]);
            }
            if ($owner['customer'] !== null && ! (bool) $item->lot_controlled) {
                throw ValidationException::withMessages(["scrap.{$i}.itemId" => Message::of('scrap.customerLot')]);
            }
            $scrapLot = null;
            if ((bool) $item->lot_controlled) {
                $day = $this->calendar->resolve($db, $plant, new DateTimeImmutable((string) $db->selectOne('select now()::text as t')->t))->productionDate;
                $scrapLot = (string) $db->selectOne("insert into lots (tenant_id, item_id, lot_no, origin, owner_customer_id, owner_company_id) values ((select c.tenant from ctx_api.context() c), ?, ?, 'OUTPUT', ?, ?) returning id",
                    [$item->id, $this->lots->next($db, (string) $item->id, $day), $owner['customer'], $owner['company']])->id;
            }
            $legs[] = new PostingLeg('OUTPUT_SCRAP', $produced, (string) $item->id, $scrapLot, 'UNRESTRICTED', '-'.$s['qty'], reasonCode: $s['reasonCode'], reasonNote: $note);
            $legs[] = new PostingLeg('OUTPUT_SCRAP', (string) $scrapYard, (string) $item->id, $scrapLot, 'UNRESTRICTED', $s['qty'], reasonCode: $s['reasonCode'], reasonNote: $note);
        }

        // D-173 (7): what was used of them and not made is a difference, recorded with this posting whether explained or not
        $missing = '0';
        if ($stage?->inputItemId !== null) {
            $used = $usedByItem[$stage->inputItemId] ?? '0';
            $this->checkPieces($legs, $used);
            $missing = bcsub($used, self::pieces($legs), 6);
        }

        // BR-OUT-07 (D-144 B-2): more pieces than the consumed material allows need a reason; the posting then goes through
        $reported = self::pieces($legs);
        $day = $this->calendar->resolve($db, $plant, new DateTimeImmutable((string) $db->selectOne('select now()::text as t')->t))->productionDate;
        $theory = $this->variance->theoretical($db, (string) $r->work_order_id, $day,
            array_map(static fn (string $item, string $qty) => ['item' => $item, 'qty' => $qty], array_keys($usedByItem), array_values($usedByItem)), (string) $r->id);
        $overReason = null;
        $t = $theory['t'];
        if ($t !== null && VarianceFormulas::overReported($t, $reported)) {
            $overReason = self::optionalText($data['overReportReason'] ?? null);
            if ($overReason === null || mb_strlen($overReason) < 3) {
                throw ValidationException::withMessages(['overReportReason' => Message::of('output.overReported', ['reported' => $this->plain($reported), 'allowed' => $t])]);
            }
        }

        // D-144 B-1: a posting that consumed by difference opens its case before the ledger checks the posting at commit
        $inputLots = $stage === null ? [] : array_values(array_filter($lines, static fn (array $l): bool => $l['item'] === $stage->inputItemId));
        $with = function (string $document) use ($db, $plant, $r, $unmeasured, $stage, $missing, $inputLots, $data): void {
            if ($unmeasured) {
                $this->cases->openUnmeasured($db, $plant, (string) $r->work_order_id, (string) $r->id, $document);
            }
            if ($stage !== null && bccomp($missing, '0', 6) > 0) {
                CountDifferences::record($db, $plant, $document, (string) $r->work_order_id, $stage, count($inputLots) === 1 ? $inputLots[0]['lot'] : null,
                    $this->plain($missing), $data['differenceCause'] ?? null, self::optionalText($data['differenceNote'] ?? null));
            }
        };
        $result = $this->postings->post($db, new PostingCommand('PRODUCTION_POSTING', $plant, $key, $legs, $genealogy, note: self::optionalText($data['note'] ?? null),
            sourceType: 'production_run', sourceId: (string) $r->id, requestHash: $hash, correctsDocumentId: $corrects), $with);
        // M5 step 8: T and the indicators of this posting (PROVISIONAL or NOT_CALCULABLE; never refuses the posting)
        if (! $result->replayed) {
            $this->variance->recordPosting($db, $result->documentId, $noScrap, $overReason);
            if ($overReason !== null) {
                $this->cases->openOverReport($db, $plant, (string) $r->work_order_id, (string) $r->id, $result->documentId, (string) $t, $this->plain($reported), $overReason);
            }
        }
        $this->outbox->publish($db, 'production.output_posted', 'inventory_document', $result->documentId,
            ['plantId' => $plant, 'runId' => $r->id, 'workOrderId' => $r->work_order_id, 'pendingQc' => $pendingQc]);

        return $result;
    }

    /** M4: a measured quantity may be zero (nothing left) — consumed is checked above zero separately. */
    public const string MEASURED = '/^\d{1,12}(\.\d{1,6})?$/';

    private function posted(EoraPostgresConnection $db, PostingResult $result): JsonResponse
    {
        $lots = $db->select(
            "select distinct l.id, l.lot_no, i.id as item_id, i.code as item_code from inventory_movements m
               join lots l on l.id = m.lot_id join items i on i.id = l.item_id
              where m.document_id = ? and m.movement_code in ('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT') order by item_code, id",
            [$result->documentId],
        );
        $outputLots = array_map(static fn (stdClass $lot) => ['id' => $lot->id, 'lotNo' => $lot->lot_no, 'itemId' => $lot->item_id, 'itemCode' => $lot->item_code], $lots);
        $lot = $lots[0] ?? null;

        return response()->json(['data' => $result->toArray() + ['replayed' => $result->replayed,
            'lotId' => count($lots) === 1 ? $lot?->id : null, 'lotNo' => count($lots) === 1 ? $lot?->lot_no : null, 'outputLots' => $outputLots,
            // D-173 (7): pieces of the process before that were not found
            'difference' => CountDifferences::of($db, $result->documentId)]],
            $result->replayed ? 200 : 201);
    }

    /** A run visible to the reader (404 outside their plants). */
    private function run(EoraPostgresConnection $db, string $id, bool $lock = false): stdClass
    {
        $id = $this->existing($db, 'production_runs', $id);
        $run = $db->selectOne('select r.*, p.company_id from production_runs r join plants p on p.id = r.plant_id where r.id = ?'.($lock ? ' for update of r' : ''), [$id])
            ?? throw new NotFoundHttpException;
        $scopes = $this->authorizer->requireAnyOf($db, ['production.run.view']);
        if (! array_filter($scopes, static fn (Scope $s) => $s->covers(Scope::plant((string) $run->plant_id, (string) $run->company_id)))) {
            throw new NotFoundHttpException;
        }

        return $run;
    }

    private function openRun(EoraPostgresConnection $db, string $id): stdClass
    {
        $r = $this->run($db, $id, true);
        $this->authorizer->authorize($db, self::RUN, Scope::plant((string) $r->plant_id, (string) $r->company_id));
        if ($r->status !== 'OPEN') {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('run.already', ['status' => (string) $r->status]));
        }

        return $r;
    }

    /** @param  list<mixed>  $bindings */
    private function transition(EoraPostgresConnection $db, stdClass $r, int $expected, string $set, array $bindings, string $action): void
    {
        $before = $this->state($db, 'production_runs', (string) $r->id);
        if ($db->update("update production_runs set {$set} where id = ? and version = ?", [...$bindings, $r->id, $expected]) === 0) {
            throw Concurrency::conflict();
        }
        $this->audit->record($db, $action, 'production_run', (string) $r->id, $before, $this->state($db, 'production_runs', (string) $r->id), [], (string) $r->plant_id);
    }

    /** The run (list representation) with its postings and what its work order has at its work center; ETag = version. */
    private function respondRun(EoraPostgresConnection $db, string $id, int $status = 200): JsonResponse
    {
        $row = $this->rows->find($db, new ProductionRunsQuery, $id) ?? throw new LogicException('Written run not visible.');
        $row['atWorkCenter'] = array_map(static fn (stdClass $m) => [
            'itemId' => (string) $m->item_id, 'itemCode' => (string) $m->item_code, 'itemName' => (string) $m->item_name,
            'lotId' => $m->lot_id === null ? null : (string) $m->lot_id, 'lotNo' => $m->lot_no === null ? null : (string) $m->lot_no,
            'qty' => (string) $m->qty, 'uomCode' => (string) $m->uom_code, 'uomDecimals' => (int) $m->decimals,
            // pieces of the process before (D-173): used one for one, so what is neither Good nor NG is a count difference
            'fromBefore' => (bool) $m->from_before,
        ], $db->select(
            "select m.item_id, i.code as item_code, i.name as item_name, m.lot_id, l.lot_no, trim_scale(sum(m.qty_signed))::text as qty, u.code as uom_code, u.decimals,
                    coalesce(m.item_id = prev.output_item_id, false) as from_before
               from production_runs r join locations ml on ml.plant_id = r.plant_id and ml.location_type = 'MAT_AT_PROD' and ml.work_center_id = r.work_center_id
               join inventory_movements m on m.wo_id = r.work_order_id and m.location_id = ml.id and m.stock_status = 'UNRESTRICTED'
               join items i on i.id = m.item_id join uoms u on u.id = i.base_uom_id left join lots l on l.id = m.lot_id
               left join work_order_stages st on st.id = r.stage_id left join work_order_stages prev on prev.work_order_id = st.work_order_id and prev.stage_no = st.stage_no - 1
              where r.id = ?
                -- D-173: of several processes at one line, only what this one consumes
                and (r.stage_id is null or m.item_id = prev.output_item_id
                     or exists (select 1 from work_order_materials wm where wm.stage_id = r.stage_id and wm.component_item_id = m.item_id))
              group by m.item_id, i.code, i.name, m.lot_id, l.lot_no, u.code, u.decimals, prev.output_item_id having sum(m.qty_signed) <> 0 order by i.code, l.lot_no",
            [$id],
        ));
        $pair = $db->selectOne(
            'select i.id, i.code, i.name, i.inspection_required from production_runs r join work_orders w on w.id = r.work_order_id
               join routing_versions v on v.id = w.routing_version_id join items i on i.id = v.paired_item_id where r.id = ?',
            [$id],
        );
        $row['pairedOutput'] = $pair === null ? null : ['itemId' => $pair->id, 'itemCode' => $pair->code, 'itemName' => $pair->name, 'inspectionRequired' => (bool) $pair->inspection_required];
        $stage = WorkOrderStages::ofRun($db, $id);
        $made = $stage?->outputItemId === null ? null : $db->selectOne('select code, name from items where id = ?', [$stage->outputItemId]);
        $row['stage'] = $stage === null ? null : ['id' => $stage->id, 'no' => $stage->no, 'processName' => $stage->processName, 'last' => $stage->outputItemId === null,
            'outputItemId' => $stage->outputItemId, 'outputItemCode' => $made?->code, 'outputItemName' => $made?->name];
        $row['plantToday'] = $this->calendar->resolve($db, (string) $row['plantId'], new DateTimeImmutable)->productionDate;

        return Concurrency::withVersion(response()->json(['data' => $row], $status), (int) $row['version']);
    }

    private function precision(string $qty, stdClass $unit, string $field): void
    {
        $dot = strpos($qty, '.');
        $decimals = $dot === false ? 0 : strlen(rtrim(substr($qty, $dot + 1), '0'));
        if ($decimals > (int) $unit->decimals) {
            throw ValidationException::withMessages([$field => (int) $unit->decimals === 0
                ? Message::of('unit.whole', ['unit' => $unit->uom])
                : Message::of('unit.decimals', ['unit' => $unit->uom, 'decimals' => $unit->decimals])]);
        }
    }

    /** @return numeric-string */
    private static function num(string $value): string
    {
        return is_numeric($value) ? $value : throw new LogicException("Not a quantity: {$value}");
    }

    private function plain(string $qty): string
    {
        return str_contains($qty, '.') ? (rtrim(rtrim($qty, '0'), '.') ?: '0') : $qty;
    }
}
