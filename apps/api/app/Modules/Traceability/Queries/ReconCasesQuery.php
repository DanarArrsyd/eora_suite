<?php

declare(strict_types=1);

namespace App\Modules\Traceability\Queries;

use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `recon.cases` — reconciliation cases (doc 02, doc 16 §7, D-144): one row per case with its type, state, work order,
 * run and posting. Read with `recon.case.view` inside the plants of its scopes. Opened: UNMEASURED_CONSUMPTION (step 7),
 * OVER_REPORT (step 8), VARIANCE_BREACH (step 9a).
 */
final class ReconCasesQuery extends QueryDefinition
{
    public const array TYPES = ['UNMEASURED_CONSUMPTION', 'OVER_REPORT', 'VARIANCE_BREACH'];

    public const array TYPE_LABELS = ['UNMEASURED_CONSUMPTION' => 'Unmeasured consumption', 'OVER_REPORT' => 'Over-reported output', 'VARIANCE_BREACH' => 'Variance beyond tolerance'];

    public const array STATUSES = ['REQUIRED', 'EXPLAINED', 'INVESTIGATION_OPEN', 'EVIDENCE_COLLECTED', 'REVIEWED', 'APPROVED_RESOLUTION', 'CLOSED'];

    public const array STATUS_LABELS = ['REQUIRED' => 'Reconciliation required', 'EXPLAINED' => 'Explained', 'INVESTIGATION_OPEN' => 'Investigation open',
        'EVIDENCE_COLLECTED' => 'Evidence collected', 'REVIEWED' => 'Reviewed', 'APPROVED_RESOLUTION' => 'Resolution approved', 'CLOSED' => 'Closed'];

    public function resource(): string
    {
        return 'recon.cases';
    }

    public function permission(): string
    {
        return 'recon.case.view';
    }

    public function from(): string
    {
        return 'recon_cases c
                 join plants p on p.tenant_id = c.tenant_id and p.id = c.plant_id
                 join work_orders w on w.tenant_id = c.tenant_id and w.id = c.work_order_id
                 join items i on i.tenant_id = w.tenant_id and i.id = w.item_id
                 left join production_runs r on r.tenant_id = c.tenant_id and r.id = c.run_id
                 left join inventory_documents d on d.tenant_id = c.tenant_id and d.id = c.document_id
                 left join users uo on uo.id = c.created_by
                 left join users ue on ue.id = c.explained_by
                 left join users ud on ud.id = c.decided_by
                 left join inventory_documents ad on ad.tenant_id = c.tenant_id and ad.id = c.adjustment_document_id';
    }

    public function filterFrom(): string
    {
        // the searchable work order number lives on the work order: joined here too, so a search counts the same rows
        return 'recon_cases c join plants p on p.tenant_id = c.tenant_id and p.id = c.plant_id
                 join work_orders w on w.tenant_id = c.tenant_id and w.id = c.work_order_id';
    }

    public function idColumn(): string
    {
        return 'c.id';
    }

    public function plantColumn(): string
    {
        return 'c.plant_id';
    }

    public function companyColumn(): string
    {
        return 'p.company_id';
    }

    public function fields(): array
    {
        return [
            new Field('id', 'c.id', Field::UUID, filterable: true),
            new Field('code', 'c.case_no', sortable: true, search: 'prefix'),
            new Field('caseType', 'c.case_type', Field::ENUM, sortable: true, filterable: true, options: self::TYPES),
            new Field('status', 'c.status', Field::ENUM, sortable: true, filterable: true, options: self::STATUSES),
            new Field('plantId', 'c.plant_id', Field::UUID, filterable: true),
            new Field('plantCode', 'p.code'),
            new Field('workOrderId', 'c.work_order_id', Field::UUID, filterable: true),
            new Field('workOrderCode', 'w.wo_no', search: 'prefix'),
            new Field('itemCode', 'i.code'),
            new Field('runId', 'c.run_id', Field::UUID, filterable: true),
            new Field('runCode', 'r.run_no'),
            new Field('documentId', 'c.document_id', Field::UUID, filterable: true),
            new Field('documentCode', 'd.doc_no'),
            new Field('summary', 'c.summary'),
            new Field('openedByName', 'uo.display_name'),
            // M5 step 9b (D-145 C-1): the explanation and the decision
            new Field('resolutionType', 'c.resolution_type'),
            new Field('explanation', 'c.explanation'),
            new Field('evidence', 'c.evidence'),
            new Field('adjustmentDocumentCode', 'ad.doc_no'),
            new Field('explainedById', 'c.explained_by', Field::UUID),
            new Field('explainedByName', 'ue.display_name'),
            new Field('explainedAt', 'c.explained_at', Field::INSTANT),
            new Field('decidedByName', 'ud.display_name'),
            new Field('decidedAt', 'c.decided_at', Field::INSTANT),
            new Field('rejectReason', 'c.reject_reason'),
            new Field('openedAt', 'c.created_at', Field::INSTANT, sortable: true),
            new Field('version', 'c.version', Field::INTEGER),
        ];
    }

    public function title(): string
    {
        return 'Reconciliation cases';
    }

    /** D-092: every column of the list, with the screen's headings. */
    public function exportColumns(): array
    {
        return [
            new ExportColumn('Case', 'code'),
            new ExportColumn('Type', 'caseType', labels: self::TYPE_LABELS),
            new ExportColumn('Status', 'status', labels: self::STATUS_LABELS),
            new ExportColumn('Plant', 'plantCode'),
            new ExportColumn('Work order', 'workOrderCode'),
            new ExportColumn('Part', 'itemCode'),
            new ExportColumn('Run', 'runCode'),
            new ExportColumn('Posting', 'documentCode'),
            new ExportColumn('Summary', 'summary'),
            new ExportColumn('Opened by', 'openedByName'),
            new ExportColumn('Resolution', 'resolutionType'),
            new ExportColumn('Explanation', 'explanation'),
            new ExportColumn('Explained by', 'explainedByName'),
            new ExportColumn('Decided by', 'decidedByName'),
        ];
    }

    public function defaultSort(): array
    {
        return [['openedAt', true]];
    }
}
