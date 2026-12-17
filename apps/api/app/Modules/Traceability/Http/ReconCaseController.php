<?php

declare(strict_types=1);

namespace App\Modules\Traceability\Http;

use App\Modules\Traceability\Queries\ReconCasesQuery;
use App\Modules\Traceability\Variance\WorkOrderReconciler;
use App\Platform\Access\Authorizer;
use App\Platform\Access\SelfApproval;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Http\Concurrency;
use App\Platform\Http\MasterWrites;
use App\Platform\Outbox\OutboxPublisher;
use App\Platform\Query\QueryRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Traceability → Reconciliation Cases: the workflow (M5 step 9b, D-145 C-1/C-2/C-3/C-6, M5-D9, BR-REC-02/04).
 *
 * - `POST …/recon-cases/{case}/actions/explain` (`recon.case.create`: PRL, PPC; If-Match): REQUIRED → EXPLAINED with a
 *   resolution type, the explanation and evidence as text. ACTUAL_MATERIAL_LOSS_CONFIRMED names a POSTED stock
 *   adjustment of the plant; an unmeasured consumption is explained only as an APPROVED_EXCEPTION.
 * - `POST …/approve` (`recon.case.approve`: INV, CSA; never who explained; If-Match): EXPLAINED → CLOSED. BR-REC-04: a
 *   variance or over-report case closes on a FINAL work order result, or as an approved exception.
 * - `POST …/reject {reason}` (same approver; If-Match): EXPLAINED → REQUIRED, the reason shown to who explains next.
 */
final class ReconCaseController
{
    use MasterWrites {
        update as private updateRow;
    }

    private const string EXPLAIN = 'recon.case.create';

    private const string APPROVE = 'recon.case.approve';

    /** doc 16 §7 resolution types usable in M5 (PHYSICAL_DISCREPANCY_CONFIRMED needs the stock count, M7). */
    public const array RESOLUTIONS = ['MEASUREMENT_ERROR', 'UNREPORTED_OUTPUT', 'STANDARD_INCORRECT', 'PROCESS_LOSS_EXPLAINED',
        'ACTUAL_MATERIAL_LOSS_CONFIRMED', 'APPROVED_EXCEPTION'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditRecorder $audit,
        private readonly QueryRunner $rows,
        private readonly OutboxPublisher $outbox,
        private readonly WorkOrderReconciler $reconciler,
    ) {}

