<?php

declare(strict_types=1);

namespace App\Modules\Planning\ControlTower;

use App\Modules\Core\Queries\PartIdentity;
use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;
use stdClass;

/**
 * `inventory.part_stock` — Part Stock (D-171, doc 57 §3): one row per plant and finished part, from raw material to FG. Every
 * quantity is read from the ledger at request time; nothing is stored. An inactive part shows while it has stock; a part with
 * a routing shows only at the plants that make it, have it or owe it.
 *
 * Raw material is what the BOM in force uses: free to issue in the RM warehouse, and what lies at production, company-owned or
 * owned by a customer of the part. It is a quantity only when the part has one raw material; the estimate in pieces is the
 * least any material allows, leaves out company material that may not serve the customer (D-141), and is null without a BOM or
 * a unit conversion. A material other parts use too (`materialShared`)
 * stands on the row of each of them, so the column is never summed.
 */
class PartStockQuery extends QueryDefinition
{
    public const array NUMBERS = ['rmQty', 'estimatedPcs', 'atProductionQty', 'semiFinishedQty', 'pendingQc', 'qcReleased', 'onHold', 'inRepair', 'fg', 'kanbanToday', 'deliveredToday', 'remainingToday', 'overdue'];

    public function resource(): string
    {
        return 'inventory.part_stock';
    }

    public function permission(): string
    {
        return 'inventory.stock.view';
    }

    public function from(): string
    {
        $mapped = 'customer_items oc where oc.item_id = i.id and '.PartIdentity::mapped('oc');
        // D-141 D-3: company material serves a customer that supplies the material itself only when it is marked so
        $companyServes = "(not exists (select 1 from {$mapped})
                           or exists (select 1 from customers sc
                                       where sc.id in (select oc.customer_id from {$mapped})
                                         and (sc.company_material_topup
                                              or not (exists (select 1 from lots sl where sl.owner_customer_id = sc.id and sl.item_id = x.material_id)
                                                      or exists (select 1 from supplier_inbound_lines si where si.owner_customer_id = sc.id and si.item_id = x.material_id and si.cancelled_at is null)))))";

        // whole pieces, in whole cycles of a pair; rounded first, so a converted 1/6 sheet gives 6 pieces and not 5
        $pieces = static fn (string $stock): string => "floor(round(floor(round(({$stock}) / x.per / x.cycle, 6)) * x.cycle, 6))";

