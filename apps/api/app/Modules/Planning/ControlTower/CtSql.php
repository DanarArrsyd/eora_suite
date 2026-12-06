<?php

declare(strict_types=1);

namespace App\Modules\Planning\ControlTower;

/**
 * Shared SQL of the live Control Tower lists (M5 step 10, D-146, doc 19). Every list reads the ledger tables at request
 * time (D-1: no projection tables in M5); the same fragments feed the lists and the overview, so a KPI is always the
 * count of the list it drills to.
 *
 * Supply classes (D-043, D-146 D-3): A = UNRESTRICTED stock in FG warehouse and staging locations; B = QC released
 * stock and the remaining output (qty − good posted) of RELEASED / IN_PROGRESS work orders on their due date;
 * C = Pending QC, shown on its own and never projected.
 */
final class CtSql
{
    /** The tenant's business date (tenant time zone, D-044). */
    public const string TODAY = '(select (now() at time zone t.timezone)::date from tenants t where t.id = (select c.tenant from ctx_api.context() c))';

    /** What left to the customer for schedule line `s` (shipments net of reversals, BR-DEM-10). */
    public const string DELIVERED = "coalesce((select sum(m.qty_signed) from inventory_movements m
                                       join locations ml on ml.tenant_id = m.tenant_id and ml.id = m.location_id and ml.location_type = 'V_CUSTOMER'
                                      where m.tenant_id = s.tenant_id and m.schedule_line_id = s.id), 0)";

    /**
     * Good pieces of the WO's own item posted for work order `w` (POSTED production postings; a reversed posting is no
     * longer POSTED). A paired-output WO also posts its paired item: that is not this item's progress (Codex on #111).
     */
    public const string GOOD = "coalesce((select sum(m.qty_signed) from inventory_movements m
                                  join inventory_documents d on d.tenant_id = m.tenant_id and d.id = m.document_id and d.doc_type = 'PRODUCTION_POSTING' and d.status = 'POSTED'
                                  join production_runs r on r.tenant_id = d.tenant_id and r.id = d.source_id
                                 where r.tenant_id = w.tenant_id and r.work_order_id = w.id and m.item_id = w.item_id
                                   and m.movement_code = 'OUTPUT_GOOD' and m.qty_signed > 0), 0)";

    /**
     * The customer a work order `w` produces for: the production customer, else the customer of the schedule line it was
     * opened for; null = company stock (the pool every customer of the part shares).
     */
    public const string WO_CUSTOMER = 'coalesce(w.production_customer_id, (select l3.customer_id from delivery_schedule_lines s3
                                         join sales_order_lines l3 on l3.tenant_id = s3.tenant_id and l3.id = s3.so_line_id
                                        where s3.tenant_id = w.tenant_id and s3.id = w.schedule_line_id))';

    /** Work orders whose remaining output is class B supply (D-146 D-3). */
    public const string SUPPLY_WO_STATUSES = "('RELEASED', 'IN_PROGRESS')";

    /**
     * Material shortage per released work order and component (D-146 D-4), owner-aware (Codex on #111): still needed =
     * required − net issued to the WO (issues less returns at the work center). RM warehouse UNRESTRICTED stock is held
     * in pools: company stock, shared by every work order, and each customer's own lots, serving only work orders made
     * for that customer (MaterialCapacity). Work orders draw in due-date order: their own customer's pool first, then the
     * company pool. Material UOM only.
     * Columns: tenant_id, plant_id, wo_id, wo_no, due_date, component_item_id, still_needed, short_qty.
     */
    public const string SHORTAGE = "(with x as (
         select w.tenant_id, w.plant_id, w.id as wo_id, w.wo_no, w.due_date, wm.component_item_id, wm.line_no, c.customer_id,
                greatest(wm.required_qty - iss.net, 0) as still_needed,
                coalesce(case when c.customer_id is null then 0 else (select sum(b.qty) from stock_balances b
                     join locations l on l.tenant_id = b.tenant_id and l.id = b.location_id and l.location_type = 'RM_WAREHOUSE'
                     join lots lt on lt.tenant_id = b.tenant_id and lt.id = b.lot_id and lt.owner_customer_id = c.customer_id
                    where b.tenant_id = w.tenant_id and b.plant_id = w.plant_id and b.item_id = wm.component_item_id
                      and b.stock_status = 'UNRESTRICTED' and b.qty > 0) end, 0) as own,
                coalesce((select sum(b.qty) from stock_balances b
                     join locations l on l.tenant_id = b.tenant_id and l.id = b.location_id and l.location_type = 'RM_WAREHOUSE'
                     left join lots lt on lt.tenant_id = b.tenant_id and lt.id = b.lot_id
                    where b.tenant_id = w.tenant_id and b.plant_id = w.plant_id and b.item_id = wm.component_item_id
                      and b.stock_status = 'UNRESTRICTED' and b.qty > 0 and lt.owner_customer_id is null), 0) as company
           from work_orders w
           join work_order_materials wm on wm.tenant_id = w.tenant_id and wm.work_order_id = w.id
           cross join lateral (select ".self::WO_CUSTOMER." as customer_id) c
           cross join lateral (select coalesce(sum(m.qty_signed), 0) as net from inventory_movements m
                                 join locations l on l.tenant_id = m.tenant_id and l.id = m.location_id and l.location_type = 'MAT_AT_PROD'
                                where m.tenant_id = w.tenant_id and m.wo_id = w.id and m.item_id = wm.component_item_id
                                  and m.movement_code in ('ISSUE_TO_PROD', 'RETURN_FROM_PROD')) iss
          where w.status in ".self::SUPPLY_WO_STATUSES.')
       select x.tenant_id, x.plant_id, x.wo_id, x.wo_no, x.due_date, x.component_item_id, x.still_needed,
              greatest(x.still_needed - greatest(x.own - same.need, 0) - greatest(x.company - used.qty, 0), 0) as short_qty
         from x
         -- earlier work orders of the same customer (or of stock) draw on this pool first
         cross join lateral (select coalesce(sum(e.still_needed), 0) as need from x e
                              where e.tenant_id = x.tenant_id and e.plant_id = x.plant_id and e.component_item_id = x.component_item_id
                                and e.customer_id is not distinct from x.customer_id
                                and (e.due_date, e.wo_no, e.wo_id, e.line_no) < (x.due_date, x.wo_no, x.wo_id, x.line_no)) same
         -- what earlier work orders took from the company pool: whatever their own pool did not cover
         cross join lateral (select coalesce(sum(greatest(g.need - g.own, 0)), 0) as qty
                               from (select e.customer_id, sum(e.still_needed) as need, max(e.own) as own from x e
                                      where e.tenant_id = x.tenant_id and e.plant_id = x.plant_id and e.component_item_id = x.component_item_id
                                        and (e.due_date, e.wo_no, e.wo_id, e.line_no) < (x.due_date, x.wo_no, x.wo_id, x.line_no)
                                      group by e.customer_id) g) used)';

    /**
     * What is held for schedule line `$line` (alias): its ACTIVE allocations plus what was picked to staging for it (a pick
     * consumes the allocation, so the two never overlap). Delivery serves the line from it only (Codex on #111).
     */
    public static function reserved(string $line): string
    {
        return "(coalesce((select sum(a.qty) from stock_allocations a where a.tenant_id = {$line}.tenant_id and a.demand_type = 'SCHEDULE_LINE'
                             and a.demand_id = {$line}.id and a.status = 'ACTIVE'), 0)
               + coalesce((select sum(m.qty_signed) from inventory_movements m
                             join locations ml on ml.tenant_id = m.tenant_id and ml.id = m.location_id and ml.location_type = 'STAGING'
                            where m.tenant_id = {$line}.tenant_id and m.schedule_line_id = {$line}.id), 0))";
    }

    /** Unheld FG of balance `b` at location `l`: staging holds picked goods only; a warehouse balance less its ACTIVE allocations. */
    public const string FREE = "case when l.location_type = 'STAGING' then 0
                                      else b.qty - coalesce((select sum(a.qty) from stock_allocations a
                                                              where a.tenant_id = b.tenant_id and a.balance_id = b.id and a.status = 'ACTIVE'), 0) end";

    /**
     * Stock of item `$item` in plant `$plant` for supply: unheld FG (class A, FREE), QC released, Pending QC,
     * limited by `$ownerPredicate` on `lt.owner_customer_id` — a lot owned by a customer serves only that customer (as
     * delivery allocates it).
     */
    private static function stock(string $plant, string $item, string $ownerPredicate): string
    {
        return '(select coalesce(sum('.self::FREE.") filter (where b.stock_status = 'UNRESTRICTED' and l.location_type in ('FG_WAREHOUSE', 'STAGING')), 0) as fg,
                        coalesce(sum(b.qty) filter (where b.stock_status = 'QC_RELEASED'), 0) as qc,
                        coalesce(sum(b.qty) filter (where b.stock_status = 'PENDING_QC'), 0) as pending
                   from stock_balances b join locations l on l.tenant_id = b.tenant_id and l.id = b.location_id
                   left join lots lt on lt.tenant_id = b.tenant_id and lt.id = b.lot_id
                  where b.tenant_id = s.tenant_id and b.plant_id = {$plant} and b.item_id = {$item} and b.qty > 0 and {$ownerPredicate})";
    }

    /**
     * Open schedule lines with their projection (doc 19 CT-8, D-043, D-146 D-3), owner-aware (Codex on #111): a line of
     * customer c sees what is held for it (allocated or staged) plus the unheld company stock and c's own unheld lots,
     * the remaining output of released WOs made for c or for stock, due by its date. Stock held for another line is
     * never this line's supply. Earlier demand (plant, due date, id order) is the unheld outstanding of c's own earlier
     * lines plus, of each other customer, what its own unheld stock and WOs do not cover. Per line (fg includes what is
     * held for it): projected = held + max(0, fg − held + qc + planned − earlier), gap = max(0, outstanding − projected);
     * Pending QC is shown, never projected.
     */
    public static function risk(): string
    {
        $eligible = static fn (string $col) => "({$col} is null or {$col} = ol.customer_id)";
        $woEligible = '('.self::WO_CUSTOMER.' is null or '.self::WO_CUSTOMER.' = ol.customer_id)';
        $remaining = 'greatest(w.qty - '.self::GOOD.', 0)';
        $delivered2 = str_replace(['s.tenant_id', 's.id'], ['s2.tenant_id', 's2.id'], self::DELIVERED);
        // what customer e.customer_id's own lots and WOs supply by this line's due date
        $own = "(select coalesce((select sum(case when b.stock_status = 'QC_RELEASED' then b.qty else ".self::FREE." end)
                                   from stock_balances b join locations l on l.tenant_id = b.tenant_id and l.id = b.location_id
                                   join lots lt on lt.tenant_id = b.tenant_id and lt.id = b.lot_id
                                  where b.tenant_id = s.tenant_id and b.plant_id = s.plant_id and b.item_id = ol.item_id and b.qty > 0
                                    and lt.owner_customer_id = e.customer_id
                                    and ((b.stock_status = 'UNRESTRICTED' and l.location_type in ('FG_WAREHOUSE', 'STAGING')) or b.stock_status = 'QC_RELEASED')), 0)
                      + coalesce((select sum({$remaining}) from work_orders w
                                  where w.tenant_id = s.tenant_id and w.plant_id = s.plant_id and w.item_id = ol.item_id and w.status in ".self::SUPPLY_WO_STATUSES.'
                                    and w.due_date <= s.requirement_date and '.self::WO_CUSTOMER.' = e.customer_id), 0))';

        // what is held for the line is its own; earlier demand draws only on the rest of the pools
        return '(select r.*, r.reserved + greatest(r.fg - r.reserved + r.qc + r.planned - r.earlier, 0) as projected,
                        greatest(r.outstanding - r.reserved - greatest(r.fg - r.reserved + r.qc + r.planned - r.earlier, 0), 0) as gap
                   from (select s.tenant_id, s.plant_id, s.id, s.schedule_no, s.revision, s.requirement_date, s.so_line_id, ol.customer_id, ol.item_id, h.so_no, ol.line_no as so_line_no,
                                s.required_qty - dl.qty as outstanding, ea.qty as earlier,
                                st.fg + least('.self::reserved('s').', s.required_qty - dl.qty) as fg, least('.self::reserved('s').', s.required_qty - dl.qty) as reserved,
                                st.qc, st.pending, coalesce(pl.qty, 0) as planned, pl.n as open_wos, ms.short as material_short
                           from delivery_schedule_lines s
                           join sales_order_lines ol on ol.tenant_id = s.tenant_id and ol.id = s.so_line_id
                           join sales_order_headers h on h.tenant_id = ol.tenant_id and h.id = ol.sales_order_id
                           cross join lateral (select '.self::DELIVERED.' as qty) dl
                           cross join lateral (select coalesce(sum(case when e.customer_id = ol.customer_id then e.qty else greatest(e.qty - '.$own.', 0) end), 0) as qty
                                                 from (select ol2.customer_id, sum(greatest(s2.required_qty - d2.qty - '.self::reserved('s2').', 0)) as qty from delivery_schedule_lines s2
                                                         join sales_order_lines ol2 on ol2.tenant_id = s2.tenant_id and ol2.id = s2.so_line_id
                                                         cross join lateral (select '.$delivered2.' as qty) d2
                                                        where s2.tenant_id = s.tenant_id and s2.plant_id = s.plant_id and ol2.item_id = ol.item_id
                                                          and s2.status in (\'FIRM\', \'PARTIALLY_FULFILLED\') and s2.required_qty > d2.qty
                                                          and (s2.requirement_date, s2.id) < (s.requirement_date, s.id)
                                                        group by ol2.customer_id) e) ea
                           cross join lateral '.self::stock('s.plant_id', 'ol.item_id', $eligible('lt.owner_customer_id')).' st
                           cross join lateral (select sum('.$remaining.') filter (where w.due_date <= s.requirement_date) as qty, count(*) as n
                                                 from work_orders w
                                                where w.tenant_id = s.tenant_id and w.plant_id = s.plant_id and w.item_id = ol.item_id
                                                  and w.status in '.self::SUPPLY_WO_STATUSES.' and '.$woEligible.') pl
                           cross join lateral (select exists (select 1 from '.self::SHORTAGE.' sh
                                                               join work_orders w on w.tenant_id = sh.tenant_id and w.id = sh.wo_id
                                                              where sh.tenant_id = s.tenant_id and sh.plant_id = s.plant_id and w.item_id = ol.item_id
                                                                and sh.due_date <= s.requirement_date and sh.short_qty > 0 and '.$woEligible.') as short) ms
                          where s.status in (\'FIRM\', \'PARTIALLY_FULFILLED\') and s.required_qty > dl.qty) r)';
    }

    /**
     * Number fields as JSON numbers (the Control Tower contracts carry numbers, the UI never parses decimals).
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function numbers(array $row, array $keys): array
    {
        foreach ($keys as $k) {
            if (isset($row[$k]) && is_string($row[$k])) {
                $row[$k] = (float) $row[$k];
            }
        }

        return $row;
    }
}