    /** REQUIRED → EXPLAINED: why the variance happened, with evidence, by the production leader or planner. */
    public function explain(Request $request, string $case): JsonResponse
    {
        $data = $request->validate([
            'resolutionType' => ['required', Rule::in(ReconCaseController::RESOLUTIONS)],
            'explanation' => ['required', 'string', 'min:3', 'max:2000'],
            'evidence' => ['nullable', 'string', 'max:2000'],
            'adjustmentDocumentId' => ['nullable', 'uuid'],
        ]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $c = $this->case($db, $case, self::EXPLAIN, 'REQUIRED', 'Only a case that is waiting for its explanation is explained.');
        if ($c->case_type === 'UNMEASURED_CONSUMPTION' && $data['resolutionType'] !== 'APPROVED_EXCEPTION') {
            throw ValidationException::withMessages(['resolutionType' => 'Consumption that was not measured is explained as an approved exception (measurement impossible).']);
        }
        $adjustment = null;
        if ($data['resolutionType'] === 'ACTUAL_MATERIAL_LOSS_CONFIRMED') {
            $adjustment = isset($data['adjustmentDocumentId']) ? strtolower((string) $data['adjustmentDocumentId']) : null;
            if ($adjustment === null || $db->selectOne(
                "select 1 as ok from inventory_documents d where d.id = ? and d.doc_type = 'STOCK_ADJUSTMENT' and d.status = 'POSTED' and d.plant_id = ?
                    and exists (select 1 from inventory_movements m where m.document_id = d.id and m.movement_code = 'ADJ_MINUS')",
                [$adjustment, $c->plant_id]) === null) {
                // a write-off removes stock: an adjustment that added stock is no loss (Codex on #110)
                throw ValidationException::withMessages(['adjustmentDocumentId' => 'A confirmed loss names the posted minus stock adjustment of this plant that wrote it off.']);
            }
        } elseif (isset($data['adjustmentDocumentId'])) {
            throw ValidationException::withMessages(['adjustmentDocumentId' => 'Only a confirmed material loss names a stock adjustment.']);
        }
        $evidence = self::optionalText($data['evidence'] ?? null);
        $this->updateRow($db, 'recon_cases', 'recon_case', (string) $c->id, $expected, [
            'status' => 'EXPLAINED', 'resolution_type' => $data['resolutionType'], 'explanation' => trim((string) $data['explanation']),
            'evidence' => $evidence, 'adjustment_document_id' => $adjustment,
            'explained_by' => (string) $db->selectOne('select c.actor from ctx_api.context() c')->actor, 'explained_at' => now(), 'reject_reason' => null,
        ], 'recon_case.explained', (string) $c->plant_id);

        return $this->respond($db, new ReconCasesQuery, (string) $c->id);
    }

    /** EXPLAINED → CLOSED by a second person; BR-REC-04 before a variance closes. */
    public function approve(Request $request, string $case): JsonResponse
    {
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        // the work order is locked first, as by reconcile() and a reversal's reopen: the FINAL result read below cannot
        // be superseded by a concurrent reversal before this decision commits (Codex on #110)
        $wo = $db->selectOne('select work_order_id from recon_cases where id = ?', [$this->existing($db, 'recon_cases', $case)])->work_order_id;
        if ($wo !== null) {
            $db->selectOne('select id from work_orders where id = ? for update', [$wo]);
        }
        $c = $this->case($db, $case, self::APPROVE, 'EXPLAINED', 'Only an explained case is decided.');
        $this->secondPerson($db, $c);
        // a confirmed loss closes only while its write-off stands: the adjustment is held until this commits (Codex on #110)
        if ($c->adjustment_document_id !== null && $db->selectOne(
            "select 1 as ok from inventory_documents where id = ? and status = 'POSTED' for share", [$c->adjustment_document_id]) === null) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Adjustment no longer posted',
                'The stock adjustment named as the loss was reversed: send the case back to be explained again.');
        }
        if ($c->resolution_type !== 'APPROVED_EXCEPTION' && in_array($c->case_type, ['VARIANCE_BREACH', 'OVER_REPORT'], true)) {
            $final = $db->selectOne(
                "select 1 as ok from (select gyv_status, umv_status from variance_results where work_order_id = ? and scope_type = 'WORK_ORDER'
                   order by version_no desc limit 1) v where 'FINAL' in (v.gyv_status, v.umv_status)",
                [$c->work_order_id],
            );
            if ($final === null) {
                throw new DomainProblem(409, 'RECON_NOT_FINAL', 'Not final yet',
                    'The work order result is not FINAL: close the case once it is, or have it explained as an approved exception (BR-REC-04).');
            }
            // a reversal requested since the result was written is not in its status yet (ADR-0005, Codex on #110)
            $pending = $this->reconciler->pendingReversals($db, (string) $c->work_order_id);
            if ($pending !== null) {
                throw new DomainProblem(409, 'RECON_NOT_FINAL', 'Not final yet',
                    "A reversal is requested for {$pending} and not decided yet: close the case once it is, or have it explained as an approved exception (BR-REC-04).");
            }
        }
        $this->updateRow($db, 'recon_cases', 'recon_case', (string) $c->id, $expected,
            ['status' => 'CLOSED', 'decided_by' => (string) $db->selectOne('select c.actor from ctx_api.context() c')->actor, 'decided_at' => now()],
            'recon_case.closed', (string) $c->plant_id);
        $this->outbox->publish($db, 'recon.case_closed', 'recon_case', (string) $c->id,
            ['plantId' => $c->plant_id, 'caseType' => $c->case_type, 'resolutionType' => $c->resolution_type, 'workOrderId' => $c->work_order_id]);

        return $this->respond($db, new ReconCasesQuery, (string) $c->id);
    }

    /** EXPLAINED → REQUIRED with the reason; the explanation is explained again. */
    public function reject(Request $request, string $case): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $c = $this->case($db, $case, self::APPROVE, 'EXPLAINED', 'Only an explained case is sent back.');
        $this->secondPerson($db, $c);
        $this->updateRow($db, 'recon_cases', 'recon_case', (string) $c->id, $expected,
            ['status' => 'REQUIRED', 'reject_reason' => trim((string) $data['reason'])], 'recon_case.sent_back', (string) $c->plant_id);

        return $this->respond($db, new ReconCasesQuery, (string) $c->id);
    }

    /**
     * The POSTED minus (write-off) stock adjustments of the case's plant, newest first, for the one who explains a confirmed loss
     * (`recon.case.create`): a narrow lookup, not the adjustment list (Codex on #110).
     */
    public function adjustments(string $case): JsonResponse
    {
        $db = $this->db();
        $id = $this->existing($db, 'recon_cases', $case);
        $plant = (string) $db->selectOne('select plant_id from recon_cases where id = ?', [$id])->plant_id;
        $this->authorizer->authorize($db, self::EXPLAIN, $this->plantScope($db, $plant));
        $rows = $db->select(
            "select d.id, d.doc_no, d.posted_at::text as posted_at, d.note,
                    (select string_agg(distinct i.code, ', ') from inventory_movements m join items i on i.id = m.item_id where m.document_id = d.id) as items
               from inventory_documents d where d.plant_id = ? and d.doc_type = 'STOCK_ADJUSTMENT' and d.status = 'POSTED'
                and exists (select 1 from inventory_movements m where m.document_id = d.id and m.movement_code = 'ADJ_MINUS')
              order by d.posted_at desc limit 200",
            [$plant],
        );

        return response()->json(['data' => array_map(static fn (stdClass $r) => [
            'id' => (string) $r->id, 'code' => (string) $r->doc_no, 'postedAt' => (string) $r->posted_at, 'items' => $r->items, 'note' => $r->note,
        ], $rows)]);
    }

    /** The case, locked, in a plant the actor may act in with $permission, in the expected state. */
    private function case(EoraPostgresConnection $db, string $id, string $permission, string $status, string $why): stdClass
    {
        $id = $this->existing($db, 'recon_cases', $id);
        $c = $db->selectOne('select * from recon_cases where id = ? for update', [$id]);
        $this->authorizer->authorize($db, $permission, $this->plantScope($db, (string) $c->plant_id));
        if ($c->status !== $status) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Case not in that step', $why);
        }

        return $c;
    }

    private function secondPerson(EoraPostgresConnection $db, stdClass $c): void
    {
        // D-167: the Supervisor in single-operator mode decides their own explanation
        if ((string) $db->selectOne('select c.actor from ctx_api.context() c')->actor === (string) $c->explained_by && ! app(SelfApproval::class)->allowed($db)) {
            throw new DomainProblem(403, 'SOD_VIOLATION', 'Second person required', 'Who explained a case does not decide it.');
        }
    }
}
