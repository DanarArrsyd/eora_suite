<?php

declare(strict_types=1);

namespace App\Modules\Production\Http;

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Modules\Inventory\Http\ReceiptController;
use App\Modules\Planning\Http\WorkOrderController;
use App\Modules\Planning\Mps\MpsInputs;
use App\Modules\Planning\Routing\PairedOutputs;
use App\Modules\Production\Queries\UnplannedReportsQuery;
use App\Platform\Access\Authorizer;
use App\Platform\Access\Scope;
use App\Platform\Access\SelfApproval;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Http\Concurrency;
use App\Platform\Http\MasterWrites;
use App\Platform\Messages\Message;
use App\Platform\Outbox\OutboxPublisher;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Production output without a work order (A15, doc 49, D-162).
 *
 * - Report (`production.unplanned.report`, the production leader or an operator, Idempotency-Key): one transaction drafts a
 *   work order with reason UNPLANNED for the part (qty = Good + NG reported, due on the production date), releases it with
 *   the masters in force (an approved BOM, routing and map are required), re-allocates the consumed material already at
 *   the work center from the running work orders it was issued to (`MAT_REALLOCATE`), opens a run, posts the output
 *   through the normal production posting (Good → Pending QC or QC released, NG → NG area, scrap, genealogy, over-report
 *   guard), closes the run and sets the work order PRODUCTION_COMPLETE (no supply for planning). Number
 *   `UPO-<plant>-<year>-NNNN`. Material comes from RELEASED or IN_PROGRESS work orders of the plant; the reporter's scope is
 *   the plant (doc 49 U-2 as decided 2026-12-15). Two parts made together (D-164 R-3) are one report, on the part that has
 *   the routing, with the pieces of both. The pieces are finished parts, so a part whose processes are at several lines is
 *   refused, and for several processes at one line the reporter names all of them as finished (D-177, BR-OUT-13); two parts
 *   made together are exempt.
 * - Review (`production.unplanned.review`, PPC or another production leader, never the reporter, If-Match): Accepted closes
 *   the work order, or Correction needed with a reason; due within 2 working days of the production date. A correction is
 *   a reversal of the posting and a correcting posting by a production leader; a planner then closes the work order.
 */
final class UnplannedOutputController
{
    use MasterWrites;

    private const string VIEW = 'production.unplanned.view';

    private const string REPORT = 'production.unplanned.report';

    private const string REVIEW = 'production.unplanned.review';

    /** Doc 49 U-6; OTHER needs a note. */
    public const array REASONS = ['MATERIAL_REMNANT', 'TRIAL_SAMPLE', 'URGENT_CUSTOMER', 'NG_REPLACEMENT', 'OTHER'];

    /** How the consumption is measured: what was used, or what is left with the work order it came from (ADR-0003). */
    public const array METHODS = ['WEIGHED_CONSUMED', 'WEIGHED_REMAINING', 'COUNTED_REMAINING'];

    public const array DECISIONS = ['ACCEPTED', 'CORRECTION_NEEDED'];

    /** In the note of the run when the reporter stated that every process of the part is finished (D-177). */
    private const string ALL_FINISHED = 'all processes finished: ';

