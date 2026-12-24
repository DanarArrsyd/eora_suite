<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Parts with several processes (A22 PR-1, doc 58, D-173): each counted process of a work order makes its own stock.
 *
 * - `item_stages`: the semi-finished item a process step of a part makes (`<ID PART>-<step key>`), the same through every
 *   routing version, so what is left in a rack stays usable.
 * - `work_order_stages`: the counted processes of a released work order, written by the release only. A work order without
 *   them (one process, a paired output, an unplanned one, or released before this) works as it did.
 * - A run belongs to one stage. Good output of a stage with a next one goes to Material at Production of the next one's
 *   work center, for the same work order; only the last stage makes the work order's item. A stage consumes only its own
 *   inputs, and makes no more pieces than it used of the stage before.
 * - `count_differences`: pieces a physical count did not find, at a result or at a return. The number is recorded by
 *   itself; the cause may stay empty and be filled in later. Movement code `COUNT_DIFFERENCE` takes them off the line when
 *   a return is received; semi-finished items of a stage only.
 * - Repaired pieces of a stage go back to their process: to the line while the work order runs, else to a materials rack.
 */
return new class extends Migration
{
    private const string CODES = "'RCPT_SUPPLIER', 'INCOMING_RELEASE', 'ISSUE_TO_PROD', 'CUSTODY_ACCEPT', 'TRANSFER_LOC', 'TRANSFER_PLANT_OUT', 'TRANSFER_PLANT_IN', 'CONSUME',
              'RETURN_FROM_PROD', 'LOT_SPLIT_OUT', 'LOT_SPLIT_IN', 'OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT', 'OUTPUT_SCRAP', 'OUTPUT_OTHER', 'QC_RELEASE',
              'QC_HOLD', 'QC_REWORK', 'QC_REJECT', 'REWORK_IN', 'REWORK_OUT', 'FG_RECEIPT', 'PICK', 'SHIP', 'ADJ_PLUS', 'ADJ_MINUS', 'SCRAP_DISPOSAL', 'WO_CLOSE_SCRAP', 'OPENING_IN',
              'RETURN_FROM_CUSTOMER', 'SHIP_REPLACEMENT', 'RETURN_TO_SENDER', 'FG_RECALL'";

    /** [function, original text, replacement] patched in place (asserted exactly once), restored by down(). */
    private const array PATCHES = [
        ['eora_check_inventory_posting()',
            "WHEN 'MAT_RETURN' THEN ARRAY['RETURN_FROM_PROD']",
            "WHEN 'MAT_RETURN' THEN ARRAY['RETURN_FROM_PROD', 'COUNT_DIFFERENCE']"],
        // the item a run makes is its stage's
        ['eora_check_production_posting()',
            'SELECT pr.work_order_id, pr.work_center_id, wo.item_id, i.inspection_required, v.paired_item_id INTO r',
            'SELECT pr.work_order_id, pr.work_center_id, coalesce(st.output_item_id, wo.item_id) AS item_id, i.inspection_required, v.paired_item_id,
                    st.id AS stage_id, st.output_item_id AS stage_item_id, nx.work_center_id AS next_work_center_id INTO r', ],
        ['eora_check_production_posting()',
            'JOIN public.routing_versions v ON v.tenant_id = wo.tenant_id AND v.id = wo.routing_version_id
   WHERE pr.tenant_id = NEW.tenant_id AND pr.id = NEW.source_id;',
            'JOIN public.routing_versions v ON v.tenant_id = wo.tenant_id AND v.id = wo.routing_version_id
    LEFT JOIN public.work_order_stages st ON st.tenant_id = pr.tenant_id AND st.id = pr.stage_id
    LEFT JOIN public.work_order_stages nx ON nx.tenant_id = st.tenant_id AND nx.work_order_id = st.work_order_id AND nx.stage_no = st.stage_no + 1
   WHERE pr.tenant_id = NEW.tenant_id AND pr.id = NEW.source_id;', ],
        // good output of a stage with a next one: at that one's line, for the same work order
        ['eora_check_production_posting()',
            "WHEN m.movement_code = 'OUTPUT_GOOD' THEN",
            "WHEN m.movement_code = 'OUTPUT_GOOD' AND r.stage_item_id IS NOT NULL THEN
              m.item_id = r.stage_item_id AND m.lot_id IS NOT NULL AND l.location_type = 'MAT_AT_PROD' AND l.work_center_id = r.next_work_center_id
              AND m.wo_id IS NOT DISTINCT FROM r.work_order_id AND m.stock_status = 'UNRESTRICTED'
            WHEN m.movement_code = 'OUTPUT_GOOD' THEN", ],
        // an issue also takes what an earlier process left in a rack, to the process that consumes it
        ['eora_guard_material_leg()',
            "IF NOT EXISTS (SELECT 1 FROM public.work_order_materials m WHERE m.tenant_id = NEW.tenant_id AND m.work_order_id = NEW.wo_id AND m.component_item_id = NEW.item_id) THEN
      RAISE EXCEPTION 'an issue moves",
            "IF NOT EXISTS (SELECT 1 FROM public.work_order_materials m WHERE m.tenant_id = NEW.tenant_id AND m.work_order_id = NEW.wo_id AND m.component_item_id = NEW.item_id)
       AND NOT EXISTS (SELECT 1 FROM public.work_order_stages s JOIN public.work_order_stages n ON n.tenant_id = s.tenant_id AND n.work_order_id = s.work_order_id AND n.stage_no = s.stage_no + 1
                        WHERE s.tenant_id = NEW.tenant_id AND s.work_order_id = NEW.wo_id AND s.output_item_id = NEW.item_id
                          AND (NOT to_production OR n.work_center_id = loc.work_center_id)) THEN
      RAISE EXCEPTION 'an issue moves", ],
        ['eora_guard_material_leg()',
            "IF NOT to_production AND loc.location_type IS DISTINCT FROM 'RM_WAREHOUSE' THEN",
            "IF NEW.movement_code = 'COUNT_DIFFERENCE' AND NEW.qty_signed > 0 THEN
    IF loc.location_type IS DISTINCT FROM 'V_ADJUSTMENT'
       OR NOT EXISTS (SELECT 1 FROM public.item_stages s WHERE s.tenant_id = NEW.tenant_id AND s.stage_item_id = NEW.item_id) THEN
      RAISE EXCEPTION 'only semi-finished pieces of a process are written off by a count' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
  END IF;
  IF NOT to_production AND loc.location_type IS DISTINCT FROM 'RM_WAREHOUSE' THEN", ],
        ['eora_guard_material_leg()',
            "IF d.doc_type IN ('LOT_SPLIT', 'STOCK_ADJUSTMENT', 'PRODUCTION_POSTING', 'WO_CLOSE_EXCEPTION') AND NEW.wo_id IS NOT NULL THEN",
            "IF d.doc_type IN ('LOT_SPLIT', 'STOCK_ADJUSTMENT', 'PRODUCTION_POSTING', 'WO_CLOSE_EXCEPTION', 'REWORK_POSTING') AND NEW.wo_id IS NOT NULL THEN"],
        // repaired pieces of a stage go back to their process
        ['eora_check_rework_posting()',
            'AND (m.run_id, m.wo_id, m.schedule_line_id,',
            'AND (m.run_id, CASE WHEN l.location_type = \'MAT_AT_PROD\' THEN NULL ELSE m.wo_id END, m.schedule_line_id,'],
        ['eora_check_rework_posting()',
            "WHEN m.stock_status = 'PENDING_QC' THEN m.qty_signed > 0 AND l.location_type = 'QC_AREA' AND m.reason_code IS NULL",
            "WHEN m.stock_status = 'PENDING_QC' THEN m.qty_signed > 0 AND l.location_type = 'QC_AREA' AND m.reason_code IS NULL
                                                               AND NOT EXISTS (SELECT 1 FROM public.item_stages s WHERE s.tenant_id = m.tenant_id AND s.stage_item_id = m.item_id)
                              WHEN m.stock_status = 'UNRESTRICTED' THEN m.qty_signed > 0 AND m.reason_code IS NULL
                                   AND EXISTS (SELECT 1 FROM public.item_stages s WHERE s.tenant_id = m.tenant_id AND s.stage_item_id = m.item_id)
                                   AND (l.location_type = 'RM_WAREHOUSE' OR (l.location_type = 'MAT_AT_PROD' AND EXISTS (
                                         SELECT 1 FROM public.work_order_stages s JOIN public.work_order_stages n ON n.tenant_id = s.tenant_id AND n.work_order_id = s.work_order_id AND n.stage_no = s.stage_no + 1
                                          WHERE s.tenant_id = m.tenant_id AND s.work_order_id = m.wo_id AND s.output_item_id = m.item_id AND n.work_center_id = l.work_center_id)))", ],
    ];

    public function up(): void
    {
        $codes = self::CODES;
        DB::unprepared(<<<'SQL'
            CREATE TABLE item_stages (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid NOT NULL DEFAULT uuidv7(),
              item_id uuid NOT NULL,
              step_key text NOT NULL CHECK (step_key ~ '^[A-Z][A-Z0-9_-]{0,35}$'),
              stage_item_id uuid NOT NULL,
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (id),
              UNIQUE (tenant_id, item_id, step_key),
              UNIQUE (tenant_id, stage_item_id),
              FOREIGN KEY (tenant_id, item_id) REFERENCES items (tenant_id, id),
              FOREIGN KEY (tenant_id, stage_item_id) REFERENCES items (tenant_id, id),
              CHECK (item_id <> stage_item_id)
            );
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON item_stages FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            ALTER TABLE item_stages ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON item_stages TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT ON item_stages TO eora_app;

            CREATE OR REPLACE FUNCTION eora_guard_item_stage() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM public.items s JOIN public.items i ON i.tenant_id = s.tenant_id AND i.id = NEW.item_id
                              WHERE s.tenant_id = NEW.tenant_id AND s.id = NEW.stage_item_id AND s.item_type = 'SEMI_FINISHED' AND s.lot_controlled
                                AND s.base_uom_id = i.base_uom_id AND i.item_type IN ('FINISHED', 'SEMI_FINISHED')) THEN
                RAISE EXCEPTION 'a process step makes a lot-controlled semi-finished item in the unit of its part' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_item_stage() FROM PUBLIC;
            CREATE TRIGGER guard_item_stage BEFORE INSERT ON item_stages FOR EACH ROW EXECUTE FUNCTION eora_guard_item_stage();

            CREATE TABLE work_order_stages (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid NOT NULL DEFAULT uuidv7(),
              plant_id uuid NOT NULL,
              work_order_id uuid NOT NULL,
              stage_no integer NOT NULL CHECK (stage_no BETWEEN 1 AND 200),
              routing_operation_id uuid NOT NULL,
              op_seq integer NOT NULL,
              work_center_id uuid NOT NULL,
              -- what the stage makes; empty on the last one, which makes the work order's item
              output_item_id uuid,
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (id),
              UNIQUE (tenant_id, id),
              UNIQUE (tenant_id, work_order_id, id),
              UNIQUE (tenant_id, work_order_id, stage_no),
              UNIQUE (tenant_id, work_order_id, routing_operation_id),
              FOREIGN KEY (tenant_id, plant_id, work_order_id) REFERENCES work_orders (tenant_id, plant_id, id),
              FOREIGN KEY (tenant_id, work_center_id, routing_operation_id) REFERENCES routing_operations (tenant_id, work_center_id, id),
              FOREIGN KEY (tenant_id, output_item_id) REFERENCES items (tenant_id, id)
            );
            CREATE INDEX work_order_stages_output_idx ON work_order_stages (tenant_id, output_item_id) WHERE output_item_id IS NOT NULL;
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON work_order_stages FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            ALTER TABLE work_order_stages ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON work_order_stages TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT ON work_order_stages TO eora_app;

            CREATE OR REPLACE FUNCTION eora_guard_work_order_stage() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM public.work_orders w JOIN public.routing_operations o ON o.tenant_id = w.tenant_id AND o.routing_version_id = w.routing_version_id
                              JOIN public.routing_versions v ON v.tenant_id = w.tenant_id AND v.id = w.routing_version_id AND v.paired_item_id IS NULL
                              WHERE w.tenant_id = NEW.tenant_id AND w.id = NEW.work_order_id AND w.status = 'RELEASED' AND w.released_at = pg_catalog.now()
                                AND w.reason_code IS DISTINCT FROM 'UNPLANNED' AND o.id = NEW.routing_operation_id AND o.op_seq = NEW.op_seq
                                AND (NEW.output_item_id IS NULL OR EXISTS (SELECT 1 FROM public.item_stages s
                                       WHERE s.tenant_id = w.tenant_id AND s.item_id = w.item_id AND s.stage_item_id = NEW.output_item_id))) THEN
                RAISE EXCEPTION 'the processes of a work order are written by its release, from its routing' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_work_order_stage() FROM PUBLIC;
            CREATE TRIGGER guard_work_order_stage BEFORE INSERT ON work_order_stages FOR EACH ROW EXECUTE FUNCTION eora_guard_work_order_stage();

            -- numbered 1..n in routing order; every stage but the last makes a semi-finished item, the last the part itself
            CREATE OR REPLACE FUNCTION eora_check_work_order_stages() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF EXISTS (SELECT 1 FROM (
                    SELECT s.stage_no, s.output_item_id, pg_catalog.row_number() OVER (ORDER BY s.op_seq) AS n, pg_catalog.count(*) OVER () AS total,
                           (SELECT pg_catalog.max(o.op_seq) FROM public.routing_operations o JOIN public.work_orders w ON w.tenant_id = o.tenant_id AND w.routing_version_id = o.routing_version_id
                             WHERE w.tenant_id = s.tenant_id AND w.id = s.work_order_id) AS last_op, s.op_seq
                      FROM public.work_order_stages s WHERE s.tenant_id = NEW.tenant_id AND s.work_order_id = NEW.work_order_id) x
                   WHERE x.stage_no <> x.n OR (x.output_item_id IS NULL) <> (x.n = x.total) OR (x.n = x.total AND x.op_seq <> x.last_op)) THEN
                RAISE EXCEPTION 'the processes of a work order follow its routing and end with the last operation' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_check_work_order_stages() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_work_order_stages AFTER INSERT ON work_order_stages DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW EXECUTE FUNCTION eora_check_work_order_stages();

            -- the stage that uses a material line; empty on a work order without stages
            ALTER TABLE work_order_materials ADD COLUMN stage_id uuid;
            ALTER TABLE work_order_materials ADD CONSTRAINT work_order_materials_stage_fk FOREIGN KEY (tenant_id, work_order_id, stage_id) REFERENCES work_order_stages (tenant_id, work_order_id, id);

            ALTER TABLE production_runs ADD COLUMN stage_id uuid;
            ALTER TABLE production_runs ADD CONSTRAINT production_runs_stage_fk FOREIGN KEY (tenant_id, work_order_id, stage_id) REFERENCES work_order_stages (tenant_id, work_order_id, id);
            CREATE INDEX production_runs_stage_idx ON production_runs (tenant_id, stage_id) WHERE stage_id IS NOT NULL;

            -- a run of a work order with stages is of one of them, at its work center, and of the operation its SPK line plans
            CREATE OR REPLACE FUNCTION eora_guard_run_stage() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF (NEW.stage_id IS NULL AND EXISTS (SELECT 1 FROM public.work_order_stages s WHERE s.tenant_id = NEW.tenant_id AND s.work_order_id = NEW.work_order_id))
                 OR (NEW.stage_id IS NOT NULL AND NOT EXISTS (
                       SELECT 1 FROM public.work_order_stages s WHERE s.tenant_id = NEW.tenant_id AND s.id = NEW.stage_id AND s.work_order_id = NEW.work_order_id
                          AND s.work_center_id = NEW.work_center_id AND (NEW.spk_line_id IS NULL OR EXISTS (
                                SELECT 1 FROM public.spk_lines l WHERE l.tenant_id = NEW.tenant_id AND l.id = NEW.spk_line_id AND l.routing_operation_id = s.routing_operation_id)))) THEN
                RAISE EXCEPTION 'a run works on one counted process of its work order, at its work center' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_run_stage() FROM PUBLIC;
            CREATE TRIGGER guard_run_stage BEFORE INSERT ON production_runs FOR EACH ROW EXECUTE FUNCTION eora_guard_run_stage();

            -- a stage consumes its own inputs only, needs the pieces of the stage before it, and makes no more than it used of them
            CREATE OR REPLACE FUNCTION eora_check_stage_posting() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              s record;
              used numeric;
              made numeric;
            BEGIN
              IF TG_OP = 'UPDATE' OR NEW.status <> 'POSTED' THEN
                RETURN NULL;
              END IF;
              SELECT st.id, st.work_order_id, prev.output_item_id AS input_item_id INTO s
                FROM public.production_runs r JOIN public.work_order_stages st ON st.tenant_id = r.tenant_id AND st.id = r.stage_id
                LEFT JOIN public.work_order_stages prev ON prev.tenant_id = st.tenant_id AND prev.work_order_id = st.work_order_id AND prev.stage_no = st.stage_no - 1
               WHERE r.tenant_id = NEW.tenant_id AND r.id = NEW.source_id;
              IF NOT FOUND THEN
                RETURN NULL;
              END IF;
              IF EXISTS (SELECT 1 FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND m.movement_code = 'CONSUME'
                            AND m.item_id IS DISTINCT FROM s.input_item_id
                            AND NOT EXISTS (SELECT 1 FROM public.work_order_materials w WHERE w.tenant_id = m.tenant_id AND w.work_order_id = s.work_order_id
                                              AND w.stage_id = s.id AND w.component_item_id = m.item_id)) THEN
                RAISE EXCEPTION 'a process consumes its own materials and what the process before it made' USING ERRCODE = '23514';
              END IF;
              IF s.input_item_id IS NOT NULL THEN
                SELECT coalesce(-sum(m.qty_signed), 0) INTO used FROM public.inventory_movements m
                 WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND m.movement_code = 'CONSUME' AND m.item_id = s.input_item_id AND m.qty_signed < 0;
                SELECT coalesce(sum(m.qty_signed), 0) INTO made FROM public.inventory_movements m
                 WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND m.movement_code IN ('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT') AND m.qty_signed > 0;
                IF used <= 0 OR made > used THEN
                  RAISE EXCEPTION 'a process makes no more pieces than it used of the process before it' USING ERRCODE = '23514';
                END IF;
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_check_stage_posting() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_stage_posting AFTER INSERT OR UPDATE ON inventory_documents DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.doc_type = 'PRODUCTION_POSTING') EXECUTE FUNCTION eora_check_stage_posting();

            CREATE TABLE count_differences (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid NOT NULL DEFAULT uuidv7(),
              plant_id uuid NOT NULL,
              document_id uuid NOT NULL,
              work_order_id uuid NOT NULL,
              -- the process that counted
              stage_id uuid NOT NULL,
              item_id uuid NOT NULL,
              lot_id uuid,
              qty numeric(20, 6) NOT NULL CHECK (qty > 0),
              cause text CHECK (cause IN ('NG_NOT_RECORDED', 'PREVIOUS_COUNT', 'SETUP', 'UNKNOWN')),
              note text CHECK (length(note) BETWEEN 1 AND 500 AND note = btrim(note)),
              cause_by uuid,
              cause_at timestamptz,
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (id),
              UNIQUE (tenant_id, id),
              UNIQUE (tenant_id, document_id),
              FOREIGN KEY (tenant_id, plant_id, document_id) REFERENCES inventory_documents (tenant_id, plant_id, id),
              FOREIGN KEY (tenant_id, work_order_id, stage_id) REFERENCES work_order_stages (tenant_id, work_order_id, id),
              FOREIGN KEY (tenant_id, item_id) REFERENCES items (tenant_id, id),
              FOREIGN KEY (tenant_id, item_id, lot_id) REFERENCES lots (tenant_id, item_id, id),
              CHECK ((cause IS NULL) = (cause_by IS NULL) AND (cause IS NULL) = (cause_at IS NULL) AND (note IS NULL OR cause IS NOT NULL))
            );
            CREATE INDEX count_differences_plant_idx ON count_differences (tenant_id, plant_id, created_at DESC);
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON count_differences FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            ALTER TABLE count_differences ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON count_differences TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT ON count_differences TO eora_app;
            GRANT UPDATE (cause, note, cause_by, cause_at) ON count_differences TO eora_app;

            CREATE OR REPLACE FUNCTION eora_guard_count_difference() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              a uuid := (SELECT c.actor FROM ctx_api.context() c);
            BEGIN
              IF TG_OP = 'INSERT' THEN
                IF NOT EXISTS (SELECT 1 FROM public.inventory_documents d WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.document_id
                                 AND d.doc_type IN ('PRODUCTION_POSTING', 'MAT_RETURN') AND d.status = 'POSTED' AND d.posted_at = pg_catalog.now()) THEN
                  RAISE EXCEPTION 'a count difference is recorded with the posting that found it' USING ERRCODE = '23514';
                END IF;
              ELSIF NOT public.eora_actor_may('production.posting.post', NEW.plant_id) THEN
                RAISE EXCEPTION 'the cause of a count difference is filled in by production of its plant' USING ERRCODE = '42501';
              ELSIF NEW.cause IS NULL THEN
                RAISE EXCEPTION 'a cause is changed, never emptied' USING ERRCODE = '23514';
              END IF;
              IF NEW.cause IS NOT NULL AND (NEW.cause_by IS DISTINCT FROM a OR NEW.cause_at IS DISTINCT FROM pg_catalog.now()) THEN
                RAISE EXCEPTION 'a cause names who filled it in, now' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_count_difference() FROM PUBLIC;
            CREATE TRIGGER guard_count_difference BEFORE INSERT OR UPDATE ON count_differences FOR EACH ROW EXECUTE FUNCTION eora_guard_count_difference();

            -- the number is what the document says: pieces used but not made, or written off by the return
            CREATE OR REPLACE FUNCTION eora_check_count_difference() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              n numeric;
            BEGIN
              SELECT CASE d.doc_type
                       WHEN 'MAT_RETURN' THEN (SELECT coalesce(sum(m.qty_signed), 0) FROM public.inventory_movements m
                          WHERE m.tenant_id = d.tenant_id AND m.document_id = d.id AND m.movement_code = 'COUNT_DIFFERENCE' AND m.qty_signed > 0 AND m.item_id = NEW.item_id)
                       ELSE (SELECT coalesce(-sum(m.qty_signed) FILTER (WHERE m.movement_code = 'CONSUME' AND m.qty_signed < 0 AND m.item_id = NEW.item_id), 0)
                                  - coalesce(sum(m.qty_signed) FILTER (WHERE m.movement_code IN ('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT') AND m.qty_signed > 0), 0)
                               FROM public.inventory_movements m WHERE m.tenant_id = d.tenant_id AND m.document_id = d.id) END INTO n
                FROM public.inventory_documents d WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.document_id;
              IF n IS DISTINCT FROM NEW.qty THEN
                RAISE EXCEPTION 'a count difference is the number its posting shows' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_check_count_difference() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_count_difference AFTER INSERT ON count_differences DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW EXECUTE FUNCTION eora_check_count_difference();
            SQL);
        DB::unprepared("ALTER TABLE inventory_movements DROP CONSTRAINT inventory_movements_movement_code_check;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_code_check CHECK (movement_code IN ({$codes}, 'COUNT_DIFFERENCE'))");
        // pieces of a process allow as many as were used (doc 58 P-11)
        DB::unprepared("ALTER TABLE variance_results DROP CONSTRAINT variance_results_formula_code_check;
            ALTER TABLE variance_results ADD CONSTRAINT variance_results_formula_code_check CHECK (formula_code IN ('SHEET_V1', 'COIL_V1', 'STAGE_V1'))");
        $this->patch(false);
    }

    public function down(): void
    {
        // stock made by a process cannot be described by the schema before it; the migration owner sees no rows under
        // FORCE ROW LEVEL SECURITY, so it is lifted for this check only (DDL is transactional)
        DB::unprepared('ALTER TABLE item_stages NO FORCE ROW LEVEL SECURITY');
        $made = DB::selectOne('select 1 as made from item_stages limit 1') !== null;
        DB::unprepared('ALTER TABLE item_stages FORCE ROW LEVEL SECURITY');
        if ($made) {
            throw new RuntimeException('Semi-finished items of processes exist; this migration cannot be rolled back without losing their history.');
        }
        $this->patch(true);
        $codes = self::CODES;
        DB::unprepared(<<<SQL
            ALTER TABLE inventory_movements DROP CONSTRAINT inventory_movements_movement_code_check;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_code_check CHECK (movement_code IN ({$codes}));
            ALTER TABLE variance_results DROP CONSTRAINT variance_results_formula_code_check;
            ALTER TABLE variance_results ADD CONSTRAINT variance_results_formula_code_check CHECK (formula_code IN ('SHEET_V1', 'COIL_V1'));
            DROP TABLE count_differences;
            DROP FUNCTION eora_check_count_difference();
            DROP FUNCTION eora_guard_count_difference();
            DROP TRIGGER check_stage_posting ON inventory_documents;
            DROP FUNCTION eora_check_stage_posting();
            DROP TRIGGER guard_run_stage ON production_runs;
            DROP FUNCTION eora_guard_run_stage();
            ALTER TABLE production_runs DROP COLUMN stage_id;
            ALTER TABLE work_order_materials DROP COLUMN stage_id;
            DROP TABLE work_order_stages;
            DROP FUNCTION eora_check_work_order_stages();
            DROP FUNCTION eora_guard_work_order_stage();
            DROP TABLE item_stages;
            DROP FUNCTION eora_guard_item_stage();
            SQL);
    }

    private function patch(bool $back): void
    {
        foreach ($back ? array_reverse(self::PATCHES) : self::PATCHES as [$function, $from, $to]) {
            [$find, $replace] = $back ? [$to, $from] : [$from, $to];
            $definition = (string) DB::selectOne('select pg_get_functiondef(?::regprocedure) as d', [$function])->d;
            if (substr_count($definition, $find) !== 1) {
                throw new RuntimeException("Cannot patch {$function}: the expected text is not there exactly once: ".substr($find, 0, 60));
            }
            // the definition comes from the database itself (pg_get_functiondef), changed only by the constant texts above
            DB::connection()->getPdo()->exec(str_replace($find, $replace, $definition));
        }
    }
};
