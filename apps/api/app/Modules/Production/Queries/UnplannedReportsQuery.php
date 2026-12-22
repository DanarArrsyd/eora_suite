<?php

declare(strict_types=1);

namespace App\Modules\Production\Queries;

use App\Modules\Planning\ControlTower\CtSql;
use App\Modules\Production\Http\UnplannedOutputController;
use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `production.unplanned_reports` — output reported without a work order (A15, doc 49, D-162) with its review: waiting,
 * accepted or correction needed; overdue once its review day has passed. Read with `production.unplanned.view` inside the
 * plants of its scopes.
 */
final class UnplannedReportsQuery extends QueryDefinition
{
    public const array REVIEW_STATUSES = ['PENDING', 'ACCEPTED', 'CORRECTION_NEEDED'];

    public const array REVIEW_LABELS = ['PENDING' => 'Waiting for review', 'ACCEPTED' => 'Accepted', 'CORRECTION_NEEDED' => 'Correction needed'];

    public const array REASON_LABELS = ['MATERIAL_REMNANT' => 'Leftover material', 'TRIAL_SAMPLE' => 'Trial or sample', 'URGENT_CUSTOMER' => 'Urgent customer request',
        'NG_REPLACEMENT' => 'NG replacement', 'OTHER' => 'Other'];

    /** The review day passed with nobody's review (U-5). */
    public const string OVERDUE = "(r.review_status = 'PENDING' and r.review_due_date < ".CtSql::TODAY.')';

    public function resource(): string
    {
        return 'production.unplanned_reports';
    }

    public function permission(): string
    {
        return 'production.unplanned.view';
    }

    public function from(): string
    {
        return $this->filterFrom().'
                 join uoms u on u.tenant_id = i.tenant_id and u.id = i.base_uom_id
                 left join users ur on ur.id = r.reported_by
                 left join users uv on uv.id = r.reviewed_by
                 left join inventory_documents d on d.tenant_id = r.tenant_id and d.id = r.posting_document_id';
    }

    public function filterFrom(): string
    {
        // every sortable or searched field's join (paging sorts inside this FROM)
        return 'unplanned_output_reports r
                 join plants p on p.tenant_id = r.tenant_id and p.id = r.plant_id
                 join work_orders w on w.tenant_id = r.tenant_id and w.id = r.work_order_id
                 join items i on i.tenant_id = w.tenant_id and i.id = w.item_id
                 join work_centers wc on wc.tenant_id = r.tenant_id and wc.id = r.work_center_id';
    }

    public function idColumn(): string
    {
        return 'r.id';
    }

    public function plantColumn(): string
    {
        return 'r.plant_id';
    }

    public function companyColumn(): string
    {
        return 'p.company_id';
    }

    public function fields(): array
    {
        return [
            new Field('id', 'r.id', Field::UUID, filterable: true),
            new Field('code', 'r.report_no', sortable: true, search: 'prefix'),
            new Field('reviewStatus', 'r.review_status', Field::ENUM, sortable: true, filterable: true, options: self::REVIEW_STATUSES),
            new Field('overdue', self::OVERDUE, Field::BOOLEAN, filterable: true),
            new Field('plantId', 'r.plant_id', Field::UUID, filterable: true),
            new Field('plantCode', 'p.code', sortable: true),
            new Field('productionDate', 'r.production_date::text', sortable: true),
            new Field('reviewDueDate', 'r.review_due_date::text', sortable: true),
            new Field('reasonCode', 'r.reason_code', Field::ENUM, filterable: true, options: UnplannedOutputController::REASONS),
            new Field('note', 'r.note'),
            new Field('itemId', 'w.item_id', Field::UUID, filterable: true),
            new Field('itemCode', 'i.code', sortable: true, search: 'prefix'),
            new Field('itemName', 'i.name'),
            new Field('workCenterCode', 'wc.code', sortable: true),
            new Field('workOrderId', 'r.work_order_id', Field::UUID),
            new Field('workOrderCode', 'w.wo_no', search: 'prefix'),
            new Field('qty', 'trim_scale(w.qty)::text'),
            new Field('uomCode', 'u.code'),
            new Field('postingStatus', 'd.status'),
            new Field('reportedById', 'r.reported_by', Field::UUID),
            new Field('reportedByName', 'ur.display_name'),
            new Field('reportedAt', 'r.reported_at', Field::INSTANT, sortable: true),
            new Field('reviewedByName', 'uv.display_name'),
            new Field('reviewNote', 'r.review_note'),
            new Field('version', 'r.version', Field::INTEGER),
        ];
    }

    public function title(): string
    {
        return 'Output without a work order';
    }

    /** D-092: every column of the list, with the screen's headings. */
    public function exportColumns(): array
    {
        return [
            new ExportColumn('Report', 'code'),
            new ExportColumn('Review', 'reviewStatus', labels: self::REVIEW_LABELS),
            new ExportColumn('Overdue', 'overdue', ExportColumn::BOOLEAN),
            new ExportColumn('Production date', 'productionDate', ExportColumn::DATE),
            new ExportColumn('Review by', 'reviewDueDate', ExportColumn::DATE),
            new ExportColumn('Plant', 'plantCode'),
            new ExportColumn('Work center', 'workCenterCode'),
            new ExportColumn('Part', 'itemCode'),
            new ExportColumn('Part name', 'itemName'),
            new ExportColumn('Quantity', 'qty', ExportColumn::DECIMAL),
            new ExportColumn('Unit', 'uomCode'),
            new ExportColumn('Reason', 'reasonCode', labels: self::REASON_LABELS),
            new ExportColumn('Note', 'note'),
            new ExportColumn('Work order', 'workOrderCode'),
            new ExportColumn('Reported by', 'reportedByName'),
            new ExportColumn('Reviewed by', 'reviewedByName'),
            new ExportColumn('Review note', 'reviewNote'),
        ];
    }

    public function defaultSort(): array
    {
        return [['reportedAt', true]];
    }
}