        return "items i
                 join plants p on p.tenant_id = i.tenant_id and i.item_type = 'FINISHED'
                 join uoms u on u.id = i.base_uom_id
                 left join ".PartIdentity::makers()." mk on mk.plant_id = p.id and mk.item_id = i.id
                 cross join lateral (
                   select coalesce(sum(b.qty) filter (where b.stock_status = 'PENDING_QC'), 0) as pending_qc,
                          coalesce(sum(b.qty) filter (where b.stock_status = 'QC_RELEASED'), 0) as qc_released,
                          coalesce(sum(b.qty) filter (where b.stock_status in ('HOLD', 'BLOCKED')), 0) as on_hold,
                          coalesce(sum(b.qty) filter (where b.stock_status = 'REWORK'), 0) as in_repair,
                          coalesce(sum(b.qty) filter (where b.stock_status = 'UNRESTRICTED' and l.location_type in ('FG_WAREHOUSE', 'STAGING')), 0) as fg,
                          coalesce(sum(b.qty), 0) as total
                     from stock_balances b join locations l on l.id = b.location_id
                    where b.plant_id = p.id and b.item_id = i.id and b.qty > 0) st
                 cross join lateral (
                   select coalesce(sum(k.rack + k.line), 0) as qty,
                          coalesce(jsonb_agg(jsonb_build_object('step', k.step_key, 'rackQty', trim_scale(k.rack), 'lineQty', trim_scale(k.line)) order by k.step_key), '[]'::jsonb) as steps
                     from (select sg.step_key, coalesce(sum(b.qty) filter (where l.location_type = 'RM_WAREHOUSE'), 0) as rack,
                                  coalesce(sum(b.qty) filter (where l.location_type = 'MAT_AT_PROD'), 0) as line
                             from item_stages sg
                             join stock_balances b on b.item_id = sg.stage_item_id and b.plant_id = p.id and b.qty > 0 and b.stock_status = 'UNRESTRICTED'
                             join locations l on l.id = b.location_id and l.location_type in ('RM_WAREHOUSE', 'MAT_AT_PROD')
                            where sg.item_id = i.id group by sg.step_key) k) sf
                 join lateral (
                   select count(*) as n,
                          case when count(*) = 1 then min(mu.code) end as uom,
                          case when count(*) = 1 then sum(s.rm) end as rm,
                          case when count(*) = 1 then sum(s.at_production) end as at_production,
                          -- one run uses one owner's material (D-135): what the customers' own makes, plus what the company's makes
                          -- where it may serve for every material
                          case when count(*) > 0 and bool_and(x.per is not null)
                               then min({$pieces('s.own')}) + case when bool_and({$companyServes}) then min({$pieces('s.rm - s.own')}) else 0 end end as pcs,
                          coalesce(bool_or(x.shared), false) as shared
                     from ".PartIdentity::materials()." x
                     join items m on m.id = x.material_id
                     join uoms mu on mu.id = m.base_uom_id
                     cross join lateral (
                       select coalesce(sum(b.qty) filter (where l.location_type = 'RM_WAREHOUSE'), 0) as rm,
                              coalesce(sum(b.qty) filter (where l.location_type = 'RM_WAREHOUSE' and lt.owner_customer_id is not null), 0) as own,
                              coalesce(sum(b.qty) filter (where l.location_type = 'MAT_AT_PROD'), 0) as at_production
                         from stock_balances b join locations l on l.id = b.location_id
                         left join lots lt on lt.id = b.lot_id
                        where b.plant_id = p.id and b.item_id = x.material_id and b.qty > 0 and b.stock_status = 'UNRESTRICTED'
                          and l.location_type in ('RM_WAREHOUSE', 'MAT_AT_PROD')
                          and (lt.owner_customer_id is null or lt.owner_customer_id in (select oc.customer_id from {$mapped}))) s
                    where x.plant_id = p.id and x.item_id = i.id) mt on st.total > 0 or sf.qty > 0 or (i.status = 'ACTIVE' and (
                   mk.item_id is not null
                   or i.id <> all (array(select ma.item_id from ".PartIdentity::makers()." ma))
                   or exists (select 1 from sales_order_lines ol join delivery_schedule_lines s on s.so_line_id = ol.id
                               where ol.item_id = i.id and s.plant_id = p.id
                                 and (s.status in ('FIRM', 'PARTIALLY_FULFILLED') or (s.status = 'FULFILLED' and s.requirement_date = ".CtSql::TODAY.')))))';
    }

    public function idColumn(): string
    {
        return "md5(concat_ws('|', p.id, i.id))::uuid";
    }

    public function plantColumn(): string
    {
        return 'p.id';
    }

    public function companyColumn(): string
    {
        return 'p.company_id';
    }

    public function fields(): array
    {
        return [
            new Field('id', $this->idColumn(), Field::UUID, filterable: true),
            new Field('itemId', 'i.id', Field::UUID, filterable: true),
            new Field('plantId', 'p.id', Field::UUID, filterable: true),
            new Field('plantCode', 'p.code', sortable: true),
            new Field('code', 'i.code', sortable: true, search: 'contains'),
            new Field('name', 'i.name', sortable: true, search: 'contains'),
            ...PartIdentity::fields('i.id'),
            new Field('customerId', 'i.id', Field::UUID, filterable: true, listed: false,
                filterSql: 'i.id = any (array(select fc.item_id from customer_items fc where '.PartIdentity::mapped('fc').' and fc.customer_id {in}))'),
            new Field('uomCode', 'u.code'),
            new Field('materialCount', 'mt.n', Field::INTEGER),
            new Field('materialShared', 'mt.shared', Field::BOOLEAN),
            new Field('materialUom', 'mt.uom'),
            new Field('rmQty', 'trim_scale(mt.rm)'),
            new Field('estimatedPcs', 'mt.pcs', sortable: true),
            new Field('atProductionQty', 'trim_scale(mt.at_production)'),
            new Field('pendingQc', 'trim_scale(st.pending_qc)', sortable: true),
            new Field('qcReleased', 'trim_scale(st.qc_released)', sortable: true),
            new Field('onHold', 'trim_scale(st.on_hold)', sortable: true),
            new Field('inRepair', 'trim_scale(st.in_repair)', sortable: true),
            new Field('fg', 'trim_scale(st.fg)', sortable: true),
            // pieces of its processes (D-173, doc 58 P-12), in racks and at lines: never part of FG or of what the material makes
            new Field('semiFinishedQty', 'trim_scale(sf.qty)'),
            new Field('semiFinishedSteps', 'sf.steps::text'),
            new Field('hasSemiFinished', '(sf.qty > 0)', Field::BOOLEAN, filterable: true),
            new Field('version', 'i.version', Field::INTEGER),
        ];
    }

    public function row(stdClass $row): array
    {
        $r = CtSql::numbers((array) $row, self::NUMBERS);
        $r['semiFinishedSteps'] = json_decode((string) $r['semiFinishedSteps'], true, flags: JSON_THROW_ON_ERROR);

        return $r;
    }

    public function title(): string
    {
        return 'Part stock';
    }

    public function exportColumns(): array
    {
        return [
            new ExportColumn('Plant', 'plantCode'),
            new ExportColumn('Customer', 'customerCodes'),
            new ExportColumn('Part ID', 'code'),
            new ExportColumn('Part name', 'name'),
            new ExportColumn('Part no.', 'partNo'),
            new ExportColumn('Material spec', 'spec'),
            new ExportColumn('Raw material', 'rmQty', ExportColumn::DECIMAL),
            new ExportColumn('Material unit', 'materialUom'),
            new ExportColumn('Material used by other parts', 'materialShared', ExportColumn::BOOLEAN),
            new ExportColumn('Raw material, estimated pieces', 'estimatedPcs', ExportColumn::DECIMAL),
            new ExportColumn('At production', 'atProductionQty', ExportColumn::DECIMAL),
            new ExportColumn('Semi-finished', 'semiFinishedQty', ExportColumn::DECIMAL),
            new ExportColumn('Waiting for QC', 'pendingQc', ExportColumn::DECIMAL),
            new ExportColumn('QC released, not received', 'qcReleased', ExportColumn::DECIMAL),
            new ExportColumn('On hold', 'onHold', ExportColumn::DECIMAL),
            new ExportColumn('In repair', 'inRepair', ExportColumn::DECIMAL),
            new ExportColumn('FG', 'fg', ExportColumn::DECIMAL),
            new ExportColumn('Unit', 'uomCode'),
        ];
    }

    public function defaultSort(): array
    {
        return [['code', false], ['plantCode', false]];
    }
}
