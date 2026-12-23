<?php

declare(strict_types=1);

namespace App\Modules\Core\Queries;

use App\Platform\Query\Field;

/**
 * How people name a part (D-171, doc 57 §3): the customer's part number and the material it is made of, beside its code and
 * name. The material is the name of the raw material item in the BOM in force today, followed down through Semi-Finished
 * Material. The same fragments feed every list, so a part is described and found alike everywhere.
 */
final class PartIdentity
{
    /** The tenant's business date (tenant time zone, D-044). */
    private const string TODAY = '(select (now() at time zone t.timezone)::date from tenants t where t.id = (select c.tenant from ctx_api.context() c))';

    /** Levels of Semi-Finished Material followed from a part to its raw material. */
    private const int DEPTH = 6;

    /** @return list<Field> `partNo`, `customerCodes` and `spec` of the item `$item` points to, found by `q` */
    public static function fields(string $item): array
    {
        return [
            new Field('partNo', self::customer($item, 'ci.customer_part_no'), search: 'contains',
                searchSql: "{$item} = any (array(select ci.item_id from customer_items ci where ".self::mapped('ci').' and ci.customer_part_no {match}))'),
            new Field('customerCodes', self::customer($item, 'cu.code')),
            // also typed without the spaces around `x`; a raw material is found by its own name the same way
            new Field('spec', "(select string_agg(distinct m.name, ' + ' order by m.name) from ".self::materials()." x join items m on m.id = x.material_id where x.item_id = {$item})",
                search: 'contains', searchSql: "{$item} = any (array(
                  with hit as (select m.id from items m where m.item_type = 'RAW' and concat_ws(' ', m.name, replace(m.name, ' x ', 'x')) {match})
                  select hit.id from hit union select x.item_id from ".self::materials().' x join hit on hit.id = x.material_id))'),
        ];
    }

    /**
     * Subquery of the raw materials of every made item per plant, read once for a whole list: `plant_id`, `item_id`,
     * `material_id`, `per` (base unit of the material for one piece; null without a unit conversion), `cycle` (pieces per side
     * of one paired cycle, else 1) and `shared` (another active finished part of the plant is made from the material too).
     *
     * Two parts made together (D-164) both take the BOM of the main part, at the plant whose paired routing is in force and at
     * whatever stage the pair is made; a cycle takes one sheet, or the KG of one coil stroke.
     */
    public static function materials(): string
    {
        $per = 'case when l.uom_id = c.base_uom_id then l.gross_qty_per
                     else (select case when cv.from_uom_id = l.uom_id then l.gross_qty_per * cv.factor else l.gross_qty_per / cv.factor end
                             from uom_conversions cv
                            where cv.item_id = c.id and '.self::inForce('cv').'
                              and ((cv.from_uom_id = l.uom_id and cv.to_uom_id = c.base_uom_id) or (cv.from_uom_id = c.base_uom_id and cv.to_uom_id = l.uom_id))
                            order by cv.effective_from desc limit 1) end';

        return "(with recursive line as materialized (
                   select bv.item_id, c.id as component_id, c.item_type, u.code as unit, {$per} as per
                     from bom_versions bv join bom_lines l on l.bom_version_id = bv.id join items c on c.id = l.component_item_id join uoms u on u.id = c.base_uom_id
                    where bv.status in ('APPROVED', 'SUPERSEDED') and ".self::inForce('bv')." and c.item_type in ('RAW', 'SEMI_FINISHED')),
                 pair as materialized (".self::pairs()."),
                 edge as materialized (
                   select p.id as plant_id, line.item_id, line.component_id, line.item_type, line.per, 1::numeric as cycle
                     from plants p cross join line
                    where not exists (select 1 from pair where pair.plant_id = p.id and pair.item_id = line.item_id)
                   union all
                   select pair.plant_id, pair.item_id, line.component_id, line.item_type, case when line.unit = 'SHEET' then 1 else line.per end / pair.pieces, pair.pieces
                     from pair join line on line.item_id = pair.main_id),
                 need (plant_id, item_id, component_id, item_type, per, cycle, depth) as (
                   select edge.plant_id, edge.item_id, edge.component_id, edge.item_type, edge.per, edge.cycle, 1 from edge
                   union all
                   select n.plant_id, n.item_id, e.component_id, e.item_type, n.per * e.per,
                          -- a cycle that makes 18 blanks makes 9 parts of 2 blanks
                          greatest(n.cycle, case when e.cycle > 1 then e.cycle / n.per end), n.depth + 1
                     from need n join edge e on e.plant_id = n.plant_id and e.item_id = n.component_id
                    where n.item_type = 'SEMI_FINISHED' and n.depth < ".self::DEPTH."),
                 used as materialized (
                   select n.plant_id, n.item_id, n.component_id as material_id, case when bool_and(n.per is not null) then sum(n.per) end as per, max(n.cycle) as cycle
                     from need n where n.item_type = 'RAW' group by 1, 2, 3),
                 parts as materialized (
                   select used.plant_id, used.material_id, count(*) as n from used join items f on f.id = used.item_id and f.item_type = 'FINISHED' and f.status = 'ACTIVE' group by 1, 2)
                 select used.*, coalesce(parts.n, 0) > case when self.item_type = 'FINISHED' and self.status = 'ACTIVE' then 1 else 0 end as shared
                   from used join items self on self.id = used.item_id left join parts on parts.plant_id = used.plant_id and parts.material_id = used.material_id)";
    }

    /**
     * Subquery of who makes what: `plant_id`, `item_id` of every active routing, and of the second part of a paired routing in
     * force.
     */
    public static function makers(): string
    {
        return "(select r.plant_id, r.item_id from routings r where r.status = 'ACTIVE' union select pr.plant_id, pr.item_id from (".self::pairs().') pr)';
    }

    /** Whether customer part mapping `$ci` counts today. */
    public static function mapped(string $ci): string
    {
        return "{$ci}.status = 'ACTIVE' and ".self::inForce($ci);
    }

    /** Both parts of every paired primary routing in force, each with the main part whose BOM they share. */
    private static function pairs(): string
    {
        return "select distinct on (r.plant_id, side.item_id) r.plant_id, side.item_id, r.item_id as main_id, rv.pairs_per_sheet::numeric as pieces
                  from routing_versions rv join routings r on r.id = rv.routing_id
                  cross join lateral (values (r.item_id), (rv.paired_item_id)) side (item_id)
                 where rv.paired_item_id is not null and rv.status in ('APPROVED', 'SUPERSEDED') and ".self::inForce('rv')."
                   and r.routing_kind = 'PRIMARY' and r.status = 'ACTIVE'
                 order by r.plant_id, side.item_id, rv.effective_from desc, rv.id desc";
    }

    private static function customer(string $item, string $column): string
    {
        return "(select string_agg(distinct {$column}, ', ' order by {$column}) from customer_items ci join customers cu on cu.id = ci.customer_id
                  where ci.item_id = {$item} and ".self::mapped('ci').')';
    }

    private static function inForce(string $alias): string
    {
        return "{$alias}.effective_from <= ".self::TODAY." and ({$alias}.effective_to is null or {$alias}.effective_to >= ".self::TODAY.')';
    }
}
