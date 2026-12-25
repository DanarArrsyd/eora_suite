<?php

declare(strict_types=1);

namespace App\Modules\Planning\Routing;

use App\Modules\Planning\ControlTower\CtSql;
use App\Modules\Planning\Mps\MpsItemInput;
use App\Modules\Planning\Recovery\MaterialCapacity;
use App\Platform\Database\EoraPostgresConnection;
use stdClass;

/**
 * Pieces of a process that lie in a materials rack and that no open work order counts on (A22 PR-2, D-173 (3)), by owner:
 * `"<owner>|<item>"`, owner `COMPANY` or a customer id, as `MaterialCapacity` keys its pool.
 *
 * @phpstan-type Missing array{workOrder: string, part: string, stage: string, qty: numeric-string}
 */
final class StageLeftovers
{
    /**
     * @param  list<string>  $items  semi-finished items of processes
     * @param  bool  $lock  a release: nobody else plans with these pieces until it commits
     * @return array<string, numeric-string>
     */
    public static function read(EoraPostgresConnection $db, string $plant, array $items, bool $lock = false): array
    {
        return self::balance($db, $plant, $items, $lock)[0];
    }

    /**
     * Every leftover of a plant, and the open work orders whose leftovers are no longer all there: used by somebody else or
     * adjusted.
     *
     * @return array{array<string, numeric-string>, list<Missing>}
     */
    public static function all(EoraPostgresConnection $db, string $plant): array
    {
        return self::balance($db, $plant, array_values(array_map(static fn (stdClass $r): string => (string) $r->id, $db->select('select stage_item_id as id from item_stages'))), false);
    }

    /**
     * @param  list<string>  $items
     * @return array{array<string, numeric-string>, list<Missing>}
     */
    private static function balance(EoraPostgresConnection $db, string $plant, array $items, bool $lock): array
    {
        $items = array_values(array_unique(array_filter($items, static fn (string $i): bool => ! str_starts_with($i, 'new:'))));
        sort($items);
        if ($items === []) {
            return [[], []];
        }
        foreach ($lock ? $items : [] as $item) {
            $db->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["stage-leftovers:{$plant}:{$item}"]);
        }
        $in = '{'.implode(',', $items).'}';
        $left = [];
        foreach ($db->select(
            "select b.item_id, lt.owner_customer_id as owner, trim_scale(sum(b.qty))::text as qty from stock_balances b
               join locations l on l.id = b.location_id and l.location_type = 'RM_WAREHOUSE' left join lots lt on lt.id = b.lot_id
              where b.plant_id = ? and b.item_id = any (?::uuid[]) and b.stock_status = 'UNRESTRICTED' and b.qty > 0 group by 1, 2 order by 1, 2",
            [$plant, $in],
        ) as $r) {
            $left[($r->owner ?? MaterialCapacity::COMPANY).'|'.$r->item_id] = MpsItemInput::num($r->qty);
        }
        $missing = [];
        // what open work orders still take of them: planned by their release, or put away by themselves for the next day
        $rules = MaterialCapacity::ownerRules($db);
        foreach ($db->select(
            'select n.item_id, n.work_order_id, n.stage_id, w.item_id as part, '.CtSql::WO_CUSTOMER." as customer, trim_scale(n.open_qty)::text as qty,
                    (select json_agg(distinct m.component_item_id) from work_order_materials m join items i on i.id = m.component_item_id and i.item_type <> 'SCRAP' where m.work_order_id = w.id)::text as materials
               from work_order_needs n join work_orders w on w.id = n.work_order_id
              where n.leftover and n.open_qty > 0 and w.plant_id = ? and w.status in ('RELEASED', 'IN_PROGRESS', 'ON_HOLD') and n.item_id = any (?::uuid[]) order by w.due_date, w.id",
            [$plant, $in],
        ) as $r) {
            $open = MpsItemInput::num($r->qty);
            foreach (self::allowed($r->customer === null ? null : (string) $r->customer, array_map(strval(...), (array) json_decode($r->materials ?? '[]', true, 4, JSON_THROW_ON_ERROR)), $rules) as $owner) {
                $there = $left["{$owner}|{$r->item_id}"] ?? '0';
                $take = bccomp($there, $open, 6) < 0 ? $there : $open;
                $left["{$owner}|{$r->item_id}"] = bcsub($there, $take, 6);
                $open = bcsub($open, $take, 6);
            }
            if (bccomp($open, '0', 6) > 0) {
                $missing[] = ['workOrder' => (string) $r->work_order_id, 'part' => (string) $r->part, 'stage' => (string) $r->stage_id, 'qty' => $open];
            }
        }

        return [array_filter($left, static fn (string $q): bool => bccomp($q, '0', 6) > 0), $missing];
    }

    /**
     * Whose leftovers a work order may use: its customer's own, then the company's where company material may serve that
     * customer for everything the part is made of (D-141 D-3) — a blank is the material it was made from.
     *
     * @param  list<array{lines: list<array{item: string, itemType: string, ...}>, ...}>  $stages
     * @param  array{supplied: array<string,array<string,true>>, topUp: array<string,bool>}  $rules  MaterialCapacity::ownerRules
     * @return list<string>
     */
    public static function owners(?string $customer, array $stages, array $rules): array
    {
        $materials = [];
        foreach ($stages as $stage) {
            foreach ($stage['lines'] as $line) {
                if ($line['itemType'] !== 'SCRAP') { // made, never supplied
                    $materials[] = $line['item'];
                }
            }
        }

        return self::allowed($customer, $materials, $rules);
    }

    /**
     * @param  array<string>  $materials
     * @param  array{supplied: array<string,array<string,true>>, topUp: array<string,bool>}  $rules
     * @return list<string>
     */
    private static function allowed(?string $customer, array $materials, array $rules): array
    {
        if ($customer === null) {
            return [MaterialCapacity::COMPANY];
        }
        $own = ! ($rules['topUp'][$customer] ?? false) && array_filter($materials, static fn (string $m): bool => isset($rules['supplied'][$customer][$m])) !== [];

        return $own ? [$customer] : [$customer, MaterialCapacity::COMPANY];
    }

    /**
     * @param  list<array{output: ?string, ...}>  $stages
     * @return list<string> the items its processes hand on
     */
    public static function items(array $stages): array
    {
        return array_values(array_filter(array_column($stages, 'output'), is_string(...)));
    }
}
