<?php

declare(strict_types=1);

namespace App\Modules\Production\Queries;

use App\Modules\Core\Queries\PartIdentity;
use App\Modules\Production\Application\CountDifferences;
use App\Modules\Production\Application\WorkOrderStages;
use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `production.count_differences` — pieces of a process a count did not find (A22, D-173 (7)), with the day it was found and the
 * cause once it is filled in. Those of a reversed document are gone with it. Read with `production.run.view`.
 */
final class CountDifferencesQuery extends QueryDefinition
{
    public const array CAUSE_LABELS = ['NG_NOT_RECORDED' => 'NG not recorded', 'PREVIOUS_COUNT' => 'Earlier count wrong', 'SETUP' => 'Trial or setup', 'UNKNOWN' => 'Not known yet'];

    public function resource(): string
    {
        return 'production.count_differences';
    }

    public function permission(): string
    {
        return 'production.run.view';
    }

    public function from(): string
    {
        return $this->filterFrom().'
                 join uoms u on u.tenant_id = i.tenant_id and u.id = i.base_uom_id
                 left join lots lt on lt.tenant_id = c.tenant_id and lt.id = c.lot_id
                 left join users ur on ur.id = c.created_by
                 left join users uc on uc.id = c.cause_by';
    }

    public function filterFrom(): string
    {
        return "count_differences c
                 join inventory_documents d on d.tenant_id = c.tenant_id and d.id = c.document_id and d.status = 'POSTED'
                 join plants p on p.tenant_id = c.tenant_id and p.id = c.plant_id
                 join work_orders w on w.tenant_id = c.tenant_id and w.id = c.work_order_id
                 join items i on i.tenant_id = w.tenant_id and i.id = w.item_id
                 join work_order_stages s on s.tenant_id = c.tenant_id and s.id = c.stage_id
                 join routing_operations o on o.tenant_id = s.tenant_id and o.id = s.routing_operation_id
                 join process_types t on t.tenant_id = o.tenant_id and t.id = o.process_type_id
                 join work_centers wc on wc.tenant_id = s.tenant_id and wc.id = s.work_center_id";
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
            // the production day the count was made on, not its age (owner, 2026-12-24)
            new Field('date', 'd.production_date', Field::DATE, sortable: true, filterable: true),
            new Field('plantId', 'c.plant_id', Field::UUID, filterable: true),
            new Field('plantCode', 'p.code', sortable: true),
            new Field('itemId', 'w.item_id', Field::UUID, filterable: true),
            new Field('itemCode', 'i.code', sortable: true, search: 'prefix'),
            new Field('itemName', 'i.name', search: 'contains'),
            PartIdentity::fields('w.item_id')[0],
            new Field('processName', WorkOrderStages::NAME, sortable: true),
            new Field('workCenterId', 's.work_center_id', Field::UUID, filterable: true),
            new Field('workCenterCode', 'wc.code', sortable: true),
            new Field('workOrderId', 'c.work_order_id', Field::UUID, filterable: true),
            new Field('workOrderCode', 'w.wo_no', sortable: true, search: 'prefix'),
            new Field('documentCode', 'd.doc_no', search: 'prefix'),
            new Field('lotNo', 'lt.lot_no'),
            new Field('qty', 'trim_scale(c.qty)::text'),
            new Field('uomCode', 'u.code'),
            new Field('cause', 'c.cause', Field::ENUM, filterable: true, options: CountDifferences::CAUSES),
            new Field('causeMissing', '(c.cause is null)', Field::BOOLEAN, filterable: true),
            new Field('note', 'c.note'),
            new Field('countedByName', 'ur.display_name'),
            new Field('causeByName', 'uc.display_name'),
            new Field('causeAt', 'c.cause_at', Field::INSTANT),
            new Field('version', 'c.version', Field::INTEGER),
        ];
    }

    public function title(): string
    {
        return 'Count differences';
    }

    /** D-092: every column of the list, with the screen's headings. */
    public function exportColumns(): array
    {
        return [
            new ExportColumn('Date', 'date', ExportColumn::DATE),
            new ExportColumn('Plant', 'plantCode'),
            new ExportColumn('Part', 'itemCode'),
            new ExportColumn('Part name', 'itemName'),
            new ExportColumn('Process', 'processName'),
            new ExportColumn('Work center', 'workCenterCode'),
            new ExportColumn('Work order', 'workOrderCode'),
            new ExportColumn('Document', 'documentCode'),
            new ExportColumn('Lot', 'lotNo'),
            new ExportColumn('Difference', 'qty', ExportColumn::DECIMAL),
            new ExportColumn('Unit', 'uomCode'),
            new ExportColumn('Cause', 'cause', labels: self::CAUSE_LABELS),
            new ExportColumn('Note', 'note'),
            new ExportColumn('Counted by', 'countedByName'),
        ];
    }

    public function defaultSort(): array
    {
        return [['date', true]];
    }
}
