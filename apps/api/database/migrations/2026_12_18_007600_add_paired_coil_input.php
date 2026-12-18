<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A16 PR-1 (doc 53, D-164): the paired output of D-132 beyond Plate Grip.
 *
 * - R-2: a paired routing may run from a **coil** — one raw material in its base unit KG, the BOM line holding the KG of
 *   one cycle (stroke). `routing_versions.pairs_per_sheet` keeps its name and now reads "pieces per side per cycle": a
 *   sheet for SHEET input, a stroke for KG input. A work order needs whole cycles (its quantity per side a multiple of it);
 *   its material is `qty ÷ pieces per side per cycle` sheets, or that many strokes × KG per stroke for a coil.
 * - R-3 (finished pairs) comes in A16 PR-2 with their MPS planning: MRP, Daily Recovery and output without a work order
 *   would otherwise plan or post one side only. Both outputs stay semi-finished here.
 * Plate Grip (sheet → two semi-finished blanks) works as before.
 */
return new class extends Migration
{
    /** [function, original text, replacement] patched in place (asserted exactly once), restored by down(). */
    private const array PATCHES = [
        ['eora_guard_work_order()',
            "WHERE l.bom_version_id = NEW.bom_version_id AND i.base_uom_id = u.id AND u.code = 'SHEET' AND i.item_type = 'RAW'))) THEN",
            "WHERE l.bom_version_id = NEW.bom_version_id AND i.base_uom_id = u.id AND u.code IN ('SHEET', 'KG') AND i.item_type = 'RAW'))) THEN", ],
        ['eora_guard_work_order()',
            "RAISE EXCEPTION 'paired blanking needs whole sheets, one operation and one SHEET BOM line'",
            "RAISE EXCEPTION 'a paired output needs whole cycles, one operation and one BOM line of a raw material in SHEET or KG (coil)'", ],
        ['eora_guard_work_order_material()',
            'ELSE w.qty / v.pairs_per_sheet END',
            "WHEN (SELECT u.code FROM public.uoms u WHERE u.tenant_id = l.tenant_id AND u.id = l.uom_id) = 'SHEET' THEN w.qty / v.pairs_per_sheet
                 ELSE pg_catalog.round(w.qty / v.pairs_per_sheet * l.gross_qty_per, 6) END", ],
    ];

    public function up(): void
    {
        $this->patch(false);
        DB::unprepared("COMMENT ON COLUMN routing_versions.pairs_per_sheet IS 'Paired output (D-132, D-164): whole pieces of each side per cycle — per sheet for SHEET input, per stroke for a KG coil'");
    }

    public function down(): void
    {
        // a coil or finished pair in use would no longer pass the old rules: keep the history readable, refuse new ones
        DB::unprepared('COMMENT ON COLUMN routing_versions.pairs_per_sheet IS NULL');
        $this->patch(true);
    }

    private function patch(bool $back): void
    {
        $definitions = [];
        $order = $back ? array_reverse(self::PATCHES) : self::PATCHES;
        foreach ($order as [$function, $from, $to]) {
            [$find, $replace] = $back ? [$to, $from] : [$from, $to];
            $definitions[$function] ??= (string) DB::selectOne('select pg_get_functiondef(?::regprocedure) as d', [$function])->d;
            if (substr_count($definitions[$function], $find) !== 1) {
                throw new RuntimeException("Cannot patch {$function}: the expected text is not there exactly once.");
            }
            $definitions[$function] = str_replace($find, $replace, $definitions[$function]);
        }
        foreach ($definitions as $definition) {
            // the definitions come from the database itself (pg_get_functiondef), changed only by the constant texts above
            DB::connection()->getPdo()->exec($definition);
        }
    }
};
