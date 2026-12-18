<?php

declare(strict_types=1);

namespace App\Modules\Planning\Routing;

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use stdClass;

/**
 * Two parts one operation makes together (D-132, D-164): the paired primary routing of the **main** item (`item_id`), whose
 * work order also makes `paired_item_id`, the same quantity of each, in whole cycles of `pairs_per_sheet` pieces per side
 * (a sheet, or a coil stroke). Only the main item has the routing and BOM, so planning of either side makes a work order
 * of the main item.
 */
final class PairedOutputs
{
    /**
     * SQL lateral `pv` (paired_item_id, pairs_per_sheet): what work order `w` makes besides its own item. A released order by
     * its snapshot; one still Draft by the plan it came from, else by the paired routing in force. Binds the day twice.
     */
    public const string OF_WORK_ORDER = "left join lateral (select rv.paired_item_id, rv.pairs_per_sheet from routing_versions rv where rv.id = coalesce(w.routing_version_id,
              (select mo.paired_routing_version_id from mrp_orders mo where mo.id = w.mrp_order_id),
              (select v2.id from routings r2 join routing_versions v2 on v2.routing_id = r2.id
                where r2.plant_id = w.plant_id and r2.item_id = w.item_id and r2.routing_kind = 'PRIMARY' and r2.status = 'ACTIVE'
                  and v2.paired_item_id is not null and v2.status in ('APPROVED', 'SUPERSEDED')
                  and v2.effective_from <= ?::date and (v2.effective_to is null or v2.effective_to >= ?::date)
                order by v2.effective_from desc limit 1))) pv on true";

    /**
     * SQL condition: work order `w` may run from material of $customer itself, who then owns what it makes (D-135, D-141).
     * Otherwise a paired work order makes company stock, and what $customer does not need of either part serves everyone: the
     * two parts may be sold to different customers (D-164 R-6).
     */
    public static function ownMaterial(string $customer): string
    {
        return "exists (select 1 from bom_versions obv join bom_lines obl on obl.tenant_id = obv.tenant_id and obl.bom_version_id = obv.id
                  where obv.tenant_id = w.tenant_id and obv.item_id = w.item_id and obv.status in ('APPROVED', 'SUPERSEDED') and (w.bom_version_id is null or obv.id = w.bom_version_id)
                    and (exists (select 1 from lots olt where olt.tenant_id = w.tenant_id and olt.owner_customer_id = {$customer} and olt.item_id = obl.component_item_id)
                      or exists (select 1 from supplier_inbound_lines oil where oil.tenant_id = w.tenant_id and oil.owner_customer_id = {$customer}
                                    and oil.item_id = obl.component_item_id and oil.cancelled_at is null)))";
    }

    /**
     * The pairs of the plant in force on some day from $from to $to, under both item ids, each with its `versions` in that
     * time (id, pairs_per_sheet, effective_from, effective_to), oldest first. $items: only pairs with one of these items.
     *
     * @param  ?list<string>  $items
     * @return array<string, stdClass>
     */
    public static function between(EoraPostgresConnection $db, string $plant, string $from, string $to, ?array $items = null): array
    {
        $only = $items === null ? null : '{'.implode(',', $items).'}';
        $pairs = [];
        foreach ($db->select(
            "select v.id, r.item_id, v.paired_item_id, v.pairs_per_sheet, v.effective_from::text as effective_from, v.effective_to::text as effective_to,
                    i.code as item_code, i.name as item_name, p.code as paired_item_code, p.name as paired_item_name
               from routings r join routing_versions v on v.routing_id = r.id join items i on i.id = r.item_id join items p on p.id = v.paired_item_id
              where r.plant_id = ? and r.routing_kind = 'PRIMARY' and r.status = 'ACTIVE'
                and v.status in ('APPROVED', 'SUPERSEDED') and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date)
                and (?::uuid[] is null or r.item_id = any(?::uuid[]) or v.paired_item_id = any(?::uuid[]))
              order by v.effective_from",
            [$plant, $to, $from, $only, $only, $only],
        ) as $v) {
            $pair = $pairs[$v->item_id] ?? $pairs[$v->paired_item_id] ?? null;
            if ($pair !== null && ($pair->item_id !== $v->item_id || $pair->paired_item_id !== $v->paired_item_id)) {
                throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Overlapping paired routings',
                    "{$v->item_code} and {$v->paired_item_code} are also paired another way between {$from} and {$to}. Each item must belong to only one output pair at a plant in this horizon.");
            }
            if ($pair === null) {
                $pair = $v;
                $pair->versions = [];
            }
            $pair->versions[] = (object) ['id' => (string) $v->id, 'pairs_per_sheet' => (string) $v->pairs_per_sheet,
                'effective_from' => (string) $v->effective_from, 'effective_to' => $v->effective_to === null ? null : (string) $v->effective_to];
            $pairs[$v->item_id] = $pairs[$v->paired_item_id] = $pair;
        }

        return $pairs;
    }

    /** The pair's routing version (id, pairs_per_sheet) in force on $day; null when the parts are made apart that day. */
    public static function versionOn(stdClass $pair, string $day): ?stdClass
    {
        foreach (array_reverse($pair->versions) as $version) {
            if ($version->effective_from <= $day && ($version->effective_to === null || $version->effective_to >= $day)) {
                return $version;
            }
        }

        return null;
    }

    /**
     * Whole cycles covering $qty pieces of one side.
     *
     * @param  numeric-string  $qty
     * @param  numeric-string  $perCycle
     * @return numeric-string
     */
    public static function roundUp(string $qty, string $perCycle): string
    {
        $cycles = bcdiv($qty, $perCycle, 0);
        if (bccomp(bcmul($cycles, $perCycle, 6), $qty, 6) < 0) {
            $cycles = bcadd($cycles, '1', 0);
        }

        return bcmul($cycles, $perCycle, 0);
    }
}
