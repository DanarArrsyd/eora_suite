<?php

declare(strict_types=1);

namespace App\Modules\Production\Http;

use App\Modules\Core\Queries\PartIdentity;
use App\Modules\Inventory\Http\PostingRequests;
use App\Modules\Production\Application\SpkProgress;
use App\Modules\Production\Application\WorkOrderStages;
use App\Platform\Access\Authorizer;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;

/**
 * Production → Production (D-171, doc 57 §6): the work of a production day as the shop floor does it, one row per line of a
 * released SPK. Read only: material is taken, runs are started and results are posted through their own endpoints, so the
 * checks and the ledger are the same as on the older screens.
 */
final class ProductionFloorController
{
    use PostingRequests;

    public function __construct(
        // read by the shared request helpers
        protected readonly Authorizer $authorizer,
        private readonly BusinessCalendar $calendar,
    ) {}

    /**
     * The lines production works on at a plant on a day (default: the production day now): every line of the released SPKs of
     * that day, and earlier or closed lines that still have a run open. Drafts are the planner's and are not shown. Each line
     * comes with its progress and the material of its work order.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $db = $this->db();
        // the material warehouse and the operators work from the SPK without the permission for the planner's SPK pages
        $plant = $this->plant($db, $data['plantId'], 'production.run.view');
        $today = $this->calendar->resolve($db, $plant, new DateTimeImmutable)->productionDate;
        $date = $data['date'] ?? $today;
        $lines = $this->lines($db, $plant, $date);
        $progress = SpkProgress::of($db, SpkProgress::keys($lines));
        $materials = $this->materials($db, $plant, $lines);
        $owners = $this->owners($db, $lines);

        return response()->json(['data' => [
            'plantToday' => $today,
            'date' => $date,
            'lines' => array_map(static fn (stdClass $l): array => [
                'id' => (string) $l->id, 'spkCode' => (string) $l->spk_no, 'spkStatus' => (string) $l->spk_status, 'productionDate' => (string) $l->day,
                'workCenterId' => (string) $l->work_center_id, 'workCenterCode' => (string) $l->work_center_code, 'workCenterName' => (string) $l->work_center_name,
                'machineCode' => (string) $l->machine_code, 'machineName' => (string) $l->machine_name,
                'shiftCode' => $l->shift_code === null ? null : (string) $l->shift_code, 'processName' => (string) $l->process_name,
                'priority' => (int) $l->priority, 'note' => $l->note === null ? null : (string) $l->note,
                'workOrderId' => (string) $l->work_order_id, 'workOrderCode' => (string) $l->wo_no, 'workOrderStatus' => (string) $l->wo_status,
                'itemCode' => (string) $l->item_code, 'itemName' => (string) $l->item_name, 'partNo' => $l->part_no === null ? null : (string) $l->part_no,
                // made on the same strokes, as many as planned of each (D-164)
                'pairedItemCode' => $l->paired_code === null ? null : (string) $l->paired_code,
                'pairedItemName' => $l->paired_name === null ? null : (string) $l->paired_name,
                'uomCode' => (string) $l->uom, 'plannedQty' => (string) $l->planned_qty,
                // several processes (D-173): its materials are those of its own process, and what it works on comes from the one
                // before, already at the line; null on the first process and on work orders without processes
                'ownMaterials' => (bool) $l->staged,
                'before' => $l->before_id === null ? null : ['processName' => (string) $l->before_process, 'itemId' => (string) $l->before_id, 'itemCode' => (string) $l->before_code,
                    'itemName' => (string) $l->before_name, 'atLineQty' => (string) $l->before_qty],
                'progress' => $progress[(string) $l->line_key]->toArray((string) $l->planned_qty),
                // whose material may be proposed for it (D-135, D-141 D-3); NONE: nobody's, null leaves it open
                'materialOwner' => $owners["{$l->work_order_id}|{$l->work_center_id}"] ?? null,
                'materials' => array_map(static fn (stdClass $m): array => [
                    'itemId' => (string) $m->item_id, 'itemCode' => (string) $m->item_code, 'itemName' => (string) $m->item_name,
                    // needed by the whole work order (with several processes: by this one) in the BOM's unit; issued and at the line in the unit stock is kept in
                    'requiredQty' => (string) $m->required_qty, 'uomCode' => (string) $m->uom,
                    'issuedQty' => (string) $m->issued_qty, 'atLineQty' => (string) $m->at_line_qty, 'baseUomCode' => (string) $m->base_uom,
                    // pieces of the process before to fetch from a rack
                    'leftover' => (bool) $m->leftover,
                    // good pieces need it (D-175), unless only the company's could be used beside a customer's material at the line
                    'neededForResult' => (bool) $m->needed,
                ], $materials[(string) $l->id] ?? []),
            ], $lines),
        ]]);
    }

    /** @return array<stdClass> */
    private function lines(EoraPostgresConnection $db, string $plant, string $date): array
    {
        $partNo = PartIdentity::fields('w.item_id')[0]->sql;

        $before = 'select s.output_item_id as item_id, '.WorkOrderStages::NAME.' as process from work_order_stages s join routing_operations o on o.id = s.routing_operation_id
            join process_types t on t.id = o.process_type_id where s.work_order_id = st.work_order_id and s.stage_no = st.stage_no - 1';

        // a revision keeps the line key, so a run started from the superseded SPK is found from the one in force
        return $db->select(
            "select l.id, l.line_key, l.routing_operation_id, h.spk_no, h.status as spk_status, h.production_date::text as day, h.work_center_id, wc.code as work_center_code, wc.name as work_center_name,
                    m.code as machine_code, m.name as machine_name, s.code as shift_code, pt.name as process_name, l.priority, l.note,
                    l.work_order_id, w.wo_no, w.status as wo_status, i.code as item_code, i.name as item_name, {$partNo} as part_no,
                    pi.code as paired_code, pi.name as paired_name, u.code as uom, trim_scale(l.planned_qty)::text as planned_qty,
                    exists (select 1 from work_order_stages x where x.work_order_id = w.id) as staged, bf.item_id as before_id, bi.code as before_code, bi.name as before_name, bf.process as before_process,
                    trim_scale(coalesce((select sum(g.qty_signed) from inventory_movements g join locations gl on gl.id = g.location_id and gl.location_type = 'MAT_AT_PROD' and gl.work_center_id = h.work_center_id
                                          where g.wo_id = w.id and g.item_id = bf.item_id and g.stock_status = 'UNRESTRICTED'), 0))::text as before_qty
               from spk_lines l join spk_headers h on h.id = l.spk_id join work_centers wc on wc.id = h.work_center_id
               join work_orders w on w.id = l.work_order_id join items i on i.id = w.item_id join uoms u on u.id = w.uom_id
               left join routing_versions v on v.id = w.routing_version_id left join items pi on pi.id = v.paired_item_id
               join routing_operations o on o.id = l.routing_operation_id join process_types pt on pt.id = o.process_type_id
               join machines m on m.id = l.machine_id left join shifts s on s.id = l.shift_id
               left join work_order_stages st on st.work_order_id = w.id and st.routing_operation_id = l.routing_operation_id
               left join lateral ({$before}) bf on true left join items bi on bi.id = bf.item_id
              where h.plant_id = ? and h.production_date <= ?::date
                and ((h.status = 'RELEASED' and h.production_date = ?::date)
                  or (h.status in ('RELEASED', 'CLOSED') and exists (
                        select 1 from spk_lines x join production_runs r on r.spk_line_id = x.id where x.line_key = l.line_key and r.status = 'OPEN')))
              order by h.production_date, wc.code, l.priority, l.line_no",
            [$plant, $date, $date],
        );
    }

