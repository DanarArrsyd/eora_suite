<?php

declare(strict_types=1);

namespace App\Modules\Planning\Routing;

use App\Modules\Planning\Mps\MpsItemInput;
use App\Platform\Database\EoraPostgresConnection;
use stdClass;

/**
 * The counted processes of a part with the BOM lines each one uses, as `StagePlan` takes them (A22 PR-2, D-173, D-174). A
 * part with one process is one stage. A paired output (D-164) has no recipe: it is planned in whole cycles already.
 *
 * @phpstan-type RecipeLine array{line: string, per: numeric-string, sheet: bool, perSheet: ?numeric-string, item: string, itemType: string, uom: string, baseUom: string, decimals: int}
 * @phpstan-type RecipeStage array{output: ?string, lines: list<RecipeLine>, operation: ?string}
 */
final class StageRecipe
{
    /** Pieces × gross within this of one sheet is a whole number of pieces: 13 × 0.076923 (as `eora_material_need` checks it). */
    private const string TOLERANCE = '0.001';

    /**
     * @return list<RecipeStage> empty: a paired output, or a BOM without lines
     */
    public static function of(EoraPostgresConnection $db, string $bomVersion, string $routingVersion, string $date): array
    {
        $paired = $db->selectOne('select v.paired_item_id, r.item_id from routing_versions v join routings r on r.id = v.routing_id where v.id = ?', [$routingVersion]);
        if ($paired === null || $paired->paired_item_id !== null) {
            return [];
        }
        $lines = $db->select(
            "select l.id, l.component_item_id, i.item_type, l.uom_id, i.base_uom_id, bu.decimals, l.gross_qty_per::text as per, u.code = 'SHEET' as sheet, p.pieces::text as pieces,
                    coalesce((select o.op_seq from bom_routing_maps mp join bom_routing_map_lines ml on ml.map_id = mp.id join routing_operations o on o.id = ml.routing_operation_id
                       where mp.bom_version_id = l.bom_version_id and mp.routing_version_id = ? and mp.status = 'APPROVED' and ml.bom_line_id = l.id limit 1), 0) as op_seq
               from bom_lines l join bom_versions b on b.id = l.bom_version_id join items i on i.id = l.component_item_id join uoms u on u.id = l.uom_id join uoms bu on bu.id = i.base_uom_id
               -- the line's own conversion, else the one of this part from this material
               left join lateral (select (v.inputs -> 'blanks_per_sheet' ->> 'value')::numeric * (v.inputs -> 'parts_per_blank' ->> 'value')::numeric as pieces
                                    from conversion_profiles cp join conversion_profile_versions v on v.profile_id = cp.id
                                   where (cp.id = l.conversion_profile_id or (l.conversion_profile_id is null and cp.item_id = b.item_id and cp.input_item_id = l.component_item_id and cp.status = 'ACTIVE'))
                                     and v.formula_code = 'SHEET_V1' and v.status in ('VALIDATED', 'RETIRED')
                                     and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date)
                                   order by v.effective_from desc limit 1) p on true
              where l.bom_version_id = ? order by l.line_no",
            [$routingVersion, $date, $date, $bomVersion],
        );
        if ($lines === []) {
            return [];
        }
        $made = [];
        foreach ($db->select('select step_key, stage_item_id from item_stages where item_id = ?', [$paired->item_id]) as $s) {
            $made[(string) $s->step_key] = (string) $s->stage_item_id;
        }
        $ops = StageItems::counted($db, $routingVersion);
        // an operation that is not counted belongs to the next one that is
        $ends = array_map(static fn (stdClass $op): int => (int) $op->op_seq, $ops);
        /** @var array<int, list<RecipeLine>> $used */
        $used = [];
        foreach ($lines as $l) {
            $at = 0;
            while ($at < count($ends) - 1 && $ends[$at] < (int) $l->op_seq) {
                $at++;
            }
            $per = MpsItemInput::num($l->per);
            $used[$at][] = ['line' => (string) $l->id, 'per' => $per, 'sheet' => (bool) $l->sheet,
                'perSheet' => ! $l->sheet ? null : self::perSheet($per, $l->pieces === null ? null : MpsItemInput::num($l->pieces)),
                'item' => (string) $l->component_item_id, 'itemType' => (string) $l->item_type, 'uom' => (string) $l->uom_id, 'baseUom' => (string) $l->base_uom_id, 'decimals' => (int) $l->decimals];
        }
        if ($ops === []) {
            return [['output' => null, 'lines' => $used[0] ?? [], 'operation' => null]];
        }
        $stages = [];
        foreach ($ops as $i => $op) {
            // the item of a routing approved before items were made is known at its first release: it has no leftovers yet
            $stages[] = ['output' => $i === count($ops) - 1 ? null : ($made[$op->key] ?? "new:{$paired->item_id}:{$op->key}"), 'lines' => $used[$i] ?? [], 'operation' => (string) $op->id];
        }

        return $stages;
    }

    /**
     * The same for what a work order released on a day would take: the BOM and the primary routing in force then.
     *
     * @return list<RecipeStage> empty when one of the two is missing, too
     */
    public static function inForce(EoraPostgresConnection $db, string $plant, string $item, string $date): array
    {
        $v = $db->selectOne(
            "select (select b.id from bom_versions b where b.item_id = ? and b.status in ('APPROVED', 'SUPERSEDED') and b.effective_from <= ?::date
                        and (b.effective_to is null or b.effective_to >= ?::date) order by b.effective_from desc limit 1) as bom,
                    (select v.id from routings r join routing_versions v on v.routing_id = r.id where r.plant_id = ? and r.item_id = ? and r.routing_kind = 'PRIMARY' and r.status = 'ACTIVE'
                        and v.status in ('APPROVED', 'SUPERSEDED') and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date) order by v.effective_from desc limit 1) as routing",
            [$item, $date, $date, $plant, $item, $date, $date],
        );

        return $v?->bom === null || $v->routing === null ? [] : self::of($db, (string) $v->bom, (string) $v->routing, $date);
    }

    /**
     * Pieces of one sheet: the conversion's when it agrees with the BOM, else what the BOM quantity itself says. A BOM quantity
     * with an allowance, or of several blanks a piece, is no whole number of pieces: then the need is plan × gross, rounded up.
     *
     * @param  numeric-string  $gross  sheets for one piece
     * @param  ?numeric-string  $pieces  of the conversion
     * @return ?numeric-string
     */
    private static function perSheet(string $gross, ?string $pieces): ?string
    {
        if (bccomp($gross, '0', 6) <= 0) {
            return null;
        }
        $whole = bcadd($pieces ?? bcdiv('1', $gross, 9), $pieces === null ? '0.5' : '0', 0);
        $off = bcsub(bcmul($whole, $gross, 9), '1', 9);
        $off = bccomp($off, '0', 9) < 0 ? bcmul($off, '-1', 9) : $off;
        if (bccomp($whole, '1', 0) >= 0 && bccomp($off, self::TOLERANCE, 9) <= 0) {
            return $whole;
        }

        return $pieces === null ? null : self::perSheet($gross, null);
    }
}
