<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Modules\Planning\ControlTower\CtSql;
use App\Modules\Planning\Mps\MpsItemInput;
use App\Modules\Planning\Recovery\MaterialCapacity;
use App\Modules\Planning\Routing\StageItems;
use App\Modules\Planning\Routing\StageLeftovers;
use App\Modules\Planning\Routing\StagePlan;
use App\Modules\Planning\Routing\StageRecipe;
use App\Platform\Database\EoraPostgresConnection;
use stdClass;

/**
 * The counted processes of a work order (A22, D-173, doc 58 P-1): written once, by its release, from the routing it froze.
 * A work order without them — one process, a paired output, an unplanned one, or released before this — has no stock
 * between processes and works as it always did.
 */
final readonly class WorkOrderStages
{
    /** The process of a stage `s` (operation `o`, type `t`); with its step key when the work order has the same type twice. */
    public const string NAME = "case when exists (select 1 from work_order_stages x join routing_operations xo on xo.id = x.routing_operation_id
        where x.work_order_id = s.work_order_id and x.id <> s.id and xo.process_type_id = o.process_type_id) then t.name || ' (' || coalesce(o.step_key, 'OP' || o.op_seq) || ')' else t.name end";

    public function __construct(private StageItems $items) {}

    /**
     * Called by the release, before the material lines are written: they name the process that uses them, and are needed for
     * what that process makes. Leftovers in a rack are planned first (D-173 (3)); nobody else can plan with them meanwhile.
     *
     * @return array<string, array{required: numeric-string, perSheet: ?numeric-string}> by BOM line; empty: needed for the work order's quantity
     */
    public function snapshot(EoraPostgresConnection $db, string $workOrderId, string $date): array
    {
        if (! StageItems::enabled()) {
            return [];
        }
        $wo = $db->selectOne('select w.plant_id, w.routing_version_id, w.bom_version_id, w.reason_code, trim_scale(w.qty)::text as qty, '.CtSql::WO_CUSTOMER.' as customer from work_orders w where w.id = ?', [$workOrderId]);
        if ($wo->reason_code === 'UNPLANNED') {
            return [];
        }
        $version = (string) $wo->routing_version_id;
        // also for a routing approved before its items were made with the approval
        $items = $this->items->ensure($db, $version);
        $recipe = StageRecipe::of($db, (string) $wo->bom_version_id, $version, $date);
        if ($recipe === []) {
            return [];
        }
        $leftovers = StageLeftovers::read($db, (string) $wo->plant_id, StageLeftovers::items($recipe), true);
        $plan = StagePlan::of(MpsItemInput::num($wo->qty), $recipe, $leftovers, StageLeftovers::owners($wo->customer === null ? null : (string) $wo->customer, $recipe, MaterialCapacity::ownerRules($db)));
        foreach (StageItems::counted($db, $version) as $i => $op) {
            $db->insert(
                'insert into work_order_stages (tenant_id, plant_id, work_order_id, stage_no, routing_operation_id, op_seq, work_center_id, output_item_id, planned_qty, from_stock_qty)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$wo->plant_id, $workOrderId, $i + 1, $op->id, $op->op_seq, $op->work_center_id, $items[$op->id] ?? null, $plan[$i]['planned'],
                    array_reduce($plan[$i]['fromStock'], static fn (string $t, string $q): string => bcadd(MpsItemInput::num($t), $q, 6), '0')],
            );
        }
        $out = [];
        foreach ($recipe as $i => $stage) {
            foreach ($stage['lines'] as $n => $line) {
                $out[$line['line']] = ['required' => $plan[$i]['needs'][$n]['qty'], 'perSheet' => $line['perSheet']];
            }
        }

        return $out;
    }

    public static function ofRun(EoraPostgresConnection $db, string $runId): ?Stage
    {
        return self::where($db, 's.id = (select r.stage_id from production_runs r where r.id = ?)', [$runId])[0] ?? null;
    }

    /** @return list<Stage> the stages of a work order at one work center, in order */
    public static function at(EoraPostgresConnection $db, string $workOrderId, string $workCenterId): array
    {
        return self::where($db, 's.work_order_id = ? and s.work_center_id = ?', [$workOrderId, $workCenterId]);
    }

    /**
     * The lines where a work order's materials and pieces are used (doc 58 P-4): what is issued elsewhere no process there may
     * consume. Empty for a work order without processes, which takes its materials at any line of its routing.
     *
     * @return array<string, list<string>> work centers by item id
     */
    public static function linesByItem(EoraPostgresConnection $db, string $workOrderId): array
    {
        $lines = [];
        foreach (self::where($db, 's.work_order_id = ?', [$workOrderId]) as $stage) {
            foreach (array_keys(self::inputs($db, $stage)) as $item) {
                $lines[$item] = array_values(array_unique([...($lines[$item] ?? []), $stage->workCenterId]));
            }
        }

        return $lines;
    }

    /** The stage that works on the pieces of the one before it. */
    public static function using(EoraPostgresConnection $db, string $workOrderId, string $itemId): ?Stage
    {
        return self::where($db, 's.work_order_id = ? and p.output_item_id = ?', [$workOrderId, $itemId])[0] ?? null;
    }

    /** The stage that reports an operation: its own, or for one that is not counted the next counted one. */
    public static function reporting(EoraPostgresConnection $db, string $workOrderId, string $operationId): ?Stage
    {
        return self::where($db, 's.work_order_id = ? and s.op_seq >= (select o.op_seq from routing_operations o where o.id = ?)', [$workOrderId, $operationId])[0] ?? null;
    }

    /**
     * @param  literal-string  $where
     * @param  list<string>  $bindings
     * @return list<Stage>
     */
    private static function where(EoraPostgresConnection $db, string $where, array $bindings): array
    {
        return array_values(array_map(static fn (stdClass $s) => new Stage((string) $s->id, (int) $s->stage_no, (string) $s->process_name, (string) $s->routing_operation_id, (string) $s->work_center_id,
            $s->output_item_id === null ? null : (string) $s->output_item_id, $s->input_item_id === null ? null : (string) $s->input_item_id,
            $s->next_work_center_id === null ? null : (string) $s->next_work_center_id), $db->select(
                'select s.id, s.stage_no, '.self::NAME." as process_name, s.routing_operation_id, s.work_center_id, s.output_item_id, p.output_item_id as input_item_id, n.work_center_id as next_work_center_id
                   from work_order_stages s join routing_operations o on o.id = s.routing_operation_id join process_types t on t.id = o.process_type_id
                   left join work_order_stages p on p.work_order_id = s.work_order_id and p.stage_no = s.stage_no - 1
                   left join work_order_stages n on n.work_order_id = s.work_order_id and n.stage_no = s.stage_no + 1
                  where {$where} order by s.stage_no",
                $bindings,
            )));
    }

    /**
     * SQL: the customer has the material for a result now, usable in a rack of the plant or at the line for the work order. If
     * not, only the company's could be used, and that may not join the customer's material in one result (D-135, D-175).
     *
     * @param  literal-string  $item
     * @param  literal-string  $customer
     * @param  literal-string  $plant
     * @param  literal-string  $workOrder
     * @param  literal-string  $workCenter
     * @return literal-string
     */
    public static function customerHas(string $item, string $customer, string $plant, string $workOrder, string $workCenter): string
    {
        return "(exists (select 1 from stock_balances hb join locations hl on hl.id = hb.location_id and hl.location_type = 'RM_WAREHOUSE' join lots ho on ho.id = hb.lot_id
                          where hb.plant_id = {$plant} and hb.item_id = {$item} and hb.stock_status = 'UNRESTRICTED' and hb.qty > 0 and ho.owner_customer_id = {$customer})
              or exists (select 1 from inventory_movements hg join locations hw on hw.id = hg.location_id and hw.location_type = 'MAT_AT_PROD' and hw.work_center_id = {$workCenter}
                           join lots hm on hm.id = hg.lot_id
                          where hg.wo_id = {$workOrder} and hg.item_id = {$item} and hg.stock_status = 'UNRESTRICTED' and hm.owner_customer_id = {$customer}
                          group by hg.lot_id having sum(hg.qty_signed) > 0))";
    }

    /**
     * What a process may consume: its own material lines and what the process before it made.
     *
     * @return array<string, true> by item id
     */
    public static function inputs(EoraPostgresConnection $db, Stage $stage): array
    {
        $items = $stage->inputItemId === null ? [] : [$stage->inputItemId => true];
        foreach ($db->select('select distinct component_item_id from work_order_materials where stage_id = ?', [$stage->id]) as $m) {
            $items[(string) $m->component_item_id] = true;
        }

        return $items;
    }
}