    /**
     * What each work order needs, what was issued to it, and what it has at the line, by SPK line. With several processes a
     * line lists what its own process uses: its material lines and the leftovers it takes from a rack (D-173). What the process
     * before puts at the line is not something to fetch; a process that is not counted has its material with the one that
     * reports it.
     *
     * @param  array<stdClass>  $lines
     * @return array<string, list<stdClass>>
     */
    private function materials(EoraPostgresConnection $db, string $plant, array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        $pairs = [];
        foreach ($lines as $l) {
            $pairs[(string) $l->id] = [(string) $l->work_order_id, (string) $l->work_center_id, (string) $l->routing_operation_id, (string) $l->id];
        }
        $has = WorkOrderStages::customerHas('n.item_id', 'o.owner_customer_id', 'k.plant', 'k.wo', 'k.wc');
        $out = [];
        foreach ($db->select(
            "select k.line, n.item_id, i.code as item_code, i.name as item_name, u.code as uom, bu.code as base_uom, trim_scale(case when n.open is null then n.required else coalesce(f.issued, 0) + n.open end)::text as required_qty,
                    trim_scale(coalesce(f.issued, 0))::text as issued_qty, trim_scale(coalesce(f.at_line, 0))::text as at_line_qty, n.open is not null as leftover,
                    not exists (select 1 from inventory_movements g join locations gl on gl.id = g.location_id and gl.location_type = 'MAT_AT_PROD' and gl.work_center_id = k.wc
                                  join lots o on o.id = g.lot_id and o.owner_customer_id is not null
                                 where g.wo_id = k.wo and g.stock_status = 'UNRESTRICTED' and not {$has}
                                 group by g.item_id, g.lot_id having sum(g.qty_signed) > 0) as needed
               from (select u.*, ?::uuid as plant from unnest(?::uuid[], ?::uuid[], ?::uuid[], ?::uuid[]) as u (wo, wc, op, line)) k
               left join work_order_stages st on st.work_order_id = k.wo and st.routing_operation_id = k.op
               join lateral (select m.item_id, m.uom_id, sum(m.required_qty) as required, sum(m.open_qty) as open, min(m.line_no) as line_no
                               from work_order_needs m where m.work_order_id = k.wo
                                and (m.stage_id = st.id or not exists (select 1 from work_order_stages x where x.work_order_id = k.wo)) group by 1, 2) n on true
               join items i on i.id = n.item_id join uoms u on u.id = n.uom_id join uoms bu on bu.id = i.base_uom_id
               left join lateral (select sum(g.qty_signed) filter (where g.movement_code = 'ISSUE_TO_PROD') as issued,
                                         sum(g.qty_signed) filter (where gl.work_center_id = k.wc and g.stock_status = 'UNRESTRICTED') as at_line
                                    from inventory_movements g join locations gl on gl.id = g.location_id and gl.location_type = 'MAT_AT_PROD'
                                   where g.wo_id = k.wo and g.item_id = n.item_id) f on true
              order by n.line_no",
            [$plant, ...array_map(static fn (int $i): string => '{'.implode(',', array_column($pairs, $i)).'}', [0, 1, 2, 3])],
        ) as $m) {
            $out[(string) $m->line][] = $m;
        }

        return $out;
    }

