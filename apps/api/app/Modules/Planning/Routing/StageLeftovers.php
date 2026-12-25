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
     * Every leftover of a plant, and the parts (work order's item) with an open work order whose planned leftovers are no
     * longer there: used by somebody else, adjusted or never put back.
     *
     * @return array{array<string, numeric-string>, list<string>}
     */
    public static function all(EoraPostgresConnection $db, string $plant): array
    {
        return self::balance($db, $plant, array_values(array_map(static fn (stdClass $r): string => (string) $r->id, $db->select('select stage_item_id as id from item_stages'))), false);
    }

    /**
     * @param  list<string>  $items
     * @return array{array<string, numeric-string>, list<string>}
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
        // what released work orders still take of them: their customer's own first, then the company's
        foreach ($db->select(
            'select n.item_id, w.item_id as part, '.CtSql::WO_CUSTOMER." as customer, trim_scale(n.required_qty - least(greatest(g.net, 0), n.required_qty))::text as qty
               from work_order_needs n join work_orders w on w.id = n.work_order_id
               cross join lateral (select coalesce(sum(m.qty_signed), 0) as net from inventory_movements m join locations l on l.id = m.location_id and l.location_type = 'MAT_AT_PROD'
                                    where m.wo_id = n.work_order_id and m.item_id = n.item_id and m.movement_code in ('ISSUE_TO_PROD', 'RETURN_FROM_PROD')) g
              where n.leftover and w.plant_id = ? and w.status in ('RELEASED', 'IN_PROGRESS', 'ON_HOLD') and n.item_id = any (?::uuid[]) order by w.due_date, w.id",
            [$plant, $in],
        ) as $r) {
            $open = MpsItemInput::num($r->qty);
            foreach (array_filter([$r->customer, MaterialCapacity::COMPANY]) as $owner) {
                $there = $left["{$owner}|{$r->item_id}"] ?? '0';
                $take = bccomp($there, $open, 6) < 0 ? $there : $open;
                $left["{$owner}|{$r->item_id}"] = bcsub($there, $take, 6);
                $open = bcsub($open, $take, 6);
            }
            if (bccomp($open, '0', 6) > 0) {
                $missing[(string) $r->part] = true;
            }
        }

        return [array_filter($left, static fn (string $q): bool => bccomp($q, '0', 6) > 0), array_keys($missing)];
    }

    /**
     * Whose leftovers a work order may use: its customer's own, then the company's where company material may serve that
     * customer for everything the part is made of (D-141 D-3) — a blank is the material it was made from.
     *
     * @param  list<array{lines: list<array{item: string, ...}>, ...}>  $stages
     * @param  array{supplied: array<string,array<string,true>>, topUp: array<string,bool>}  $rules  MaterialCapacity::ownerRules
     * @return list<string>
     */
    public static function owners(?string $customer, array $stages, array $rules): array
    {
        if ($customer === null) {
            return [MaterialCapacity::COMPANY];
        }
        foreach ($rules['topUp'][$customer] ?? false ? [] : $stages as $stage) {
            foreach ($stage['lines'] as $line) {
                if (isset($rules['supplied'][$customer][$line['item']])) {
                    return [$customer];
                }
            }
        }

        return [$customer, MaterialCapacity::COMPANY];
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
