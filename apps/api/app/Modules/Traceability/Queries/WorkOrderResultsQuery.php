<?php

declare(strict_types=1);

namespace App\Modules\Traceability\Queries;

use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `recon.wo_results` — reconciliation results of work orders (M5 step 9a, ADR-0005, D-145 C-5): every version, the
 * latest first; T, pieces, GYV / PvS / UMV with status (FINAL once the WO is closed and everything is measured and
 * released), breaches, what is missing and why a result is not final yet. Read with `recon.case.view` or
 * `planning.wo.view` inside the plants of their scopes.
 */
final class WorkOrderResultsQuery extends QueryDefinition
{
    public const array STATUSES = ['NOT_CALCULABLE', 'PROVISIONAL', 'FINAL'];

    public function resource(): string
    {
        return 'recon.wo_results';
    }

    public function permission(): string
    {
        return 'recon.case.view';
    }

    public function permissions(): array
    {
        return ['recon.case.view', 'planning.wo.view'];
    }

    public function from(): string
    {
        return "variance_results v
                 join plants p on p.tenant_id = v.tenant_id and p.id = v.plant_id and v.scope_type = 'WORK_ORDER'
                 join work_orders w on w.tenant_id = v.tenant_id and w.id = v.work_order_id
                 join items i on i.tenant_id = w.tenant_id and i.id = w.item_id
                 join uoms u on u.tenant_id = i.tenant_id and u.id = i.base_uom_id
                 left join users uc on uc.id = v.created_by
                 left join recon_cases c on c.tenant_id = v.tenant_id and c.variance_result_id = v.id";
    }

    public function filterFrom(): string
    {
        // the searchable / sortable work order number lives on the work order (Codex on #109)
        return "variance_results v join plants p on p.tenant_id = v.tenant_id and p.id = v.plant_id and v.scope_type = 'WORK_ORDER'
                 join work_orders w on w.tenant_id = v.tenant_id and w.id = v.work_order_id";
    }

    public function idColumn(): string
    {
        return 'v.id';
    }

    public function plantColumn(): string
    {
        return 'v.plant_id';
    }

    public function companyColumn(): string
    {
        return 'p.company_id';
    }

    public function fields(): array
    {
        return [
            new Field('id', 'v.id', Field::UUID, filterable: true),
            new Field('workOrderId', 'v.work_order_id', Field::UUID, filterable: true),
            new Field('workOrderCode', 'w.wo_no', sortable: true, search: 'prefix'),
            new Field('itemCode', 'i.code'),
            new Field('uomCode', 'u.code'),
            new Field('plantId', 'v.plant_id', Field::UUID, filterable: true),
            new Field('plantCode', 'p.code'),
            new Field('versionNo', 'v.version_no', Field::INTEGER, sortable: true),
            new Field('postings', "(v.inputs->>'postings')::int", Field::INTEGER),
            new Field('theoreticalQty', 'trim_scale(v.t)::text'),
            new Field('accountedQty', 'trim_scale(v.accounted)::text'),
            new Field('goodQty', 'trim_scale(v.good)::text'),
            new Field('gyv', 'trim_scale(v.gyv)::text'),
            new Field('gyvPct', 'trim_scale(v.gyv_pct)::text'),
            new Field('gyvStatus', 'v.gyv_status', Field::ENUM, filterable: true, options: self::STATUSES),
            new Field('gyvBreach', 'v.gyv_breach', Field::BOOLEAN),
            new Field('expectedGood', 'trim_scale(v.e)::text'),
            new Field('pvs', 'trim_scale(v.pvs)::text'),
            new Field('pvsPct', 'trim_scale(v.pvs_pct)::text'),
            new Field('pvsStatus', 'v.pvs_status'),
            new Field('consumedKg', 'trim_scale(round(v.ckg, 3))::text'),
            new Field('umvKg', 'trim_scale(round(v.umv, 3))::text'),
            new Field('umvPct', 'trim_scale(v.umv_pct)::text'),
            new Field('umvStatus', 'v.umv_status', Field::ENUM, filterable: true, options: self::STATUSES),
            new Field('umvBreach', 'v.umv_breach', Field::BOOLEAN),
            new Field('umvFloorKg', "trim_scale((v.inputs->>'umvFloorKg')::numeric)::text"),
            // aliases away from the result's own columns (it has one named e)
            new Field('missing', "(select string_agg(distinct mi.reason, '; ') from jsonb_each(v.missing) mk cross join jsonb_array_elements_text(mk.value) as mi(reason))"),
            new Field('notFinalBecause', "(select string_agg(nf.reason, '; ') from jsonb_array_elements_text(v.inputs->'notFinalBecause') as nf(reason))"),
            // the case this version opened, else the work order's breach case still open (a recalculation reuses it)
            new Field('caseCode', "coalesce(c.case_no, (select oc.case_no from recon_cases oc where oc.tenant_id = v.tenant_id and oc.work_order_id = v.work_order_id
                                     and oc.case_type = 'VARIANCE_BREACH' and oc.status <> 'CLOSED' order by oc.created_at desc limit 1))"),
            new Field('calculatedByName', 'uc.display_name'),
            new Field('calculatedAt', 'v.created_at', Field::INSTANT, sortable: true),
            new Field('version', 'v.version', Field::INTEGER),
        ];
    }

    public function title(): string
    {
        return 'Work order reconciliation';
    }

    /** D-092: every column of the list, with the screen's headings. */
    public function exportColumns(): array
    {
        return [
            new ExportColumn('Work order', 'workOrderCode'),
            new ExportColumn('Part', 'itemCode'),
            new ExportColumn('Version', 'versionNo', ExportColumn::DECIMAL),
            new ExportColumn('Theoretical (T)', 'theoreticalQty', ExportColumn::DECIMAL),
            new ExportColumn('Reported pieces', 'accountedQty', ExportColumn::DECIMAL),
            new ExportColumn('GYV pcs', 'gyv', ExportColumn::DECIMAL),
            new ExportColumn('GYV %', 'gyvPct', ExportColumn::DECIMAL),
            new ExportColumn('GYV status', 'gyvStatus'),
            new ExportColumn('PvS pcs', 'pvs', ExportColumn::DECIMAL),
            new ExportColumn('UMV kg', 'umvKg', ExportColumn::DECIMAL),
            new ExportColumn('UMV %', 'umvPct', ExportColumn::DECIMAL),
            new ExportColumn('UMV status', 'umvStatus'),
            new ExportColumn('Case', 'caseCode'),
            new ExportColumn('Not final because', 'notFinalBecause'),
            new ExportColumn('Not calculable because', 'missing'),
        ];
    }

    public function defaultSort(): array
    {
        return [['calculatedAt', true]];
    }
}
