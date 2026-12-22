<?php

declare(strict_types=1);

namespace App\Modules\Planning\ControlTower;

use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;
use stdClass;

/**
 * `ct.fg_availability` — CT-7 FG Available / Reserved (doc 19 §3, D-043, D-146): one row per part × FG warehouse or
 * staging location × lot. On hand = UNRESTRICTED (class A); allocated = active allocations to delivery lines on it, and all of a staging location (picked for a line);
 * available = on hand − allocated; blocked = HOLD / BLOCKED there. Incoming from QC = the part's QC released stock in the
 * plant (class B, not yet received, never available); in repair = its REWORK stock in the plant (doc 54 W-9, never
 * supply) — a part with only those has one row without a location; at-risk
 * demand = the part has CT-8 lines at risk.
 * Read with `planning.control_tower.view`.
 */
final class FgAvailabilityQuery extends QueryDefinition
{
    public const array NUMBERS = ['onHand', 'allocated', 'available', 'blocked', 'incomingFromQc', 'inRepair'];

    public function resource(): string
    {
        return 'ct.fg_availability';
    }

    public function permission(): string
    {
        return 'planning.control_tower.view';
    }

    /** The modules behind the columns (stock, and the demand and work-order supply behind the at-risk flag): a reader without one sees the overview card locked and this list refused (D-146 D-6). */
    public function alsoRequires(): array
    {
        return ['inventory.stock.view', 'demand.sales_order.view', 'planning.wo.view'];
    }

