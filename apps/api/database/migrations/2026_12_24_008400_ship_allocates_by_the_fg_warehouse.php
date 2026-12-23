<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A21 PR-4 (D-171, doc 57 R-9): delivery or the FG warehouse allocates, picks and ships in one act. Whoever may post a
 * shipment but not allocate (FGW) inserts an allocation only together with the pick that consumes it: one that is still
 * active when the database checks the transaction is refused, so reserving FG stays with delivery (D-115).
 */
return new class extends Migration
{
    private const array PATCHES = [
        ['eora_guard_allocation()',
            "IF NOT public.eora_actor_may('delivery.shipment.create', b.plant_id) THEN
        RAISE EXCEPTION 'FG is allocated by delivery of its plant'",
            "IF NOT public.eora_actor_may('delivery.shipment.create', b.plant_id) AND NOT public.eora_actor_may('delivery.shipment.post', b.plant_id) THEN
        RAISE EXCEPTION 'FG is allocated by delivery of its plant'", ],
        ['eora_check_allocation()',
            "  IF (SELECT coalesce(sum(x.qty), 0) FROM public.stock_allocations x WHERE x.tenant_id = NEW.tenant_id AND x.balance_id = NEW.balance_id AND x.status = 'ACTIVE')",
            "  IF TG_OP = 'INSERT' AND cur.status = 'ACTIVE'
     -- the rest of an allocation made by delivery stays; the rest of one made in this same transaction does not
     AND (WITH RECURSIVE up AS (SELECT NEW.split_from AS parent, NEW.created_at AS made
                                UNION ALL SELECT x.split_from, x.created_at FROM up JOIN public.stock_allocations x ON x.tenant_id = NEW.tenant_id AND x.id = up.parent)
          SELECT up.made FROM up WHERE up.parent IS NULL) = NEW.created_at
     AND NOT public.eora_actor_may('delivery.shipment.create', (SELECT sb.plant_id FROM public.stock_balances sb WHERE sb.tenant_id = NEW.tenant_id AND sb.id = NEW.balance_id)) THEN
    RAISE EXCEPTION 'the FG warehouse allocates only what it ships at once' USING ERRCODE = '42501';
  END IF;
  IF (SELECT coalesce(sum(x.qty), 0) FROM public.stock_allocations x WHERE x.tenant_id = NEW.tenant_id AND x.balance_id = NEW.balance_id AND x.status = 'ACTIVE')", ],
    ];

    public function up(): void
    {
        $this->patch(false);
    }

    public function down(): void
    {
        $this->patch(true);
    }

    private function patch(bool $back): void
    {
        foreach (self::PATCHES as [$function, $from, $to]) {
            [$find, $replace] = $back ? [$to, $from] : [$from, $to];
            $definition = (string) DB::selectOne('select pg_get_functiondef(?::regprocedure) as d', [$function])->d;
            if (substr_count($definition, $find) !== 1) {
                throw new RuntimeException("{$function}: the text to patch is not there exactly once.");
            }
            // the definition comes from the database itself, changed only by the constant texts above
            DB::connection()->getPdo()->exec(str_replace($find, $replace, $definition));
        }
    }
};
