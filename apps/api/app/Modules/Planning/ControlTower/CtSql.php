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

    /** Good pieces posted for work order `w` (POSTED production postings; a reversed posting is no longer POSTED). */
    public const string GOOD = "coalesce((select sum(m.qty_signed) from inventory_movements m
                                  join inventory_documents d on d.tenant_id = m.tenant_id and d.id = m.document_id and d.doc_type = 'PRODUCTION_POSTING' and d.status = 'POSTED'
                                  join production_runs r on r.tenant_id = d.tenant_id and r.id = d.source_id
                                 where r.tenant_id = w.tenant_id and r.work_order_id = w.id and m.movement_code = 'OUTPUT_GOOD' and m.qty_signed > 0), 0)";

    /** Work orders whose remaining output is class B supply (D-146 D-3). */
    public const string SUPPLY_WO_STATUSES = "('RELEASED', 'IN_PROGRESS')";

    /**
     * Material shortage per released work order and component (D-146 D-4): still needed = required − net issued to the
     * WO (issues less returns at the work center); the plant's UNRESTRICTED stock of that material in RM warehouses is
     * given to work orders in due-date order, so two WOs never count the same coil. Material UOM only.
     * Columns: tenant_id, plant_id, wo_id, wo_no, due_date, component_item_id, still_needed, available, short_qty.
     */
    public const string SHORTAGE = "(select x.*, greatest(least(x.still_needed, x.cum_need - x.available), 0) as short_qty
       from (select w.tenant_id, w.plant_id, w.id as wo_id, w.wo_no, w.due_date, wm.component_item_id,
                    greatest(wm.required_qty - iss.net, 0) as still_needed, coalesce(av.qty, 0) as available,
                    sum(greatest(wm.required_qty - iss.net, 0)) over (partition by w.tenant_id, w.plant_id, wm.component_item_id
                                                                       order by w.due_date, w.wo_no, w.id, wm.line_no) as cum_need
               from work_orders w
               join work_order_materials wm on wm.tenant_id = w.tenant_id and wm.work_order_id = w.id
               cross join lateral (select coalesce(sum(m.qty_signed), 0) as net from inventory_movements m
                                     join locations l on l.tenant_id = m.tenant_id and l.id = m.location_id and l.location_type = 'MAT_AT_PROD'
                                    where m.tenant_id = w.tenant_id and m.wo_id = w.id and m.item_id = wm.component_item_id
                                      and m.movement_code in ('ISSUE_TO_PROD', 'RETURN_FROM_PROD')) iss
               cross join lateral (select sum(b.qty) as qty from stock_balances b
                                     join locations l on l.tenant_id = b.tenant_id and l.id = b.location_id and l.location_type = 'RM_WAREHOUSE'
                                    where b.tenant_id = w.tenant_id and b.plant_id = w.plant_id and b.item_id = wm.component_item_id
                                      and b.stock_status = 'UNRESTRICTED' and b.qty > 0) av
              where w.status in ".self::SUPPLY_WO_STATUSES.') x)';

    /**
     * Open schedule lines with their projection (doc 19 CT-8, D-043, D-146 D-3). Per line: outstanding = required −
     * delivered; earlier = outstanding of the same item's open lines due before it (plant, due date, id order);
     * fg = class A, qc = QC released, planned = remaining output of released WOs due on or before the line's due date,
     * projected = fg + qc + planned − earlier; Pending QC is shown, never projected.
     */
    public static function risk(): string
    {
        return '(select r.*, r.fg + r.qc + r.planned - r.earlier as projected,
                        greatest(r.outstanding - (r.fg + r.qc + r.planned - r.earlier), 0) as gap
                   from (select s.tenant_id, s.plant_id, s.id, s.schedule_no, s.revision, s.requirement_date, s.so_line_id, ol.customer_id, ol.item_id, h.so_no, ol.line_no as so_line_no,
                                s.required_qty - dl.qty as outstanding,
                                coalesce(sum(s.required_qty - dl.qty) over (partition by s.tenant_id, s.plant_id, ol.item_id order by s.requirement_date, s.id
                                                                              rows between unbounded preceding and 1 preceding), 0) as earlier,
                                coalesce(st.fg, 0) as fg, coalesce(st.qc, 0) as qc, coalesce(st.pending, 0) as pending,
                                coalesce(pl.qty, 0) as planned, pl.n as open_wos, ms.short as material_short
                           from delivery_schedule_lines s
                           join sales_order_lines ol on ol.tenant_id = s.tenant_id and ol.id = s.so_line_id
                           join sales_order_headers h on h.tenant_id = ol.tenant_id and h.id = ol.sales_order_id
                           cross join lateral (select '.self::DELIVERED.' as qty) dl
                           cross join lateral (select sum(b.qty) filter (where b.stock_status = \'UNRESTRICTED\' and l.location_type in (\'FG_WAREHOUSE\', \'STAGING\')) as fg,
                                                      sum(b.qty) filter (where b.stock_status = \'QC_RELEASED\') as qc,
                                                      sum(b.qty) filter (where b.stock_status = \'PENDING_QC\') as pending
                                                 from stock_balances b join locations l on l.tenant_id = b.tenant_id and l.id = b.location_id
                                                where b.tenant_id = s.tenant_id and b.plant_id = s.plant_id and b.item_id = ol.item_id and b.qty > 0) st
                           cross join lateral (select sum(greatest(w.qty - '.self::GOOD.', 0)) filter (where w.due_date <= s.requirement_date) as qty, count(*) as n
                                                 from work_orders w
                                                where w.tenant_id = s.tenant_id and w.plant_id = s.plant_id and w.item_id = ol.item_id
                                                  and w.status in '.self::SUPPLY_WO_STATUSES.') pl
                           cross join lateral (select exists (select 1 from '.self::SHORTAGE.' sh
                                                               join work_orders w on w.tenant_id = sh.tenant_id and w.id = sh.wo_id
                                                              where sh.tenant_id = s.tenant_id and sh.plant_id = s.plant_id and w.item_id = ol.item_id
                                                                and sh.due_date <= s.requirement_date and sh.short_qty > 0) as short) ms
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
