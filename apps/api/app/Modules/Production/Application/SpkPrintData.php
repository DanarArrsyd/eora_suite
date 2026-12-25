<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Platform\Database\EoraPostgresConnection;
use stdClass;

/**
 * What the printed SPK shows beyond the screen (doc 38 §16, the factory's SPK LINE form): per line the customer's part
 * number in force on the SPK's production date, the material the planned quantity needs at this operation, and the conversion (pieces per sheet or per
 * stroke). Read from the work order's own snapshot (work_order_materials), so the print matches what the WO issues.
 *
 * - Material per operation: the WO's BOM lines mapped to the operation by the BOM–routing map in force for its BOM and
 *   routing versions (the latest approved); a WO without such a map has all its material at its first operation.
 * - Leftovers of the process before that wait in a rack (D-173 (3)) stand beside it, by the key of the process:
 *   once per SPK, and only what the earlier SPKs of that process do not need them for.
 * - Quantity: planned × required ÷ WO quantity — the WO's own ratio, scrap allowance included.
 */
final class SpkPrintData
{
    /**
     * @param  list<array<string, mixed>>  $lines  SPK lines as SpkController::detail returns them
     * @return array<string, array{partNo: ?string, pairedPartNo: ?string, material: ?string, conv: ?string}> by SPK line id
     */
    public static function extras(EoraPostgresConnection $db, array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $out[(string) $l['id']] = ['partNo' => null, 'pairedPartNo' => null, 'material' => null, 'conv' => null];
        }
        if ($lines === []) {
            return $out;
        }
        $ids = array_keys($out);
        $in = implode(',', array_fill(0, count($ids), '?::uuid'));
        $rows = $db->select(
            "with l as (
               select sl.id as line_id, sl.planned_qty, sl.routing_operation_id, w.id as wo_id, w.qty as wo_qty, w.item_id,
                      w.production_customer_id, w.bom_version_id, w.routing_version_id, h.production_date, st.id as stage_id,
                      exists (select 1 from work_order_stages x where x.work_order_id = w.id) as staged
                 from spk_lines sl join spk_headers h on h.id = sl.spk_id join work_orders w on w.id = sl.work_order_id
                 left join work_order_stages st on st.work_order_id = w.id and st.routing_operation_id = sl.routing_operation_id
                where sl.id in ({$in})
             ), m as (
               select distinct on (l.wo_id) l.wo_id, mp.id as map_id
                 from l join bom_routing_maps mp on mp.bom_version_id = l.bom_version_id and mp.routing_version_id = l.routing_version_id
                where mp.status in ('APPROVED', 'SUPERSEDED') order by l.wo_id, mp.approved_at desc
             )
             select l.line_id,
                    (select ci.customer_part_no from customer_items ci where ci.item_id = l.item_id and ci.status = 'ACTIVE'
                        and ci.effective_from <= l.production_date and (ci.effective_to is null or ci.effective_to >= l.production_date)
                      order by (ci.customer_id = l.production_customer_id) desc nulls last, ci.effective_from desc, ci.customer_part_no
                      limit 1) as part_no,
                    (select ci.customer_part_no from routing_versions rv join customer_items ci on ci.item_id = rv.paired_item_id and ci.status = 'ACTIVE'
                      where rv.id = l.routing_version_id and ci.effective_from <= l.production_date and (ci.effective_to is null or ci.effective_to >= l.production_date)
                      order by (ci.customer_id = l.production_customer_id) desc nulls last, ci.effective_from desc, ci.customer_part_no
                      limit 1) as paired_part_no,
                    i.code as material_code, u.code as uom_code,
                    trim_scale(case when wom.pieces_per_sheet is not null then ceil(l.planned_qty / wom.pieces_per_sheet)
                                    -- more than its work order planned, when leftovers are gone: what the BOM says
                                    when l.staged then case when u.code = 'SHEET' then ceil(l.planned_qty * wom.gross_qty_per) else round(l.planned_qty * wom.gross_qty_per, 3) end
                                    else round(l.planned_qty * wom.required_qty / l.wo_qty, 3) end)::text as material_qty,
                    cpv.formula_code, cpv.inputs::text as inputs
               from l
               left join m on m.wo_id = l.wo_id
               left join work_order_materials wom on wom.work_order_id = l.wo_id and case when l.staged then wom.stage_id = l.stage_id else (
                      (m.map_id is not null and exists (select 1 from bom_routing_map_lines ml
                          where ml.map_id = m.map_id and ml.bom_line_id = wom.bom_line_id and ml.routing_operation_id = l.routing_operation_id))
                   or (m.map_id is null and l.routing_operation_id = (select o.id from routing_operations o
                          where o.routing_version_id = l.routing_version_id order by o.op_seq limit 1))) end
               left join items i on i.id = wom.component_item_id
               left join uoms u on u.id = wom.uom_id
               left join conversion_profile_versions cpv on cpv.id = wom.conversion_profile_version_id
              order by l.line_id, wom.line_no",
            $ids,
        );
        foreach ($rows as $r) {
            $id = (string) $r->line_id;
            $cur = $out[$id];
            $material = $cur['material'];
            if ($r->material_code !== null) {
                // more than one material at this operation: the first is shown, marked
                $material = $material === null ? $r->material_qty.' '.$r->uom_code : (str_ends_with($material, '…') ? $material : $material.' +…');
            }
            $out[$id] = [
                'partNo' => $cur['partNo'] ?? ($r->part_no === null ? null : (string) $r->part_no),
                'pairedPartNo' => $cur['pairedPartNo'] ?? ($r->paired_part_no === null ? null : (string) $r->paired_part_no),
                'material' => $material,
                'conv' => $cur['conv'] ?? self::conversion($r),
            ];
        }

        // the first line of the process fetches them: what its earlier SPKs do not already need them for, never more than it plans here
        foreach ($db->select(
            "select x.line_id, trim_scale(least(x.required_qty - x.earlier, x.here))::text as qty, x.uom, x.step_key from (
               select distinct on (n.id, l.spk_id) l.id as line_id, n.required_qty, u.code as uom, g.step_key, sum(l.planned_qty) over (partition by l.spk_id, n.id) as here,
                      (select coalesce(sum(e.planned_qty), 0) from spk_lines e join spk_headers eh on eh.id = e.spk_id
                        where e.work_order_id = l.work_order_id and e.routing_operation_id = l.routing_operation_id and eh.production_date < h.production_date
                          and eh.status in ('DRAFT', 'RELEASED', 'CLOSED') and not exists (select 1 from spk_headers r where r.previous_id = eh.id and r.status = 'DRAFT')) as earlier
                 from spk_lines l join spk_headers h on h.id = l.spk_id join work_order_stages s on s.work_order_id = l.work_order_id and s.routing_operation_id = l.routing_operation_id
                 join work_order_needs n on n.stage_id = s.id and n.leftover join item_stages g on g.stage_item_id = n.item_id join uoms u on u.id = n.uom_id
                where l.id in ({$in}) order by n.id, l.spk_id, l.priority, l.line_no) x
              where x.required_qty > x.earlier",
            $ids,
        ) as $n) {
            $id = (string) $n->line_id;
            if (isset($out[$id])) {
                $leftover = "{$n->qty} {$n->uom} {$n->step_key}";
                $out[$id]['material'] = $out[$id]['material'] === null ? $leftover : $out[$id]['material'].' + '.$leftover;
            }
        }

        return $out;
    }

    /** Pieces per sheet (blanks per sheet × parts per blank) or per stroke (coil), from the material's conversion. */
    private static function conversion(stdClass $r): ?string
    {
        if ($r->formula_code === null) {
            return null;
        }
        $inputs = json_decode((string) $r->inputs, true);
        $value = static fn (string $key): ?float => is_array($inputs) && isset($inputs[$key]['value']) && is_numeric($inputs[$key]['value']) ? (float) $inputs[$key]['value'] : null;

        return match ($r->formula_code) {
            'SHEET_V1' => ($b = $value('blanks_per_sheet')) !== null && ($p = $value('parts_per_blank')) !== null ? ((int) ($b * $p)).'/sht' : null,
            'COIL_V1' => ($s = $value('parts_per_stroke')) !== null ? ((int) $s).'/stk' : null,
            default => null,
        };
    }
}
