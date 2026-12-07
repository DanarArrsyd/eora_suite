<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SPK per Line, slice 3 — execution link (doc 38 §3 steps 4–6, §9.3, §10 #4–#6).
 *
 * - `spk_lines.line_key`: one planned line through its revisions (a revision copies it), so what production posted on a
 *   line counts on every revision of it. `carried_from_key`: the line of an earlier, closed SPK whose remaining this line
 *   carries over (never twice, never moved without the planner).
 * - `production_runs.spk_line_id`: a run started from a line of a released SPK; it runs that line's work order on the
 *   SPK's line (work center) and the line's machine.
 * - A line with a run keeps its work order, operation, machine, setup and QC sample minutes; its planned quantity never goes below the good + NG
 *   pieces posted on it; a revision keeps every line production started while its work order still runs and its
 *   machine is still on the line. The database repeats each rule.
 * - An SPK still posts nothing: actuals are read from production postings (single ledger).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE spk_lines ADD COLUMN line_key uuid NOT NULL DEFAULT uuidv7();
            ALTER TABLE spk_lines ADD COLUMN carried_from_key uuid;
            ALTER TABLE spk_lines ADD CONSTRAINT spk_lines_one_key UNIQUE (tenant_id, spk_id, line_key);
            CREATE INDEX spk_lines_key_idx ON spk_lines (tenant_id, line_key);
            CREATE INDEX spk_lines_carried_idx ON spk_lines (tenant_id, carried_from_key) WHERE carried_from_key IS NOT NULL;

            ALTER TABLE production_runs ADD COLUMN spk_line_id uuid;
            ALTER TABLE production_runs ADD CONSTRAINT production_runs_spk_line_fk FOREIGN KEY (tenant_id, spk_line_id) REFERENCES spk_lines (tenant_id, id);
            CREATE INDEX production_runs_spk_line_idx ON production_runs (tenant_id, spk_line_id) WHERE spk_line_id IS NOT NULL;

            -- good + NG pieces of the work order's own item posted by the runs started from a line (any revision of it)
            CREATE OR REPLACE FUNCTION eora_spk_line_done(t uuid, k uuid) RETURNS numeric LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT coalesce(sum(m.qty_signed), 0)
                FROM public.spk_lines x
                JOIN public.production_runs r ON r.tenant_id = x.tenant_id AND r.spk_line_id = x.id
                JOIN public.work_orders w ON w.tenant_id = r.tenant_id AND w.id = r.work_order_id
                JOIN public.inventory_documents d ON d.tenant_id = r.tenant_id AND d.source_id = r.id AND d.doc_type = 'PRODUCTION_POSTING' AND d.status = 'POSTED'
                JOIN public.inventory_movements m ON m.tenant_id = d.tenant_id AND m.document_id = d.id
               WHERE x.tenant_id = t AND x.line_key = k AND m.item_id = w.item_id AND m.qty_signed > 0
                 AND m.movement_code IN ('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT')
            $fn$;
            REVOKE ALL ON FUNCTION eora_spk_line_done(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_spk_line_done(uuid, uuid) TO eora_app;

            -- a run started from an SPK line: a line of a released SPK, its work order on the SPK's line and the line's machine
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
            REVOKE ALL ON FUNCTION eora_guard_run_spk_line() FROM PUBLIC;
            CREATE TRIGGER guard_spk_line BEFORE INSERT ON production_runs FOR EACH ROW EXECUTE FUNCTION eora_guard_run_spk_line();

            -- an SPK line continues a line of the SPK it revises, keeps what production started, and plans no less than was posted
            CREATE OR REPLACE FUNCTION eora_guard_spk_line_progress() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE h record; ran record; src record;
            BEGIN
              -- one carry-over per source line: serialised per source, so two drafts never both take the same remaining
              IF NEW.carried_from_key IS NOT NULL THEN
                PERFORM pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended('spk-carry:' || NEW.carried_from_key::text, 0));
                IF EXISTS (SELECT 1 FROM public.spk_lines z JOIN public.spk_headers zh ON zh.tenant_id = z.tenant_id AND zh.id = z.spk_id
                            WHERE z.tenant_id = NEW.tenant_id AND z.carried_from_key = NEW.carried_from_key
                              AND z.line_key <> NEW.line_key AND zh.status <> 'CANCELLED') THEN
                  RAISE EXCEPTION 'an SPK line is carried over once' USING ERRCODE = '23514';
                END IF;
              END IF;
              SELECT x.previous_id, x.plant_id, x.work_center_id, x.production_date INTO h
                FROM public.spk_headers x WHERE x.tenant_id = NEW.tenant_id AND x.id = NEW.spk_id;
              IF EXISTS (SELECT 1 FROM public.spk_lines x WHERE x.tenant_id = NEW.tenant_id AND x.line_key = NEW.line_key AND x.spk_id <> NEW.spk_id)
                 AND NOT EXISTS (SELECT 1 FROM public.spk_lines x WHERE x.tenant_id = NEW.tenant_id AND x.line_key = NEW.line_key AND x.spk_id = h.previous_id) THEN
                RAISE EXCEPTION 'an SPK line continues only a line of the SPK it revises' USING ERRCODE = '23514';
              END IF;
              IF NEW.carried_from_key IS NOT NULL THEN
                SELECT sh.plant_id, sh.work_center_id, sh.production_date INTO src FROM public.spk_lines x
                  JOIN public.spk_headers sh ON sh.tenant_id = x.tenant_id AND sh.id = x.spk_id
                 WHERE x.tenant_id = NEW.tenant_id AND x.line_key = NEW.carried_from_key AND sh.status = 'CLOSED' LIMIT 1;
                IF NOT FOUND OR (src.plant_id, src.work_center_id) IS DISTINCT FROM (h.plant_id, h.work_center_id) OR src.production_date >= h.production_date THEN
                  RAISE EXCEPTION 'a line carries over from a closed SPK of the same line on an earlier day' USING ERRCODE = '23514';
                END IF;
              END IF;
              SELECT x.work_order_id, x.routing_operation_id, x.machine_id, x.setup_minutes, x.qc_sample_minutes INTO ran FROM public.spk_lines x
                JOIN public.production_runs r ON r.tenant_id = x.tenant_id AND r.spk_line_id = x.id
               WHERE x.tenant_id = NEW.tenant_id AND x.line_key = NEW.line_key AND r.status <> 'CANCELLED' ORDER BY r.opened_at DESC LIMIT 1;
              -- only quantity, priority, shift and note change once production started (doc 38 §3)
              IF FOUND AND (ran.work_order_id, ran.routing_operation_id, ran.machine_id, ran.setup_minutes, ran.qc_sample_minutes)
                           IS DISTINCT FROM (NEW.work_order_id, NEW.routing_operation_id, NEW.machine_id, NEW.setup_minutes, NEW.qc_sample_minutes) THEN
                RAISE EXCEPTION 'an SPK line with a production run keeps its work order, operation, machine, setup and QC sample minutes' USING ERRCODE = '23514';
              END IF;
              IF NEW.planned_qty < public.eora_spk_line_done(NEW.tenant_id, NEW.line_key) THEN
                RAISE EXCEPTION 'an SPK line plans no less than the good and NG pieces posted on it' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END $fn$;
            REVOKE ALL ON FUNCTION eora_guard_spk_line_progress() FROM PUBLIC;
            CREATE TRIGGER guard_line_progress BEFORE INSERT ON spk_lines FOR EACH ROW EXECUTE FUNCTION eora_guard_spk_line_progress();

            -- at release: a revision keeps every line production started, and no line plans less than was posted on it since it was saved
            CREATE OR REPLACE FUNCTION eora_guard_spk_progress() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.previous_id IS NOT NULL AND EXISTS (
                   SELECT 1 FROM public.spk_lines p
                    WHERE p.tenant_id = NEW.tenant_id AND p.spk_id = NEW.previous_id
                      -- a line whose work order is no longer running, or whose machine left the line, is finished: it may drop out
                      AND EXISTS (SELECT 1 FROM public.work_orders w WHERE w.tenant_id = p.tenant_id AND w.id = p.work_order_id AND w.status IN ('RELEASED', 'IN_PROGRESS'))
                      AND EXISTS (SELECT 1 FROM public.machines m WHERE m.tenant_id = p.tenant_id AND m.id = p.machine_id AND m.status = 'ACTIVE' AND m.work_center_id = NEW.work_center_id)
                      AND EXISTS (SELECT 1 FROM public.spk_lines x JOIN public.production_runs r ON r.tenant_id = x.tenant_id AND r.spk_line_id = x.id
                                   WHERE x.tenant_id = p.tenant_id AND x.line_key = p.line_key AND r.status <> 'CANCELLED')
                      AND NOT EXISTS (SELECT 1 FROM public.spk_lines y WHERE y.tenant_id = NEW.tenant_id AND y.spk_id = NEW.id AND y.line_key = p.line_key)) THEN
                RAISE EXCEPTION 'a revision keeps every SPK line production started' USING ERRCODE = '23514';
              END IF;
              -- a run may have started on the released SPK after this revision was saved: the line still runs what it started
              IF EXISTS (SELECT 1 FROM public.spk_lines y WHERE y.tenant_id = NEW.tenant_id AND y.spk_id = NEW.id
                           AND EXISTS (SELECT 1 FROM public.spk_lines x JOIN public.production_runs r ON r.tenant_id = x.tenant_id AND r.spk_line_id = x.id
                                        WHERE x.tenant_id = y.tenant_id AND x.line_key = y.line_key AND r.status <> 'CANCELLED'
                                          AND (x.work_order_id, x.routing_operation_id, x.machine_id, x.setup_minutes, x.qc_sample_minutes)
                                              IS DISTINCT FROM (y.work_order_id, y.routing_operation_id, y.machine_id, y.setup_minutes, y.qc_sample_minutes))) THEN
                RAISE EXCEPTION 'an SPK line with a production run keeps its work order, operation, machine, setup and QC sample minutes' USING ERRCODE = '23514';
              END IF;
              IF EXISTS (SELECT 1 FROM public.spk_lines y WHERE y.tenant_id = NEW.tenant_id AND y.spk_id = NEW.id
                           AND y.planned_qty < public.eora_spk_line_done(y.tenant_id, y.line_key)) THEN
                RAISE EXCEPTION 'an SPK line plans no less than the good and NG pieces posted on it' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END $fn$;
            REVOKE ALL ON FUNCTION eora_guard_spk_progress() FROM PUBLIC;
            CREATE TRIGGER guard_progress BEFORE UPDATE OF status ON spk_headers
              FOR EACH ROW WHEN (OLD.status = 'DRAFT' AND NEW.status = 'RELEASED') EXECUTE FUNCTION eora_guard_spk_progress();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER guard_progress ON spk_headers;
            DROP TRIGGER guard_line_progress ON spk_lines;
            DROP TRIGGER guard_spk_line ON production_runs;
            DROP FUNCTION eora_guard_spk_progress();
            DROP FUNCTION eora_guard_spk_line_progress();
            DROP FUNCTION eora_guard_run_spk_line();
            DROP FUNCTION eora_spk_line_done(uuid, uuid);
            ALTER TABLE production_runs DROP COLUMN spk_line_id;
            ALTER TABLE spk_lines DROP COLUMN carried_from_key;
            ALTER TABLE spk_lines DROP COLUMN line_key;
            SQL);
    }
};
