<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SPK per Line — automatic close (doc 38 S-6, D-138; owner 2026-12-07: "Sistem"). A released SPK the planner did not close
 * is closed by the system once its production day is over by 24 h (`eora:spk:auto-close`, hourly). The system actor
 * (TenantContext::SYSTEM_ACTOR, only ever set by the server's signed context) is recorded as the closer. The guard lets it
 * close only a RELEASED SPK whose production date is at least two days before the plant's current production date
 * (business calendar in force: time zone and production-day start), the same rule the job applies;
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
                       -- S-6: the system closes a released SPK by itself once its day is over (doc 38); fails closed when
                       -- the plant's production date is unknown (no business calendar)
                       AND NOT COALESCE((SELECT c.actor FROM ctx_api.context() c) = '00000000-0000-0000-0000-000000000000'::uuid
                                AND OLD.status = 'RELEASED'
                                AND NEW.production_date <= public.eora_plant_production_date(NEW.tenant_id, NEW.plant_id) - 2, false))", ],
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- the plant's current production date (BusinessCalendar::resolve without the shift rule): the business calendar in
            -- force (the plant's own version before the tenant's, latest first, chosen by the plant's local date), its time zone
            -- and the hour its production day starts; NULL when no calendar is configured (then nothing closes by itself)
            CREATE OR REPLACE FUNCTION eora_plant_production_date(t uuid, plant uuid) RETURNS date LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT CASE WHEN (pg_catalog.now() AT TIME ZONE b.timezone)::time >= b.production_day_starts_at
                          THEN (pg_catalog.now() AT TIME ZONE b.timezone)::date
                          ELSE (pg_catalog.now() AT TIME ZONE b.timezone)::date - 1 END
                FROM public.plants p
                JOIN LATERAL (SELECT c.timezone, c.production_day_starts_at FROM public.business_calendars c
                               WHERE c.tenant_id = t AND (c.plant_id = plant OR c.plant_id IS NULL)
                                 AND c.effective_from <= (pg_catalog.now() AT TIME ZONE p.timezone)::date
                               ORDER BY (c.plant_id IS NULL), c.effective_from DESC LIMIT 1) b ON true
               WHERE p.tenant_id = t AND p.id = plant
            $fn$;
            REVOKE ALL ON FUNCTION eora_plant_production_date(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_plant_production_date(uuid, uuid) TO eora_app;
            SQL);
        $this->patch(false);
    }

    public function down(): void
    {
        $this->patch(true);
        DB::unprepared('DROP FUNCTION eora_plant_production_date(uuid, uuid)');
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