    /** Doc 49 U-5: working days for the review after the production date. */
    private const int REVIEW_DAYS = 2;

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditRecorder $audit,
        private readonly BusinessCalendar $calendar,
        private readonly OutboxPublisher $outbox,
        private readonly InventoryPostingService $postings,
        private readonly ProductionController $production,
        private readonly WorkOrderController $orders,
    ) {}

    public function report(Request $request): JsonResponse
    {
        $data = $request->validate([
            'workCenterId' => ['required', 'uuid'],
            'machineId' => ['nullable', 'uuid'],
            'itemId' => ['required', 'uuid'],
            'reasonCode' => ['required', Rule::in(self::REASONS)],
            'note' => ['nullable', 'string', 'max:500'],
            'productionCustomerId' => ['nullable', 'uuid'],
            'consumptions' => ['required', 'array', 'min:1', 'max:20'],
            'consumptions.*.sourceWorkOrderId' => ['required', 'uuid'],
            'consumptions.*.itemId' => ['required', 'uuid'],
            'consumptions.*.lotId' => ['nullable', 'uuid'],
            'consumptions.*.method' => ['required', Rule::in(self::METHODS)],
            'consumptions.*.qty' => ['required', 'string', 'regex:'.ProductionController::MEASURED],
            'consumptions.*.evidence' => ['required', 'string', 'min:1', 'max:200'],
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
            'noScrap' => ['nullable', 'boolean'],
            'qcLocationId' => ['nullable', 'uuid'],
            'ngLocationId' => ['nullable', 'uuid'],
            'reworkLocationId' => ['nullable', 'uuid'],
            'scrapLocationId' => ['nullable', 'uuid'],
            'overReportReason' => ['nullable', 'string', 'max:500'],
            'finishedProcesses' => ['nullable', 'array', 'max:100'],
            'finishedProcesses.*' => ['required', 'string', 'max:300'],
        ]);
        $key = (string) $request->header('Idempotency-Key', '');
        if (preg_match('/^[A-Za-z0-9._:-]{8,190}$/', $key) !== 1) {
            throw new DomainProblem(400, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency key required', 'Send an Idempotency-Key header (8–190 letters, digits, . _ : -).');
        }
        $db = $this->db();
        $wc = $db->selectOne(
            "select w.id, w.code, w.plant_id, p.code as plant_code, p.company_id,
                    (select l.id from locations l where l.plant_id = w.plant_id and l.location_type = 'MAT_AT_PROD' and l.work_center_id = w.id) as map_id
               from work_centers w join plants p on p.id = w.plant_id where w.id = ?",
            [strtolower($data['workCenterId'])],
        ) ?? throw ValidationException::withMessages(['workCenterId' => Message::of('workCenter.unknown')]);
        $plant = (string) $wc->plant_id;
        $this->authorizer->authorize($db, self::REPORT, Scope::plant($plant, (string) $wc->company_id));
        $hash = hash('sha256', json_encode(['UNPLANNED_OUTPUT', $data], JSON_THROW_ON_ERROR));
        // one request per key at a time (a parallel retry waits here, then replays); a retried request answers with what
        // its reporter reported, whatever happened since
        $db->select("select pg_advisory_xact_lock(hashtextextended(c.tenant::text || ':unplanned-output:' || ?, 0)) from ctx_api.context() c", [$key]);
        $previous = $db->selectOne('select r.id, r.request_hash, r.reported_by = c.actor as mine from unplanned_output_reports r cross join ctx_api.context() c
                                     where r.idempotency_key = ?', [$key]);
        if ($previous !== null) {
            if (! (bool) $previous->mine || ! hash_equals((string) $previous->request_hash, $hash)) {
                throw new DomainProblem(409, 'IDEMPOTENCY_KEY_REUSED', 'Idempotency key reused', 'This key was used for another request. Send a new key for a new report.');
            }

            return $this->respond($db, (string) $previous->id, 200);
        }

        $item = $db->selectOne("select i.id, i.code, i.base_uom_id from items i where i.id = ? and i.item_type = 'FINISHED' and i.status = 'ACTIVE'", [strtolower($data['itemId'])])
            ?? throw ValidationException::withMessages(['itemId' => Message::of('unplanned.part')]);
        $note = self::optionalText($data['note'] ?? null);
        if ($data['reasonCode'] === 'OTHER' && mb_strlen((string) $note) < 3) {
            throw ValidationException::withMessages(['note' => Message::of('unplanned.explain')]);
        }
        $total = static fn (string ...$fields): string => array_reduce($fields,
            static fn (string $sum, string $field): string => bcadd($sum, self::num((string) ($data[$field] ?? '0')), 6), '0');
        $made = $total('goodQty', 'ngReworkQty', 'ngRejectQty');
        $time = $this->calendar->resolve($db, $plant, new DateTimeImmutable((string) $db->selectOne('select now()::text as t')->t));
        $pair = PairedOutputs::between($db, $plant, $time->calendarDate, $time->calendarDate)[(string) $item->id] ?? null;
        $paired = ['pairedGoodQty', 'pairedNgReworkQty', 'pairedNgRejectQty'];
        if ($pair !== null && $pair->item_id !== $item->id) {
            throw ValidationException::withMessages(['itemId' => Message::of('unplanned.pairOther', ['item' => $item->code, 'pair' => $pair->item_code])]);
        }
        if ($pair !== null) {
            if (array_filter($paired, static fn (string $field): bool => isset($data[$field])) === []) {
                throw ValidationException::withMessages(['pairedGoodQty' => Message::of('unplanned.pairBoth', ['pair' => $pair->paired_item_code])]);
            }
            $second = $total(...$paired);
            $made = bccomp($second, $made, 6) > 0 ? $second : $made;
        } elseif (array_filter($paired, static fn (string $field): bool => isset($data[$field])) !== []) {
            throw ValidationException::withMessages(['pairedGoodQty' => Message::of('unplanned.alone')]);
        }
        if (bccomp($made, '0', 6) <= 0) {
            throw ValidationException::withMessages(['goodQty' => Message::of('unplanned.nothing')]);
        }
        // the work order of a pair is for whole cycles (a sheet or a stroke); what was made is what is posted
        $ordered = $pair === null ? $this->plain($made) : PairedOutputs::roundUp($made, self::num($pair->versions[0]->pairs_per_sheet));
        $customer = isset($data['productionCustomerId']) ? strtolower($data['productionCustomerId']) : null;
        if ($customer !== null && $db->selectOne('select 1 as ok from customers where id = ?', [$customer]) === null) {
            throw ValidationException::withMessages(['productionCustomerId' => Message::of('customer.unknown')]);
        }
        $machine = isset($data['machineId']) ? strtolower($data['machineId']) : null;
        if ($machine !== null && $db->selectOne("select 1 as ok from machines where id = ? and work_center_id = ? and status = 'ACTIVE'", [$machine, $wc->id]) === null) {
            throw ValidationException::withMessages(['machineId' => Message::of('machine.active')]);
        }
        if ($wc->map_id === null) {
            throw DomainProblem::because(409, 'NO_VIRTUAL_LOCATION', Message::of('workCenter.notSetUp', ['workCenter' => $wc->code]));
        }

        $day = $time->productionDate;
        // a night shift reports on yesterday's production date; a work order is never due before today's calendar date
        $due = max($day, $time->calendarDate);
        $year = (int) substr($time->calendarDate, 0, 4);
        $counter = fn (string $type) => (int) $db->selectOne(
            'insert into document_counters (tenant_id, plant_id, doc_type, year, last_no) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, 1)
             on conflict (tenant_id, plant_id, doc_type, year) do update set last_no = document_counters.last_no + 1 returning last_no',
            [$plant, $type, $year],
        )->last_no;

        // 1. the work order of the report (U-9) and the report itself, which the database needs for every later step
        $woNo = sprintf('WO-%s-%d-%04d', $wc->plant_code, $year, $counter('WORK_ORDER'));
        $woId = (string) $db->selectOne(
            "insert into work_orders (tenant_id, plant_id, wo_no, item_id, uom_id, qty, due_date, reason_code, note, production_customer_id)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, 'UNPLANNED', ?, ?) returning id",
            [$plant, $woNo, $item->id, $item->base_uom_id, $ordered, $due, $note, $customer],
        )->id;
        $this->audit->record($db, 'work_order.created', 'work_order', $woId, null, $this->state($db, 'work_orders', $woId), ['woNo' => $woNo], $plant);
        $reportNo = sprintf('UPO-%s-%d-%04d', $wc->plant_code, $year, $counter('UNPLANNED_OUTPUT'));
        $reportId = (string) $db->selectOne(
            'insert into unplanned_output_reports (tenant_id, plant_id, report_no, work_order_id, work_center_id, reason_code, note, production_date, review_due_date,
                                                   reported_by, reported_at, idempotency_key, request_hash)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?, (select c.actor from ctx_api.context() c), now(), ?, ?) returning id',
            [$plant, $reportNo, $woId, $wc->id, $data['reasonCode'], $note, $day, $this->reviewDue($db, $plant, $day), $key, $hash],
        )->id;
        $this->orders->releaseGenerated($db, $woId);
        // the release ran the commit checks now; the postings below are checked as a whole again, after their legs are written
        $db->statement('set constraints all deferred');
        $wo = $db->selectOne('select w.id, w.plant_id, w.wo_no, w.status, w.version, w.routing_version_id, w.bom_version_id, p.code as plant_code, p.company_id
                                from work_orders w join plants p on p.id = w.plant_id where w.id = ?', [$woId]) ?? throw new LogicException('Reported WO not visible.');
        // D-177: one report is of one line, so it cannot be of a part that passes several; two parts made together are exempt
        $processes = $this->processes($db, (string) $wo->routing_version_id);
        $workCenters = self::lines($processes);
        if ($pair === null && count($workCenters) > 1) {
            throw ValidationException::withMessages(['itemId' => Message::of('unplanned.severalLines', ['item' => $item->code, 'workCenters' => implode(', ', $workCenters)])]);
        }
        // U-3: the BOM, the routing and their approved map, as engineering released them
        if ($db->selectOne("select 1 as ok from bom_routing_maps where bom_version_id = ? and routing_version_id = ? and status = 'APPROVED'",
            [$wo->bom_version_id, $wo->routing_version_id]) === null) {
            throw DomainProblem::because(409, 'WO_MASTER_MISSING', Message::of('unplanned.noMap'));
        }
        $db->selectOne('select 1 as ok from routing_operations where routing_version_id = ? and work_center_id = ?', [$wo->routing_version_id, $wc->id])
            ?? throw ValidationException::withMessages(['workCenterId' => Message::of('unplanned.notOnRouting', ['workCenter' => $wc->code])]);
        // trimmed as the request is: an imported name may end in a non-breaking space
        $names = array_map(Str::trim(...), array_column($processes, 'name'));
        $finished = implode(', ', $names);
        $several = $pair === null && count($processes) > 1;
        // the names, not a yes: a statement read before the routing changed does not cover the processes of today
        if ($several && ($data['finishedProcesses'] ?? []) !== $names) {
            throw ValidationException::withMessages(['finishedProcesses' => Message::of('unplanned.allProcesses', ['item' => $item->code, 'processes' => $finished])]);
        }

        // 2. the consumed material moves from the work orders it was issued to (U-4); held until the posting commits
        $lines = [];
        foreach (array_values($data['consumptions']) as $i => $c) {
            // locked in the order postings lock (item, lot), then by work order, so two reports never wait on each other
            $k = strtolower($c['itemId']).'|'.strtolower((string) ($c['lotId'] ?? '')).'|'.strtolower($c['sourceWorkOrderId']);
            if (isset($lines[$k])) {
                throw ValidationException::withMessages(["consumptions.{$i}.lotId" => Message::of('unplanned.lotOnce')]);
            }
            $lines[$k] = ['i' => $i] + $c;
        }
        ksort($lines);
        $legs = [];
        $consumptions = [];
        $measures = [];
        foreach ($lines as $line) {
            $i = $line['i'];
            $itemId = strtolower($line['itemId']);
            $lot = isset($line['lotId']) ? strtolower($line['lotId']) : null;
            $source = $db->selectOne("select id, wo_no from work_orders where id = ? and plant_id = ? and status in ('RELEASED', 'IN_PROGRESS') and id <> ?",
                [strtolower($line['sourceWorkOrderId']), $plant, $woId])
                ?? throw ValidationException::withMessages(["consumptions.{$i}.sourceWorkOrderId" => Message::of('unplanned.runningWorkOrder')]);
            $mu = $db->selectOne('select u.code as uom, u.decimals from work_order_materials m join items i on i.id = m.component_item_id join uoms u on u.id = i.base_uom_id
                                   where m.work_order_id = ? and m.component_item_id = ? limit 1', [$woId, $itemId])
                ?? throw ValidationException::withMessages(["consumptions.{$i}.itemId" => Message::of('unplanned.notInBom')]);
            $this->precision((string) $line['qty'], $mu, "consumptions.{$i}.qty");
            $db->select("select id from stock_balances where location_id = ? and item_id = ? and lot_id is not distinct from ?::uuid and stock_status = 'UNRESTRICTED' for update",
                [$wc->map_id, $itemId, $lot]);
            $there = self::num((string) $db->selectOne(
                "select coalesce(sum(qty_signed), 0)::text as q from inventory_movements
                  where wo_id = ? and location_id = ? and item_id = ? and lot_id is not distinct from ?::uuid and stock_status = 'UNRESTRICTED'",
                [$source->id, $wc->map_id, $itemId, $lot],
            )->q);
            $measured = self::num((string) $line['qty']);
            $used = $line['method'] === 'WEIGHED_CONSUMED' ? $measured : bcsub($there, $measured, 6);
            if (bccomp($used, '0', 6) <= 0) {
                throw ValidationException::withMessages(["consumptions.{$i}.qty" => match (true) {
                    bccomp($there, '0', 6) <= 0 => Message::of('consume.noneAt', ['workOrder' => $source->wo_no, 'workCenter' => $wc->code]),
                    $line['method'] === 'WEIGHED_CONSUMED' => Message::of('consume.enterQty'),
                    default => Message::of('consume.leftLess', ['qty' => $this->plain($there), 'unit' => $mu->uom, 'workOrder' => $source->wo_no]),
                }]);
            }
            if (bccomp($used, $there, 6) > 0) {
                throw DomainProblem::because(409, 'INSUFFICIENT_STOCK', Message::of('consume.onlyHasAt', ['workOrder' => $source->wo_no, 'there' => $this->plain($there), 'unit' => $mu->uom, 'workCenter' => $wc->code, 'used' => $this->plain($used)]));
            }
            $legs[] = new PostingLeg('RETURN_FROM_PROD', (string) $wc->map_id, $itemId, $lot, 'UNRESTRICTED', '-'.$this->plain($used), woId: (string) $source->id);
            $legs[] = new PostingLeg('ISSUE_TO_PROD', (string) $wc->map_id, $itemId, $lot, 'UNRESTRICTED', $this->plain($used), woId: $woId);
            // ADR-0003: what was measured, kept on the re-allocation (the consumption below records what the unplanned WO used)
            $measures[] = "{$line['method']} {$this->plain($measured)} {$mu->uom} ({$source->wo_no}, ".trim((string) $line['evidence']).')';
            // the unplanned work order uses all it received: what is left stays with the work order it came from
            $consumption = ['itemId' => $itemId, 'lotId' => $lot, 'method' => $line['method'],
                'qty' => $line['method'] === 'WEIGHED_CONSUMED' ? $this->plain($used) : '0', 'evidence' => trim((string) $line['evidence']), 'used' => $used];
            // one lot (or an item without lots) from several work orders is consumed once, as what was used of it in all; each
            // measurement stays on the re-allocation
            $same = $consumptions["{$itemId}|{$lot}"] ?? null;
            if ($same !== null) {
                $used = bcadd($same['used'], $used, 6);
                $consumption = ['method' => 'WEIGHED_CONSUMED', 'qty' => $this->plain($used), 'evidence' => mb_substr("{$same['evidence']}; {$consumption['evidence']}", 0, 200), 'used' => $used] + $consumption;
            }
            $consumptions["{$itemId}|{$lot}"] = $consumption;
        }
        $this->postings->post($db, new PostingCommand('MAT_REALLOCATE', $plant, "{$key}:material", $legs,
            note: mb_substr("{$reportNo}: material at {$wc->code} to {$woNo}; ".implode('; ', $measures), 0, 500), sourceType: 'work_order', sourceId: $woId, requestHash: $hash));

        $db->statement('set constraints all deferred');

        // 3. the run and its posting, as any run (BR-OUT-01..08, BR-CON-03, over-report guard); the run closes and the work
        // order stops at production complete: no supply for planning, its posting still reversible until the review
        $runId = $this->production->startRun($db, $wo, (string) $wc->id, $machine,
            Str::limit("{$reportNo} unplanned output".($several ? '; '.self::ALL_FINISHED.$finished : ''), 499, '…'));
        $posting = $this->production->postRun($db, $this->production->runForPosting($db, $runId), [
            'consumptions' => array_map(static fn (array $c): array => array_diff_key($c, ['used' => 1]), array_values($consumptions)),
            'goodQty' => $data['goodQty'] ?? null, 'ngReworkQty' => $data['ngReworkQty'] ?? null, 'ngRejectQty' => $data['ngRejectQty'] ?? null,
            ...array_intersect_key($data, array_flip($paired)),
            'scrap' => $data['scrap'] ?? [], 'noScrap' => $data['noScrap'] ?? null,
            'qcLocationId' => $data['qcLocationId'] ?? null, 'ngLocationId' => $data['ngLocationId'] ?? null, 'reworkLocationId' => $data['reworkLocationId'] ?? null, 'scrapLocationId' => $data['scrapLocationId'] ?? null,
            'overReportReason' => $data['overReportReason'] ?? null, 'note' => $note,
        ], "{$key}:output");
        $before = $this->state($db, 'production_runs', $runId);
        $db->update("update production_runs set status = 'CLOSED', closed_by = (select c.actor from ctx_api.context() c), closed_at = now() where id = ?", [$runId]);
        $this->audit->record($db, 'production_run.closed', 'production_run', $runId, $before, $this->state($db, 'production_runs', $runId), [], $plant);
        $this->outbox->publish($db, 'production.run_closed', 'production_run', $runId, ['plantId' => $plant]);
        $this->orders->completeReported($db, $woId);

        $db->update('update unplanned_output_reports set run_id = ?, posting_document_id = ? where id = ?', [$runId, $posting->documentId, $reportId]);
        $this->audit->record($db, 'unplanned_output.reported', 'unplanned_output_report', $reportId, null, $this->state($db, 'unplanned_output_reports', $reportId),
            ['reportNo' => $reportNo, 'woNo' => $woNo], $plant);
        $this->outbox->publish($db, 'production.unplanned_reported', 'unplanned_output_report', $reportId, ['plantId' => $plant, 'workOrderId' => $woId]);

        return $this->respond($db, $reportId, 201);
    }

    /**
     * What the report form offers, for who may report (an operator reads no master data): the work centers, and for a chosen
     * one its machines, the material running work orders have there, the finished parts it can make today with an approved
     * BOM, routing and map (U-3), and the scrap items. A part whose processes are at several lines is listed as not
     * reportable, with those lines (D-177).
     */
    public function options(Request $request): JsonResponse
    {
        $data = $request->validate(['workCenterId' => ['nullable', 'uuid']]);
        $db = $this->db();
        $scopes = $this->authorizer->requireAnyOf($db, [self::REPORT]);
        $centers = array_values(array_filter($db->select(
            "select w.id, w.code, w.name, w.plant_id, p.code as plant_code, p.company_id, l.id as map_id
               from work_centers w join plants p on p.id = w.plant_id
               join locations l on l.plant_id = w.plant_id and l.location_type = 'MAT_AT_PROD' and l.work_center_id = w.id
              where w.status = 'ACTIVE' order by p.code, w.code",
        ), static fn (stdClass $w): bool => array_filter($scopes, static fn (Scope $s): bool => $s->covers(Scope::plant((string) $w->plant_id, (string) $w->company_id))) !== []));
        $out = ['workCenters' => array_map(static fn (stdClass $w) => ['id' => (string) $w->id, 'code' => (string) $w->code, 'name' => (string) $w->name,
            'plantId' => (string) $w->plant_id, 'plantCode' => (string) $w->plant_code], $centers),
            'machines' => [], 'materials' => [], 'parts' => [], 'scrapItems' => []];
        if (! isset($data['workCenterId'])) {
            return response()->json(['data' => $out]);
        }
        $id = strtolower($data['workCenterId']);
        $wc = array_values(array_filter($centers, static fn (stdClass $w): bool => (string) $w->id === $id))[0]
            ?? throw ValidationException::withMessages(['workCenterId' => Message::of('workCenter.active')]);
        $today = $this->calendar->resolve($db, (string) $wc->plant_id, new DateTimeImmutable((string) $db->selectOne('select now()::text as t')->t))->calendarDate;
        $out['machines'] = array_map(static fn (stdClass $m) => ['id' => (string) $m->id, 'code' => (string) $m->code, 'name' => (string) $m->name],
            $db->select("select id, code, name from machines where work_center_id = ? and status = 'ACTIVE' order by code", [$id]));
        $out['materials'] = array_map(static fn (stdClass $m) => [
            'workOrderId' => (string) $m->wo_id, 'workOrderCode' => (string) $m->wo_no, 'itemId' => (string) $m->item_id, 'itemCode' => (string) $m->item_code, 'itemName' => (string) $m->item_name,
            'lotId' => $m->lot_id === null ? null : (string) $m->lot_id, 'lotNo' => $m->lot_no === null ? null : (string) $m->lot_no,
            'ownerCustomerId' => $m->owner_customer_id === null ? null : (string) $m->owner_customer_id, 'ownerCode' => $m->owner_code === null ? null : (string) $m->owner_code,
            'qty' => (string) $m->qty, 'uomCode' => (string) $m->uom, 'uomDecimals' => (int) $m->decimals,
        ], $db->select(
            "select m.wo_id, w.wo_no, m.item_id, i.code as item_code, i.name as item_name, m.lot_id, lt.lot_no, lt.owner_customer_id, c.code as owner_code,
                    trim_scale(sum(m.qty_signed))::text as qty, u.code as uom, u.decimals
               from inventory_movements m join work_orders w on w.id = m.wo_id and w.status in ('RELEASED', 'IN_PROGRESS') and w.plant_id = ?
               join items i on i.id = m.item_id join uoms u on u.id = i.base_uom_id left join lots lt on lt.id = m.lot_id left join customers c on c.id = lt.owner_customer_id
              where m.location_id = ? and m.stock_status = 'UNRESTRICTED'
              group by m.wo_id, w.wo_no, m.item_id, i.code, i.name, m.lot_id, lt.lot_no, lt.owner_customer_id, c.code, u.code, u.decimals
             having sum(m.qty_signed) > 0 order by i.code, lt.lot_no nulls first, w.wo_no",
            [$wc->plant_id, $wc->map_id],
        ));
        // the masters a release takes today (WorkOrderController::snapshotRelease), on a routing that passes this work center;
        // the second part of a pair is reported with the first, as report() asks
        $pairs = PairedOutputs::between($db, (string) $wc->plant_id, $today, $today);
        $out['parts'] = array_map(static fn (stdClass $p) => [
            'reportable' => $p->paired_code !== null || count(self::lines(self::decoded((string) $p->processes))) <= 1,
            'workCenterCodes' => self::lines(self::decoded((string) $p->processes)), 'processes' => array_column(self::decoded((string) $p->processes), 'name'),
            'id' => (string) $p->id, 'code' => (string) $p->code, 'name' => (string) $p->name, 'uomCode' => (string) $p->uom, 'uomDecimals' => (int) $p->decimals,
            'pairedItemCode' => $p->paired_code === null ? null : (string) $p->paired_code, 'materialItemIds' => json_decode((string) $p->materials, true, flags: JSON_THROW_ON_ERROR),
        ], array_values(array_filter($db->select(
            "select i.id, i.code, i.name, u.code as uom, u.decimals, second.code as paired_code,
                    (select coalesce(json_agg(distinct l.component_item_id), '[]'::json) from bom_lines l where l.bom_version_id = b.id)::text as materials,
                    ".self::PROCESSES." as processes
               from items i join uoms u on u.id = i.base_uom_id
               join lateral (select v.id from bom_versions v where v.item_id = i.id and v.status in ('APPROVED', 'SUPERSEDED') and v.effective_from <= ?::date
                                and (v.effective_to is null or v.effective_to >= ?::date) order by v.effective_from desc limit 1) b on true
               join lateral (select v.id, v.paired_item_id from routings r join routing_versions v on v.routing_id = r.id
                              where r.plant_id = ? and r.item_id = i.id and r.routing_kind = 'PRIMARY' and r.status = 'ACTIVE' and v.status in ('APPROVED', 'SUPERSEDED')
                                and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date) order by v.effective_from desc limit 1) rv on true
               left join items second on second.id = rv.paired_item_id
              where i.item_type = 'FINISHED' and i.status = 'ACTIVE'
                and exists (select 1 from routing_operations o where o.routing_version_id = rv.id and o.work_center_id = ?)
                and exists (select 1 from bom_routing_maps m where m.bom_version_id = b.id and m.routing_version_id = rv.id and m.status = 'APPROVED')
              order by i.code",
            [$today, $today, $wc->plant_id, $today, $today, $id],
        ), static fn (stdClass $p): bool => ! isset($pairs[(string) $p->id]) || (string) $pairs[(string) $p->id]->item_id === (string) $p->id)));
        $out['scrapItems'] = array_map(static fn (stdClass $s) => ['id' => (string) $s->id, 'code' => (string) $s->code, 'name' => (string) $s->name, 'uomCode' => (string) $s->uom,
            'uomDecimals' => (int) $s->decimals],
            $db->select("select i.id, i.code, i.name, u.code as uom, u.decimals from items i join uoms u on u.id = i.base_uom_id where i.item_type = 'SCRAP' and i.status = 'ACTIVE' order by i.code"));

        return response()->json(['data' => $out]);
    }

    /** A report with what it made and used, for its review. */
    public function show(string $report): JsonResponse
    {
        $db = $this->db();

        return $this->respond($db, (string) $this->visible($db, $report)->id);
    }

    /** Accepted, or Correction needed with a reason (If-Match): by planning or another production leader, never the reporter. */
    public function review(Request $request, string $report): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(self::DECISIONS)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $note = self::optionalText($data['note'] ?? null);
        if ($data['decision'] === 'CORRECTION_NEEDED' && mb_strlen((string) $note) < 3) {
            throw ValidationException::withMessages(['note' => Message::of('unplanned.whatToCorrect')]);
        }
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $row = $this->visible($db, $report, true);
        $this->authorizer->authorize($db, self::REVIEW, Scope::plant((string) $row->plant_id, (string) $row->company_id));
        // D-167: the Supervisor in single-operator mode reviews their own report
        if ($db->selectOne('select 1 as self from ctx_api.context() c where c.actor = ?', [$row->reported_by]) !== null && ! app(SelfApproval::class)->allowed($db)) {
            throw DomainProblem::because(403, 'SOD_VIOLATION', Message::of('unplanned.ownReport'));
        }
        if ($row->review_status !== 'PENDING') {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('unplanned.reviewed', ['report' => $row->report_no]));
        }
        $before = $this->state($db, 'unplanned_output_reports', (string) $row->id);
        if ($db->update(
            'update unplanned_output_reports set review_status = ?, reviewed_by = (select c.actor from ctx_api.context() c), reviewed_at = now(), review_note = ?
              where id = ? and version = ?',
            [$data['decision'], $note, $row->id, $expected],
        ) === 0) {
            throw Concurrency::conflict();
        }
        // the accepted review closes the work order (reconciled at close); after a correction a planner closes it
        if ($data['decision'] === 'ACCEPTED'
            && $db->selectOne("select 1 as ok from work_orders where id = ? and status = 'PRODUCTION_COMPLETE'", [$row->work_order_id]) !== null) {
            $this->orders->closeReported($db, (string) $row->work_order_id);
        }
        $this->audit->record($db, 'unplanned_output.reviewed', 'unplanned_output_report', (string) $row->id, $before,
            $this->state($db, 'unplanned_output_reports', (string) $row->id), ['decision' => $data['decision']], (string) $row->plant_id);
        $this->outbox->publish($db, 'production.unplanned_reviewed', 'unplanned_output_report', (string) $row->id,
            ['plantId' => $row->plant_id, 'decision' => $data['decision']]);

        return $this->respond($db, (string) $row->id);
    }

    /** SQL: the processes of routing version `rv` in order, as JSON [{name, line}]; a type used twice with its step key (as WorkOrderStages::NAME). */
    private const string PROCESSES = "(select coalesce(json_agg(json_build_object('line', pw.code, 'name',
                              case when exists (select 1 from routing_operations xo where xo.routing_version_id = rv.id and xo.id <> po.id and xo.process_type_id = po.process_type_id)
                                   then pt.name || ' (' || coalesce(po.step_key, 'OP' || po.op_seq) || ')' else pt.name end) order by po.op_seq), '[]'::json)
                       from routing_operations po join process_types pt on pt.id = po.process_type_id join work_centers pw on pw.id = po.work_center_id
                      where po.routing_version_id = rv.id)::text";

    /** @return list<array{name: string, line: string}> */
    private function processes(EoraPostgresConnection $db, string $version): array
    {
        return self::decoded((string) ($db->selectOne('select '.self::PROCESSES.' as processes from routing_versions rv where rv.id = ?', [$version])
            ?? throw new LogicException('Released routing not visible.'))->processes);
    }

    /** @return list<array{name: string, line: string}> */
    private static function decoded(string $processes): array
    {
        return json_decode($processes, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<array{name: string, line: string}>  $processes
     * @return list<string> the codes of their work centers, each once
     */
    private static function lines(array $processes): array
    {
        return array_values(array_unique(array_column($processes, 'line')));
    }

    /** A report in the reader's plants (404 otherwise). */
    private function visible(EoraPostgresConnection $db, string $id, bool $lock = false): stdClass
    {
        $id = $this->existing($db, 'unplanned_output_reports', $id);
        $row = $db->selectOne('select r.*, p.company_id from unplanned_output_reports r join plants p on p.id = r.plant_id where r.id = ?'.($lock ? ' for update of r' : ''), [$id])
            ?? throw new NotFoundHttpException;
        $scopes = $this->authorizer->requireAnyOf($db, [self::VIEW]);
        if (! array_filter($scopes, static fn (Scope $s) => $s->covers(Scope::plant((string) $row->plant_id, (string) $row->company_id)))) {
            throw new NotFoundHttpException;
        }

        return $row;
    }

    private function respond(EoraPostgresConnection $db, string $id, int $status = 200): JsonResponse
    {
        $r = $db->selectOne(
            'select r.id, r.report_no, r.plant_id, r.work_order_id, w.wo_no, w.status as wo_status, w.item_id, i.code as item_code, i.name as item_name, second.code as paired_item_code,
                    trim_scale(w.qty)::text as qty, r.work_center_id, c.code as work_center_code, r.run_id, pr.run_no, r.posting_document_id, d.doc_no as posting_doc_no,
                    r.reason_code, r.note, r.production_date::text as production_date, r.review_due_date::text as review_due_date, r.reported_by, r.reported_at,
                    r.review_status, r.reviewed_by, r.reviewed_at, r.review_note, r.version, u.code as uom, p.code as plant_code, d.status as posting_status,
                    ur.display_name as reported_by_name, uv.display_name as reviewed_by_name, mc.code as machine_code, pr.note as run_note, '.UnplannedReportsQuery::OVERDUE.' as overdue
               from unplanned_output_reports r join work_orders w on w.id = r.work_order_id join items i on i.id = w.item_id
               join uoms u on u.id = i.base_uom_id join plants p on p.id = r.plant_id left join users ur on ur.id = r.reported_by left join users uv on uv.id = r.reviewed_by
               left join routing_versions rv on rv.id = w.routing_version_id left join items second on second.id = rv.paired_item_id
               join work_centers c on c.id = r.work_center_id left join production_runs pr on pr.id = r.run_id left join machines mc on mc.id = pr.machine_id
               left join inventory_documents d on d.id = r.posting_document_id where r.id = ?',
            [$id],
        ) ?? throw new LogicException('Written report not visible.');
        // what stands now: the posting that corrected the reported one, else the reported one (also when it is reversed)
        $stands = $r->run_id === null ? null : $db->selectOne(
            "select id, doc_no from inventory_documents where doc_type = 'PRODUCTION_POSTING' and source_id = ? and status = 'POSTED' order by posted_at desc limit 1", [$r->run_id]);
        $corrected = $stands !== null && $stands->id !== $r->posting_document_id;
        // pieces per part and category, material used and scrap; the material names the work orders it was issued to (U-4)
        $legs = $r->posting_document_id === null ? [] : $db->select(
            "select m.movement_code, i.code as item_code, i.name as item_name, lt.lot_no, u.code as uom, trim_scale(sum(abs(m.qty_signed)))::text as qty,
                    case when m.movement_code = 'CONSUME' then (select string_agg(distinct w.wo_no, ', ') from inventory_documents a
                        join inventory_movements am on am.document_id = a.id and am.movement_code = 'RETURN_FROM_PROD' join work_orders w on w.id = am.wo_id
                       where a.doc_type = 'MAT_REALLOCATE' and a.source_type = 'work_order' and a.source_id = ? and am.item_id = m.item_id and am.lot_id is not distinct from m.lot_id) end as wo_no
               from inventory_movements m join locations l on l.id = m.location_id and l.location_type not like 'V\\_%'
               join items i on i.id = m.item_id join uoms u on u.id = m.uom_id left join lots lt on lt.id = m.lot_id
              where m.document_id = ? group by m.movement_code, m.item_id, m.lot_id, i.code, i.name, lt.lot_no, u.code order by i.code, m.movement_code, lt.lot_no",
            [$r->work_order_id, $corrected ? $stands->id : $r->posting_document_id],
        );
        $of = static fn (string ...$codes): array => array_values(array_map(static fn (stdClass $l) => ['category' => (string) $l->movement_code, 'itemCode' => (string) $l->item_code,
            'itemName' => (string) $l->item_name, 'lotNo' => $l->lot_no === null ? null : (string) $l->lot_no, 'qty' => (string) $l->qty, 'uomCode' => (string) $l->uom,
            'workOrderCode' => $l->wo_no === null ? null : (string) $l->wo_no],
            array_filter($legs, static fn (stdClass $l): bool => in_array($l->movement_code, $codes, true))));

        return Concurrency::withVersion(response()->json(['data' => [
            'id' => $r->id, 'reportNo' => $r->report_no, 'plantId' => $r->plant_id,
            'workOrderId' => $r->work_order_id, 'woNo' => $r->wo_no, 'workOrderStatus' => $r->wo_status,
            'itemId' => $r->item_id, 'itemCode' => $r->item_code, 'itemName' => $r->item_name,
            'pairedItemCode' => $r->paired_item_code, 'qty' => $r->qty,
            'workCenterId' => $r->work_center_id, 'workCenterCode' => $r->work_center_code,
            'runId' => $r->run_id, 'runNo' => $r->run_no, 'postingDocumentId' => $r->posting_document_id, 'postingDocNo' => $r->posting_doc_no,
            'reasonCode' => $r->reason_code, 'note' => $r->note, 'productionDate' => $r->production_date, 'reviewDueDate' => $r->review_due_date,
            'reportedBy' => $r->reported_by, 'reportedAt' => $r->reported_at,
            'reviewStatus' => $r->review_status, 'reviewedBy' => $r->reviewed_by, 'reviewedAt' => $r->reviewed_at, 'reviewNote' => $r->review_note,
            'plantCode' => $r->plant_code, 'uomCode' => $r->uom, 'machineCode' => $r->machine_code, 'postingStatus' => $r->posting_status, 'overdue' => (bool) $r->overdue,
            // the processes the reporter stated as finished, in the words of that day (D-177); null for a part with one process and for reports from before the rule
            'finishedStatement' => str_contains((string) $r->run_note, self::ALL_FINISHED) ? explode(self::ALL_FINISHED, (string) $r->run_note, 2)[1] : null,
            'reportedByName' => $r->reported_by_name, 'reviewedByName' => $r->reviewed_by_name,
            'output' => $of('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT'), 'material' => $of('CONSUME'),
            'correctionDocNo' => $corrected ? (string) $stands->doc_no : null, 'scrap' => $of('OUTPUT_SCRAP'),
            'version' => (int) $r->version,
        ]], $status), (int) $r->version);
    }

    /** The production date plus REVIEW_DAYS working days of the plant (Monday–Saturday and the plant calendar, D-123). */
    private function reviewDue(EoraPostgresConnection $db, string $plant, string $day): string
    {
        $end = (new DateTimeImmutable($day))->modify('+40 days')->format('Y-m-d');
        $days = MpsInputs::workingDays($db, $plant, $day, $end);
        $d = new DateTimeImmutable($day);
        for ($left = self::REVIEW_DAYS; $left > 0;) {
            $d = $d->modify('+1 day');
            if ($days->isWorking($d->format('Y-m-d'))) {
                $left--;
            }
        }

        return $d->format('Y-m-d');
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