    public function from(): string
    {
        return "(select b.tenant_id, b.plant_id, b.item_id, b.location_id, b.lot_id,
                        coalesce(sum(b.qty) filter (where b.stock_status = 'UNRESTRICTED'), 0) as on_hand,
                        -- held: active allocations, and everything in staging (picked for a line, its allocation consumed; Codex on #111)
                        coalesce(sum(case when l.location_type = 'STAGING' then b.qty else al.qty end) filter (where b.stock_status = 'UNRESTRICTED'), 0) as allocated,
                        coalesce(sum(b.qty) filter (where b.stock_status in ('HOLD', 'BLOCKED')), 0) as blocked,
                        md5(concat_ws('|', b.plant_id, b.item_id, b.location_id, b.lot_id))::uuid as id
                   from stock_balances b
                   join locations l on l.tenant_id = b.tenant_id and l.id = b.location_id and l.location_type in ('FG_WAREHOUSE', 'STAGING')
                   cross join lateral (select coalesce(sum(a.qty), 0) as qty from stock_allocations a
                                        where a.tenant_id = b.tenant_id and a.balance_id = b.id and a.status = 'ACTIVE') al
                  where b.qty > 0
                  group by b.tenant_id, b.plant_id, b.item_id, b.location_id, b.lot_id
                 -- a part with QC released stock or finished goods in repair but nothing in FG yet: one row of its own, nothing available (Codex on #111)
                 union all
                 select q.tenant_id, q.plant_id, q.item_id, null, null, 0, 0, 0, md5(concat_ws('|', q.plant_id, q.item_id, 'incoming'))::uuid
                   from stock_balances q
                  where q.stock_status in ('QC_RELEASED', 'REWORK') and q.qty > 0
                    and (q.stock_status = 'QC_RELEASED' or exists (select 1 from items fi where fi.tenant_id = q.tenant_id and fi.id = q.item_id and fi.item_type = 'FINISHED'))
                    and not exists (select 1 from stock_balances b2 join locations l2 on l2.tenant_id = b2.tenant_id and l2.id = b2.location_id
                                     where b2.tenant_id = q.tenant_id and b2.plant_id = q.plant_id and b2.item_id = q.item_id and b2.qty > 0
                                       and l2.location_type in ('FG_WAREHOUSE', 'STAGING'))
                  group by q.tenant_id, q.plant_id, q.item_id) f
                 join plants p on p.tenant_id = f.tenant_id and p.id = f.plant_id
                 join items i on i.tenant_id = f.tenant_id and i.id = f.item_id
                 left join locations l on l.tenant_id = f.tenant_id and l.id = f.location_id
                 left join lots lt on lt.tenant_id = f.tenant_id and lt.id = f.lot_id
                 cross join lateral (select coalesce(sum(q.qty) filter (where q.stock_status = 'QC_RELEASED'), 0) as qty,
                                            coalesce(sum(q.qty) filter (where q.stock_status = 'REWORK'), 0) as repair from stock_balances q
                                      where q.tenant_id = f.tenant_id and q.plant_id = f.plant_id and q.item_id = f.item_id
                                        and q.stock_status in ('QC_RELEASED', 'REWORK') and q.qty > 0) qc";
    }

    public function idColumn(): string
    {
        return 'f.id';
    }

    public function plantColumn(): string
    {
        return 'f.plant_id';
    }

    public function companyColumn(): string
    {
        return 'p.company_id';
    }

    public function fields(): array
    {
        return [
            new Field('id', 'f.id', Field::UUID),
            new Field('plantId', 'f.plant_id', Field::UUID, filterable: true),
            new Field('plant', 'p.code'),
            new Field('itemId', 'f.item_id', Field::UUID, filterable: true),
            new Field('part', 'i.code', sortable: true, search: 'prefix', searchSql: self::itemMatch('f.item_id', 'code')),
            new Field('partName', 'i.name'),
            new Field('location', "coalesce(l.code, '')", sortable: true),
            new Field('lot', "coalesce(lt.lot_no, '')", sortable: true),
            new Field('onHand', 'trim_scale(f.on_hand)', sortable: true),
            new Field('allocated', 'trim_scale(f.allocated)'),
            new Field('available', 'trim_scale(f.on_hand - f.allocated)', sortable: true),
            new Field('blocked', 'trim_scale(f.blocked)'),
            new Field('incomingFromQc', 'trim_scale(qc.qty)'),
            new Field('inRepair', 'trim_scale(qc.repair)'),
            new Field('hasAvailable', '(f.on_hand - f.allocated > 0)', Field::BOOLEAN, filterable: true),
            new Field('hasAllocated', '(f.allocated > 0)', Field::BOOLEAN, filterable: true),
            new Field('hasBlocked', '(f.blocked > 0)', Field::BOOLEAN, filterable: true),
            new Field('hasIncoming', '(qc.qty > 0)', Field::BOOLEAN, filterable: true),
            new Field('atRiskDemand', '(exists (select 1 from '.CtSql::risk().' rk
                                              where rk.tenant_id = f.tenant_id and rk.plant_id = f.plant_id and rk.item_id = f.item_id and rk.gap > 0))', Field::BOOLEAN, filterable: true),
        ];
    }

    public function row(stdClass $row): array
    {
        return CtSql::numbers((array) $row, self::NUMBERS);
    }

    public function title(): string
    {
        return 'FG available and reserved';
    }

    public function exportColumns(): array
    {
        return [
            new ExportColumn('Part', 'part'),
            new ExportColumn('Location', 'location'),
            new ExportColumn('Lot', 'lot'),
            new ExportColumn('On hand', 'onHand', ExportColumn::DECIMAL),
            new ExportColumn('Allocated', 'allocated', ExportColumn::DECIMAL),
            new ExportColumn('Available', 'available', ExportColumn::DECIMAL),
            new ExportColumn('Blocked', 'blocked', ExportColumn::DECIMAL),
            new ExportColumn('Incoming from QC (part)', 'incomingFromQc', ExportColumn::DECIMAL),
            new ExportColumn('In repair (part)', 'inRepair', ExportColumn::DECIMAL),
            new ExportColumn('Demand at risk', 'atRiskDemand', ExportColumn::BOOLEAN),
        ];
    }

    public function defaultSort(): array
    {
        return [['part', false], ['location', false], ['lot', false]];
    }
}
