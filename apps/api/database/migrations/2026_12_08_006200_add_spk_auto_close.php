<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SPK per Line — automatic close (doc 38 S-6, D-138; owner 2026-12-07: "Sistem"). A released SPK the planner did not close
 * is closed by the system once its production day is over by 24 h (`eora:spk:auto-close`, hourly). The system actor
 * (TenantContext::SYSTEM_ACTOR, only ever set by the server's signed context) is recorded as the closer. The guard lets it
 * close only a RELEASED SPK whose production date is at least two days before the plant's local date, so it can never
 * close today's or yesterday's plan;
 * every other close still needs `production.spk.close` at the plant.
 *
 * The merged guard function is patched in place, its text asserted, and restored by down().
 */
return new class extends Migration
{
    /** [function, original text, replacement] patched in place. */
    private const array PATCHES = [
        ['eora_guard_spk_header()',
            "IF (NEW.status = 'CLOSED' AND NOT public.eora_actor_may('production.spk.close', NEW.plant_id))",
            "IF (NEW.status = 'CLOSED' AND NOT public.eora_actor_may('production.spk.close', NEW.plant_id)
                       -- S-6: the system closes a released SPK by itself once its day is over (doc 38)
                       AND NOT ((SELECT c.actor FROM ctx_api.context() c) = '00000000-0000-0000-0000-000000000000'::uuid
                                AND OLD.status = 'RELEASED'
                                AND NEW.production_date <= (pg_catalog.now() AT TIME ZONE (SELECT p.timezone FROM public.plants p WHERE p.tenant_id = NEW.tenant_id AND p.id = NEW.plant_id))::date - 2))", ],
    ];

    public function up(): void
    {
        $this->patch(false);
    }

    public function down(): void
    {
        $this->patch(true);
    }

    /** Replaces each original text in its function's definition (or back), asserting the text is there exactly once. */
    private function patch(bool $back): void
    {
        $definitions = [];
        foreach (self::PATCHES as [$function, $from, $to]) {
            [$find, $replace] = $back ? [$to, $from] : [$from, $to];
            $definitions[$function] ??= (string) DB::selectOne('select pg_get_functiondef(?::regprocedure) as d', [$function])->d;
            if (substr_count($definitions[$function], $find) !== 1) {
                throw new RuntimeException("{$function}: the text to patch is not there exactly once.");
            }
            $definitions[$function] = str_replace($find, $replace, $definitions[$function]);
        }
        foreach ($definitions as $definition) {
            // the definition comes from the database itself (pg_get_functiondef), changed only by the constant texts above
            DB::connection()->getPdo()->exec($definition);
        }
    }
};
