<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One open run per SPK line (D-172, BR-OUT-10): a second run started from a line, or from a revision of it, is refused
 * while one is open. The API refuses it first with the run's number; this repeats the rule for every other way in.
 * Checked when a run is inserted, so lines that already have two open runs stay as they are until those are closed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION eora_guard_run_spk_line() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE l record;
            BEGIN
              IF NEW.spk_line_id IS NULL THEN
                RETURN NEW;
              END IF;
              -- the SPK is held until the run commits: its revision is never released past a run being started
              SELECT x.line_key, x.work_order_id, x.machine_id, h.status, h.plant_id, h.work_center_id INTO l
                FROM public.spk_lines x JOIN public.spk_headers h ON h.tenant_id = x.tenant_id AND h.id = x.spk_id
               WHERE x.tenant_id = NEW.tenant_id AND x.id = NEW.spk_line_id FOR SHARE OF h;
              IF l.status IS DISTINCT FROM 'RELEASED' THEN
                RAISE EXCEPTION 'a run starts from a line of a released SPK' USING ERRCODE = '23514';
              END IF;
              IF (l.plant_id, l.work_center_id, l.work_order_id, l.machine_id) IS DISTINCT FROM (NEW.plant_id, NEW.work_center_id, NEW.work_order_id, NEW.machine_id) THEN
                RAISE EXCEPTION 'a run started from an SPK line runs its work order on its line and machine' USING ERRCODE = '23514';
              END IF;
              -- one start at a time per work order, which a line keeps through its revisions: the next one sees this run
              PERFORM 1 FROM public.work_orders w WHERE w.tenant_id = NEW.tenant_id AND w.id = NEW.work_order_id FOR UPDATE;
              IF EXISTS (SELECT 1 FROM public.spk_lines x JOIN public.production_runs r ON r.tenant_id = x.tenant_id AND r.spk_line_id = x.id
                          WHERE x.tenant_id = NEW.tenant_id AND x.line_key = l.line_key AND r.status = 'OPEN') THEN
                RAISE EXCEPTION 'an SPK line has one open run at a time' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END $fn$;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION eora_guard_run_spk_line() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE l record;
            BEGIN
              IF NEW.spk_line_id IS NULL THEN
                RETURN NEW;
              END IF;
              -- the SPK is held until the run commits: its revision is never released past a run being started
              SELECT x.work_order_id, x.machine_id, h.status, h.plant_id, h.work_center_id INTO l
                FROM public.spk_lines x JOIN public.spk_headers h ON h.tenant_id = x.tenant_id AND h.id = x.spk_id
               WHERE x.tenant_id = NEW.tenant_id AND x.id = NEW.spk_line_id FOR SHARE OF h;
              IF l.status IS DISTINCT FROM 'RELEASED' THEN
                RAISE EXCEPTION 'a run starts from a line of a released SPK' USING ERRCODE = '23514';
              END IF;
              IF (l.plant_id, l.work_center_id, l.work_order_id, l.machine_id) IS DISTINCT FROM (NEW.plant_id, NEW.work_center_id, NEW.work_order_id, NEW.machine_id) THEN
                RAISE EXCEPTION 'a run started from an SPK line runs its work order on its line and machine' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END $fn$;
            SQL);
    }
};
