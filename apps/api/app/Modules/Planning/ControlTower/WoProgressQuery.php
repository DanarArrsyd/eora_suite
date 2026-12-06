<?php

declare(strict_types=1);

namespace App\Modules\Planning\ControlTower;

use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;
use stdClass;

/**
 * `ct.wo_progress` — CT-10 Work Order Progress (doc 19 §8, D-146): one row per released, in-progress, on-hold or closed
 * work order. Good / NG rework / NG rejected pieces and weighed process scrap (kg) of its POSTED production postings;
 * consumed = the material of its first BOM line consumed by those postings, in that material's unit; measured = no
 * posting consumed by difference; material short = a released WO short of material (CtSql::SHORTAGE, D-4).
 * Good output is not FG. Read with `planning.control_tower.view`.
 */
final class WoProgressQuery extends QueryDefinition
{
    public const array STATUSES = ['RELEASED', 'IN_PROGRESS', 'ON_HOLD', 'CLOSED'];

    public const array NUMBERS = ['plannedQty', 'good', 'ngRework', 'ngRejected', 'scrapKg', 'consumed'];

    /**
     * A posted output quantity of work order `w` by movement code (the leg into stock). Pieces count the WO's own item
     * only (a paired-output WO also posts its paired item); scrap counts the movements kept in KG only, never other
     * units summed as kilograms (Codex on #111).
     */
    private static function output(string $code): string
    {
        $which = $code === 'OUTPUT_SCRAP'
            ? "exists (select 1 from uoms su where su.tenant_id = m.tenant_id and su.id = m.uom_id and su.code = 'KG')"
            : 'm.item_id = w.item_id';

        return "coalesce((select sum(m.qty_signed) from inventory_movements m
                            join inventory_documents d on d.tenant_id = m.tenant_id and d.id = m.document_id and d.doc_type = 'PRODUCTION_POSTING' and d.status = 'POSTED'
                            join production_runs r on r.tenant_id = d.tenant_id and r.id = d.source_id
                           where r.tenant_id = w.tenant_id and r.work_order_id = w.id and m.movement_code = '{$code}' and m.qty_signed > 0 and {$which}), 0)";
    }

    public function resource(): string
    {
        return 'ct.wo_progress';
    }

    public function permission(): string
    {
        return 'planning.control_tower.view';
    }

    /** The modules behind the columns (work orders, their postings, and the stock behind the material-short flag): a reader without one sees the overview card locked and this list refused (D-146 D-6). */
    public function alsoRequires(): array
    {
        return ['planning.wo.view', 'production.posting.view', 'inventory.stock.view'];
    }

    public function from(): string
    {
        return 'work_orders w
                 join plants p on p.tenant_id = w.tenant_id and p.id = w.plant_id and w.status in (\'RELEASED\', \'IN_PROGRESS\', \'ON_HOLD\', \'CLOSED\')
                 join items i on i.tenant_id = w.tenant_id and i.id = w.item_id
                 -- the unit consumption is posted in: the base unit of the component, whatever unit the BOM line uses (Codex on #111)
                 left join lateral (select wm.component_item_id, u.code as uom from work_order_materials wm
                                      join items ci on ci.tenant_id = wm.tenant_id and ci.id = wm.component_item_id
                                      join uoms u on u.tenant_id = ci.tenant_id and u.id = ci.base_uom_id
                                     where wm.tenant_id = w.tenant_id and wm.work_order_id = w.id order by wm.line_no limit 1) mat on true
                 cross join lateral (select coalesce(-sum(m.qty_signed) filter (where m.item_id = mat.component_item_id), 0) as consumed,
                                            bool_or(m.measurement_method = \'UNMEASURED_BY_DIFFERENCE\') as by_difference
                                       from inventory_movements m
                                       join inventory_documents d on d.tenant_id = m.tenant_id and d.id = m.document_id and d.doc_type = \'PRODUCTION_POSTING\' and d.status = \'POSTED\'
                                       join production_runs r on r.tenant_id = d.tenant_id and r.id = d.source_id
                                      where r.tenant_id = w.tenant_id and r.work_order_id = w.id and m.movement_code = \'CONSUME\' and m.qty_signed < 0) c
                 cross join lateral (select exists (select 1 from '.CtSql::SHORTAGE.' s1
                                                     where s1.tenant_id = w.tenant_id and s1.wo_id = w.id and s1.short_qty > 0) as short) sh';
    }

    public function filterFrom(): string
    {
        return "work_orders w join plants p on p.tenant_id = w.tenant_id and p.id = w.plant_id and w.status in ('RELEASED', 'IN_PROGRESS', 'ON_HOLD', 'CLOSED')";
    }

    public function idColumn(): string
    {
        return 'w.id';
    }

    public function plantColumn(): string
    {
        return 'w.plant_id';
    }

    public function companyColumn(): string
    {
        return 'p.company_id';
    }

    public function fields(): array
    {
        return [
            new Field('id', 'w.id', Field::UUID),
            new Field('wo', 'w.wo_no', sortable: true, search: 'prefix'),
            new Field('plantId', 'w.plant_id', Field::UUID, filterable: true),
            new Field('itemId', 'w.item_id', Field::UUID, filterable: true),
            new Field('part', 'i.code', search: 'prefix', searchSql: self::itemMatch('w.item_id', 'code')),
            new Field('partName', 'i.name'),
            new Field('status', 'w.status', Field::ENUM, sortable: true, filterable: true, options: self::STATUSES),
            new Field('dueDate', 'w.due_date::text', Field::DATE, sortable: true, filterable: true),
            new Field('plannedQty', 'trim_scale(w.qty)'),
            new Field('good', 'trim_scale('.self::output('OUTPUT_GOOD').')'),
            new Field('ngRework', 'trim_scale('.self::output('OUTPUT_NG_REWORK').')'),
            new Field('ngRejected', 'trim_scale('.self::output('OUTPUT_NG_REJECT').')'),
            new Field('scrapKg', 'trim_scale('.self::output('OUTPUT_SCRAP').')'),
            new Field('consumed', 'trim_scale(c.consumed)'),
            new Field('consumedUom', "lower(coalesce(mat.uom, ''))"),
            new Field('consumptionMeasured', '(not coalesce(c.by_difference, false))', Field::BOOLEAN),
            new Field('materialShort', 'sh.short', Field::BOOLEAN),
            // the "Short of material" view; the list predicate runs on filterFrom(), so it reads the shortage itself
            new Field('short', '(exists (select 1 from '.CtSql::SHORTAGE.' s2 where s2.tenant_id = w.tenant_id and s2.wo_id = w.id and s2.short_qty > 0))',
                Field::BOOLEAN, filterable: true),
            new Field('open', "(w.status <> 'CLOSED')", Field::BOOLEAN, filterable: true),
            // the "Consumption not measured" view: a POSTED posting of the WO consumed by difference
            new Field('unmeasured', "(exists (select 1 from inventory_movements m
                                        join inventory_documents d on d.tenant_id = m.tenant_id and d.id = m.document_id and d.doc_type = 'PRODUCTION_POSTING' and d.status = 'POSTED'
                                        join production_runs r on r.tenant_id = d.tenant_id and r.id = d.source_id
                                       where r.tenant_id = w.tenant_id and r.work_order_id = w.id and m.measurement_method = 'UNMEASURED_BY_DIFFERENCE'))",
                Field::BOOLEAN, filterable: true),
        ];
    }

    public function row(stdClass $row): array
    {
        $r = CtSql::numbers((array) $row, self::NUMBERS);
        unset($r['short'], $r['open'], $r['unmeasured']);

        return $r;
    }

    public function title(): string
    {
        return 'Work order progress';
    }

    public function exportColumns(): array
    {
        return [
            new ExportColumn('Work order', 'wo'),
            new ExportColumn('Part', 'part'),
            new ExportColumn('Status', 'status'),
            new ExportColumn('Due date', 'dueDate', ExportColumn::DATE),
            new ExportColumn('Planned', 'plannedQty', ExportColumn::DECIMAL),
            new ExportColumn('Good', 'good', ExportColumn::DECIMAL),
            new ExportColumn('NG rework', 'ngRework', ExportColumn::DECIMAL),
            new ExportColumn('NG rejected', 'ngRejected', ExportColumn::DECIMAL),
            new ExportColumn('Process scrap (kg)', 'scrapKg', ExportColumn::DECIMAL),
            new ExportColumn('Consumed', 'consumed', ExportColumn::DECIMAL),
            new ExportColumn('Consumed unit', 'consumedUom'),
            new ExportColumn('Consumption measured', 'consumptionMeasured', ExportColumn::BOOLEAN),
            new ExportColumn('Short of material', 'materialShort', ExportColumn::BOOLEAN),
        ];
    }

    public function defaultSort(): array
    {
        return [['dueDate', false], ['wo', false]];
    }
}