    /**
     * Whose material goes to each line, by work order and work center. One run uses one owner's material (D-135), so material
     * already at the line decides. With none there, a customer that supplies one of the materials itself and is not marked
     * *company may top up* must supply it (D-141 D-3, as MRP and Part Stock count it). Company material at the line of such a
     * customer leaves nothing to propose (D-172): company material may not top it up, its own may not join that run.
     *
     * @param  array<stdClass>  $lines
     * @return array<string, 'CUSTOMER'|'OWN'|'NONE'>
     */
    private function owners(EoraPostgresConnection $db, array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        $out = [];
        foreach ($db->select(
            "select k.wo, k.wc, there.customer as at_line, exists (
                      select 1 from work_order_materials m join customers c on c.id = pc.customer_id and not c.company_material_topup
                       where m.work_order_id = k.wo
                         and (exists (select 1 from lots l where l.owner_customer_id = c.id and l.item_id = m.component_item_id)
                           or exists (select 1 from supplier_inbound_lines s where s.owner_customer_id = c.id and s.item_id = m.component_item_id and s.cancelled_at is null))) as supplies
               from (select distinct * from unnest(?::uuid[], ?::uuid[]) as u (wo, wc)) k
               join work_orders w on w.id = k.wo
               left join delivery_schedule_lines ds on ds.id = w.schedule_line_id
               left join sales_order_lines sl on sl.id = ds.so_line_id left join sales_order_headers sh on sh.id = sl.sales_order_id
               cross join lateral (select coalesce(w.production_customer_id, sh.customer_id) as customer_id) pc
               left join lateral (select bool_or(q.customer) as customer from (
                          select lt.owner_customer_id is not null as customer
                            from inventory_movements g join locations gl on gl.id = g.location_id and gl.location_type = 'MAT_AT_PROD' and gl.work_center_id = k.wc
                            left join lots lt on lt.id = g.lot_id
                           where g.wo_id = k.wo and g.stock_status = 'UNRESTRICTED'
                           group by g.item_id, g.lot_id, lt.owner_customer_id having sum(g.qty_signed) > 0) q) there on true",
            ['{'.implode(',', array_map(static fn (stdClass $l): string => (string) $l->work_order_id, $lines)).'}',
                '{'.implode(',', array_map(static fn (stdClass $l): string => (string) $l->work_center_id, $lines)).'}'],
        ) as $r) {
            $owner = match ($r->at_line) {
                null => $r->supplies ? 'CUSTOMER' : null,
                true => 'CUSTOMER',
                default => $r->supplies ? 'NONE' : 'OWN',
            };
            if ($owner !== null) {
                $out["{$r->wo}|{$r->wc}"] = $owner;
            }
        }

        return $out;
    }
}
