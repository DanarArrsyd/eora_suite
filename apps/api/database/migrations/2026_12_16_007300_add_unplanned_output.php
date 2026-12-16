<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Production output without a work order (A15 PR-1, doc 49, D-162).
 *
 * - A production leader or operator reports output made without a work order (`production.unplanned.report`). In one
 *   transaction the report drafts a work order with reason `UNPLANNED`, asks for and releases it (no second person: the
 *   review after posting replaces it, amending D-109), re-allocates material already at the work center from another
 *   running work order (`MAT_REALLOCATE`, amending D-110), opens a run, posts the output through the normal production
 *   posting (amending D-111 (5) for this path only), closes the run and sets the work order PRODUCTION_COMPLETE, where
 *   it is no supply for planning and its posting can still be reversed and corrected.
 * - `unplanned_output_reports` keeps the report: reason, who reported it, the review due in 2 working days, and the
 *   review by PPC or another production leader (`production.unplanned.review`), never the reporter. The accepted
 *   review closes the work order; after a correction a planner closes it as any other.
 * - The database lets the reporter through every step only for their own `UNPLANNED` work order, only in the transaction
 *   that writes the report and only while its posting is not recorded (`eora_unplanned_by_actor`); every other path keeps
 *   its permission. Material is taken from RELEASED or IN_PROGRESS work orders only.
 * - `MAT_REALLOCATE`: material of one item and lot at one Material at Production location moves from a running work
 *   order (`RETURN_FROM_PROD`, minus) to the unplanned work order (`ISSUE_TO_PROD`, plus), so the source work order's
 *   issued quantity, MRP committed material and the close reconciliation all read it.
 *
 * Existing tenants receive the template permissions through `eora:tenants:sync`.
 */
return new class extends Migration
{
    /** [code, action, sensitive, templates] */
    private const array PERMISSIONS = [
        ['production.unplanned.view', 'view', false, ['PRL', 'OPR', 'PPC', 'CSA', 'INV', 'QCS', 'AUD', 'SUP']],
        ['production.unplanned.report', 'create', false, ['PRL', 'OPR', 'SUP']],
        ['production.unplanned.review', 'approve', false, ['PPC', 'PRL', 'SUP']],
    ];

    private const string DOC_TYPES = "'RM_RECEIPT', 'INCOMING_RELEASE', 'MAT_ISSUE', 'CUSTODY_ACCEPT', 'MAT_TRANSFER', 'MAT_RETURN', 'LOT_SPLIT', 'PRODUCTION_POSTING',
              'QC_DISPOSITION', 'FG_RECEIPT', 'PICK', 'SHIPMENT', 'SCRAP_DISPOSITION', 'REWORK_POSTING', 'STOCK_ADJUSTMENT', 'REVERSAL', 'WO_CLOSE_EXCEPTION', 'OPENING_BALANCE', 'CUSTOMER_RETURN',
              'RETURN_TO_SENDER'";

    private const string REASONS = "'URGENT_ORDER', 'NO_MPS_YET', 'SAMPLE_TRIAL', 'NG_REPLACEMENT', 'OTHER', 'PLANNED', 'SPK'";

    /** [function, original text, replacement] patched in place (asserted exactly once), restored by down(). */
    private const array PATCHES = [
        ['eora_check_inventory_posting()',
            "WHEN 'RETURN_TO_SENDER' THEN ARRAY['RETURN_TO_SENDER']",
            "WHEN 'RETURN_TO_SENDER' THEN ARRAY['RETURN_TO_SENDER']
                     WHEN 'MAT_REALLOCATE' THEN ARRAY['RETURN_FROM_PROD', 'ISSUE_TO_PROD']", ],
        ['eora_guard_material_leg()',
            "IF d.doc_type NOT IN ('MAT_ISSUE', 'MAT_RETURN') THEN",
            "-- D-162: a re-allocation moves material at one work center from a running work order to an unplanned one
  IF d.doc_type = 'MAT_REALLOCATE' THEN
    IF loc.location_type IS DISTINCT FROM 'MAT_AT_PROD' OR NEW.stock_status <> 'UNRESTRICTED' OR NEW.wo_id IS NULL
       OR d.source_type IS DISTINCT FROM 'work_order'
       OR NOT ((NEW.qty_signed < 0 AND NEW.movement_code = 'RETURN_FROM_PROD' AND NEW.wo_id IS DISTINCT FROM d.source_id)
            OR (NEW.qty_signed > 0 AND NEW.movement_code = 'ISSUE_TO_PROD' AND NEW.wo_id = d.source_id)) THEN
      RAISE EXCEPTION 'a re-allocation moves material at one work center from a running work order to the unplanned work order' USING ERRCODE = '23514';
    END IF;
    SELECT wo.status, wo.routing_version_id, wo.reason_code INTO w FROM public.work_orders wo WHERE wo.tenant_id = NEW.tenant_id AND wo.id = NEW.wo_id;
    IF w.status IS NULL OR w.status NOT IN ('RELEASED', 'IN_PROGRESS') THEN
      RAISE EXCEPTION 'material is re-allocated between running work orders' USING ERRCODE = '23514';
    END IF;
    IF NEW.qty_signed > 0 AND (w.reason_code IS DISTINCT FROM 'UNPLANNED'
       OR NOT EXISTS (SELECT 1 FROM public.work_order_materials m WHERE m.tenant_id = NEW.tenant_id AND m.work_order_id = NEW.wo_id AND m.component_item_id = NEW.item_id)
       OR NOT EXISTS (SELECT 1 FROM public.routing_operations o WHERE o.tenant_id = NEW.tenant_id
                        AND o.routing_version_id = w.routing_version_id AND o.work_center_id = loc.work_center_id)) THEN
      RAISE EXCEPTION 'material is re-allocated to a material line and a work center of the unplanned work order' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
  END IF;
  IF d.doc_type NOT IN ('MAT_ISSUE', 'MAT_RETURN') THEN", ],
        ['eora_guard_work_order()',
            "IF NOT public.eora_actor_may('planning.wo.create', NEW.plant_id) THEN",
            "IF NOT (public.eora_actor_may('planning.wo.create', NEW.plant_id)
            OR (NEW.reason_code = 'UNPLANNED' AND public.eora_actor_may('production.unplanned.report', NEW.plant_id))) THEN", ],
        ['eora_guard_work_order()',
            "IF NEW.submitted_by IS DISTINCT FROM a OR NOT public.eora_actor_may('planning.wo.submit', NEW.plant_id) THEN",
            "IF NEW.submitted_by IS DISTINCT FROM a OR NOT (public.eora_actor_may('planning.wo.submit', NEW.plant_id)
            OR (NEW.reason_code = 'UNPLANNED' AND public.eora_unplanned_by_actor(NEW.tenant_id, NEW.id))) THEN", ],
        ['eora_guard_work_order()',
            "IF NEW.reason_code = 'SPK' THEN",
            "IF NEW.reason_code = 'UNPLANNED' THEN
        -- D-162: an unplanned work order is released by who reports its output; the review after posting replaces the second person
        IF NEW.released_by IS DISTINCT FROM a OR a IS DISTINCT FROM OLD.submitted_by OR NOT public.eora_unplanned_by_actor(NEW.tenant_id, NEW.id) THEN
          RAISE EXCEPTION 'an unplanned work order is released by who reports its output' USING ERRCODE = '42501';
        END IF;
      ELSIF NEW.reason_code = 'SPK' THEN", ],
        ['eora_guard_work_order()',
            "IF NOT public.eora_actor_may('production.run.post', NEW.plant_id)",
            "IF NOT (public.eora_actor_may('production.run.post', NEW.plant_id) OR public.eora_unplanned_by_actor(NEW.tenant_id, NEW.id))", ],
        ['eora_guard_work_order()',
            "IF NEW.closed_by IS DISTINCT FROM a OR NEW.closed_at IS NULL OR NOT public.eora_actor_may('planning.wo.post', NEW.plant_id) THEN",
            "IF NEW.closed_by IS DISTINCT FROM a OR NEW.closed_at IS NULL
                     OR NOT (public.eora_actor_may('planning.wo.post', NEW.plant_id)
                          -- D-162: the accepted review closes an unplanned work order, by its reviewer
                          OR (NEW.reason_code = 'UNPLANNED' AND public.eora_actor_may('production.unplanned.review', NEW.plant_id)
                              AND EXISTS (SELECT 1 FROM public.unplanned_output_reports r WHERE r.tenant_id = NEW.tenant_id AND r.work_order_id = NEW.id
                                            AND r.review_status = 'ACCEPTED' AND r.reviewed_by = a))) THEN", ],
        ['eora_guard_work_order()',
            "ELSIF NEW.status = 'CLOSED' AND OLD.status IN ('RELEASED', 'IN_PROGRESS', 'ON_HOLD', 'PRODUCTION_COMPLETE') THEN",
            "ELSIF OLD.status = 'IN_PROGRESS' AND NEW.status = 'PRODUCTION_COMPLETE' THEN
                  -- D-162: an unplanned work order stops at production complete with its report; corrections reverse its posting
                  IF NEW.reason_code IS DISTINCT FROM 'UNPLANNED' OR NOT public.eora_unplanned_by_actor(NEW.tenant_id, NEW.id) THEN
                    RAISE EXCEPTION 'an unplanned work order is completed by its report' USING ERRCODE = '42501';
                  END IF;
                  IF EXISTS (SELECT 1 FROM public.production_runs r WHERE r.tenant_id = NEW.tenant_id AND r.work_order_id = NEW.id AND r.status = 'OPEN')
                     OR EXISTS (SELECT 1 FROM public.inventory_movements m JOIN public.locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id
                                 WHERE m.tenant_id = NEW.tenant_id AND m.wo_id = NEW.id AND l.location_type = 'MAT_AT_PROD'
                                 GROUP BY m.location_id, m.item_id, m.lot_id HAVING sum(m.qty_signed) <> 0) THEN
                    RAISE EXCEPTION 'an unplanned work order is complete with no open run and no material left at production' USING ERRCODE = '23514';
                  END IF;
                ELSIF NEW.status = 'CLOSED' AND OLD.status IN ('RELEASED', 'IN_PROGRESS', 'ON_HOLD', 'PRODUCTION_COMPLETE') THEN", ],
        ['eora_guard_production_run()',
            "IF NEW.status <> 'OPEN' OR NEW.opened_by IS DISTINCT FROM a OR NOT public.eora_actor_may('production.run.post', NEW.plant_id) THEN",
            "IF NEW.status <> 'OPEN' OR NEW.opened_by IS DISTINCT FROM a
       OR NOT (public.eora_actor_may('production.run.post', NEW.plant_id) OR public.eora_unplanned_by_actor(NEW.tenant_id, NEW.work_order_id)) THEN", ],
        ['eora_guard_production_run()',
            "IF NEW.closed_by IS DISTINCT FROM a OR NOT public.eora_actor_may('production.run.post', NEW.plant_id) THEN",
            "IF NEW.closed_by IS DISTINCT FROM a
       OR NOT (public.eora_actor_may('production.run.post', NEW.plant_id) OR public.eora_unplanned_by_actor(NEW.tenant_id, NEW.work_order_id)) THEN", ],
        ['eora_guard_production_document()',
            "IF NEW.status <> 'POSTED' OR NOT public.eora_actor_may('production.posting.post', NEW.plant_id) THEN",
            "IF NEW.status <> 'POSTED' OR NOT (public.eora_actor_may('production.posting.post', NEW.plant_id)
       OR EXISTS (SELECT 1 FROM public.production_runs r WHERE r.tenant_id = NEW.tenant_id AND r.id = NEW.source_id
                    AND public.eora_unplanned_by_actor(NEW.tenant_id, r.work_order_id))) THEN", ],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$code, $action, $sensitive, $templates]) {
            DB::insert("insert into permissions (code, module, action, sensitive) values (?, 'production', ?, ?) on conflict (code) do nothing", [$code, $action, $sensitive]);
            foreach ($templates as $template) {
                DB::insert('insert into role_template_permissions (template_code, permission_code) values (?, ?) on conflict do nothing', [$template, $code]);
            }
        }
        $docTypes = self::DOC_TYPES;
        $reasons = self::REASONS;
        DB::unprepared(<<<SQL
            ALTER TABLE inventory_documents DROP CONSTRAINT inventory_documents_doc_type_check;
            ALTER TABLE inventory_documents ADD CONSTRAINT inventory_documents_doc_type_check CHECK (doc_type IN ({$docTypes}, 'MAT_REALLOCATE'));
            ALTER TABLE work_orders DROP CONSTRAINT work_orders_reason_code_check;
            ALTER TABLE work_orders ADD CONSTRAINT work_orders_reason_code_check CHECK (reason_code IN ({$reasons}, 'UNPLANNED'));
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TABLE unplanned_output_reports (
              tenant_id uuid NOT NULL REFERENCES tenants(id),
              id uuid PRIMARY KEY DEFAULT uuidv7(),
              plant_id uuid NOT NULL,
              report_no text NOT NULL CHECK (report_no ~ '^[A-Z0-9][A-Z0-9/_-]{0,39}$'),
              work_order_id uuid NOT NULL,
              work_center_id uuid NOT NULL,
              run_id uuid,
              posting_document_id uuid,
              reason_code text NOT NULL CHECK (reason_code IN ('MATERIAL_REMNANT', 'TRIAL_SAMPLE', 'URGENT_CUSTOMER', 'NG_REPLACEMENT', 'OTHER')),
              note text CHECK (length(note) BETWEEN 1 AND 500 AND note = btrim(note)),
              production_date date NOT NULL,
              review_due_date date NOT NULL,
              reported_by uuid NOT NULL,
              reported_at timestamptz NOT NULL,
              idempotency_key text NOT NULL CHECK (idempotency_key ~ '^[A-Za-z0-9._:-]{8,200}$'),
              request_hash text NOT NULL,
              review_status text NOT NULL DEFAULT 'PENDING' CHECK (review_status IN ('PENDING', 'ACCEPTED', 'CORRECTION_NEEDED')),
              reviewed_by uuid,
              reviewed_at timestamptz,
              review_note text CHECK (length(review_note) BETWEEN 1 AND 500 AND review_note = btrim(review_note)),
              created_at timestamptz NOT NULL, created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL, updated_by uuid NOT NULL, version integer NOT NULL,
              UNIQUE (tenant_id, id),
              UNIQUE (tenant_id, plant_id, report_no),
              UNIQUE (tenant_id, work_order_id),
              UNIQUE (tenant_id, idempotency_key),
              FOREIGN KEY (tenant_id, plant_id) REFERENCES plants(tenant_id, id),
              FOREIGN KEY (tenant_id, plant_id, work_order_id) REFERENCES work_orders(tenant_id, plant_id, id),
              FOREIGN KEY (tenant_id, work_center_id) REFERENCES work_centers(tenant_id, id),
              FOREIGN KEY (tenant_id, run_id) REFERENCES production_runs(tenant_id, id),
              FOREIGN KEY (tenant_id, posting_document_id) REFERENCES inventory_documents(tenant_id, id),
              CHECK (reason_code <> 'OTHER' OR length(note) >= 3),
              CHECK (review_due_date >= production_date),
              CHECK ((review_status = 'PENDING') = (reviewed_by IS NULL AND reviewed_at IS NULL)),
              CHECK (review_status <> 'CORRECTION_NEEDED' OR length(review_note) >= 3)
            );
            CREATE INDEX unplanned_output_reports_review_idx ON unplanned_output_reports (tenant_id, plant_id, review_status, review_due_date);
            ALTER TABLE unplanned_output_reports ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON unplanned_output_reports TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT ON unplanned_output_reports TO eora_app;
            GRANT UPDATE (run_id, posting_document_id, review_status, reviewed_by, reviewed_at, review_note) ON unplanned_output_reports TO eora_app;
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON unplanned_output_reports FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();

            -- the reporter's own unplanned work order, in the transaction that writes its report and until its posting is recorded: the path D-162 opens for every step
            CREATE OR REPLACE FUNCTION eora_unplanned_by_actor(t uuid, wo uuid) RETURNS boolean LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT EXISTS (SELECT 1 FROM public.unplanned_output_reports r
                              WHERE r.tenant_id = t AND r.work_order_id = wo AND r.posting_document_id IS NULL
                                AND r.reported_by = (SELECT c.actor FROM ctx_api.context() c) AND r.reported_at = pg_catalog.now()
                                AND public.eora_actor_may('production.unplanned.report', r.plant_id))
            $fn$;
            REVOKE ALL ON FUNCTION eora_unplanned_by_actor(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_unplanned_by_actor(uuid, uuid) TO eora_app;

            -- written by the reporter for a new unplanned draft of its plant; then only its run and posting (once), and its review
            CREATE OR REPLACE FUNCTION eora_guard_unplanned_report() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              a uuid := (SELECT c.actor FROM ctx_api.context() c);
              w record;
            BEGIN
              IF TG_OP = 'INSERT' THEN
                SELECT x.plant_id, x.status, x.reason_code INTO w FROM public.work_orders x WHERE x.tenant_id = NEW.tenant_id AND x.id = NEW.work_order_id;
                IF w.plant_id IS DISTINCT FROM NEW.plant_id OR w.status IS DISTINCT FROM 'DRAFT' OR w.reason_code IS DISTINCT FROM 'UNPLANNED'
                   OR NEW.reported_by IS DISTINCT FROM a OR NEW.reported_at IS DISTINCT FROM pg_catalog.now() OR NEW.review_status <> 'PENDING' OR NEW.run_id IS NOT NULL OR NEW.posting_document_id IS NOT NULL
                   OR NOT public.eora_actor_may('production.unplanned.report', NEW.plant_id) THEN
                  RAISE EXCEPTION 'unplanned output is reported by production of its plant, for a new unplanned work order' USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
              END IF;
              IF (NEW.tenant_id, NEW.plant_id, NEW.report_no, NEW.work_order_id, NEW.work_center_id, NEW.reason_code, NEW.note, NEW.production_date,
                  NEW.review_due_date, NEW.reported_by, NEW.reported_at, NEW.idempotency_key, NEW.request_hash)
                 IS DISTINCT FROM (OLD.tenant_id, OLD.plant_id, OLD.report_no, OLD.work_order_id, OLD.work_center_id, OLD.reason_code, OLD.note, OLD.production_date,
                  OLD.review_due_date, OLD.reported_by, OLD.reported_at, OLD.idempotency_key, OLD.request_hash) THEN
                RAISE EXCEPTION 'an unplanned output report keeps what was reported' USING ERRCODE = '23514';
              END IF;
              IF (NEW.run_id, NEW.posting_document_id) IS DISTINCT FROM (OLD.run_id, OLD.posting_document_id) THEN
                IF OLD.posting_document_id IS NOT NULL OR NEW.run_id IS NULL OR NEW.posting_document_id IS NULL OR a IS DISTINCT FROM OLD.reported_by
                   OR NEW.review_status <> 'PENDING'
                   OR NOT EXISTS (SELECT 1 FROM public.production_runs r JOIN public.inventory_documents d ON d.tenant_id = r.tenant_id AND d.source_id = r.id
                                   WHERE r.tenant_id = NEW.tenant_id AND r.id = NEW.run_id AND r.work_order_id = NEW.work_order_id
                                     AND d.id = NEW.posting_document_id AND d.doc_type = 'PRODUCTION_POSTING' AND d.status = 'POSTED') THEN
                  RAISE EXCEPTION 'an unplanned output report records its own run and posting once' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
              END IF;
              IF NEW.review_status IS DISTINCT FROM OLD.review_status THEN
                IF OLD.review_status <> 'PENDING' OR OLD.posting_document_id IS NULL THEN
                  RAISE EXCEPTION 'an unplanned output report is reviewed once, after it is posted' USING ERRCODE = '23514';
                END IF;
                IF NEW.reviewed_by IS DISTINCT FROM a OR NEW.reviewed_at IS NULL OR a = OLD.reported_by
                   OR NOT public.eora_actor_may('production.unplanned.review', NEW.plant_id) THEN
                  RAISE EXCEPTION 'an unplanned output report is reviewed by planning or another production leader, never its reporter' USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
              END IF;
              IF (NEW.reviewed_by, NEW.reviewed_at, NEW.review_note) IS DISTINCT FROM (OLD.reviewed_by, OLD.reviewed_at, OLD.review_note) THEN
                RAISE EXCEPTION 'a review is history' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END $fn$;
            REVOKE ALL ON FUNCTION eora_guard_unplanned_report() FROM PUBLIC;
            CREATE TRIGGER guard_unplanned_report BEFORE INSERT OR UPDATE ON unplanned_output_reports FOR EACH ROW EXECUTE FUNCTION eora_guard_unplanned_report();

            -- at commit: an unplanned work order has its report (the report itself is written with its posting in one request)
            CREATE OR REPLACE FUNCTION eora_check_wo_unplanned_report() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM public.unplanned_output_reports r WHERE r.tenant_id = NEW.tenant_id AND r.work_order_id = NEW.id) THEN
                RAISE EXCEPTION 'a work order with reason UNPLANNED is made by an unplanned output report' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END $fn$;
            REVOKE ALL ON FUNCTION eora_check_wo_unplanned_report() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_unplanned_wo_report AFTER INSERT ON work_orders DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.reason_code = 'UNPLANNED') EXECUTE FUNCTION eora_check_wo_unplanned_report();

            -- D-162 (4): an unplanned work order closes after its review — not while it waits, not before a correction reversed its
            -- posting, not while a reversal of its posting waits for its decision
            CREATE OR REPLACE FUNCTION eora_guard_unplanned_close() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF EXISTS (SELECT 1 FROM public.unplanned_output_reports r LEFT JOIN public.inventory_documents d ON d.tenant_id = r.tenant_id AND d.id = r.posting_document_id
                          WHERE r.tenant_id = NEW.tenant_id AND r.work_order_id = NEW.id
                            AND (r.review_status = 'PENDING' OR (r.review_status = 'CORRECTION_NEEDED' AND d.status = 'POSTED')))
                 OR EXISTS (SELECT 1 FROM public.inventory_documents v JOIN public.inventory_documents o ON o.tenant_id = v.tenant_id AND o.id = v.reverses_document_id
                              JOIN public.production_runs pr ON pr.tenant_id = o.tenant_id AND pr.id = o.source_id
                             WHERE v.tenant_id = NEW.tenant_id AND v.doc_type = 'REVERSAL' AND v.status = 'SUBMITTED'
                               AND o.doc_type = 'PRODUCTION_POSTING' AND pr.work_order_id = NEW.id) THEN
                RAISE EXCEPTION 'an unplanned work order closes after its review and its correction' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END $fn$;
            REVOKE ALL ON FUNCTION eora_guard_unplanned_close() FROM PUBLIC;
            CREATE TRIGGER guard_unplanned_close BEFORE UPDATE OF status ON work_orders FOR EACH ROW
              WHEN (NEW.status = 'CLOSED' AND NEW.reason_code = 'UNPLANNED') EXECUTE FUNCTION eora_guard_unplanned_close();

            -- reason UNPLANNED: never given or taken by an edit
            CREATE OR REPLACE FUNCTION eora_guard_wo_unplanned_reason() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF (OLD.reason_code = 'UNPLANNED') IS DISTINCT FROM (NEW.reason_code = 'UNPLANNED') THEN
                RAISE EXCEPTION 'an unplanned work order keeps its reason' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END $fn$;
            REVOKE ALL ON FUNCTION eora_guard_wo_unplanned_reason() FROM PUBLIC;
            CREATE TRIGGER guard_unplanned_reason BEFORE UPDATE OF reason_code ON work_orders FOR EACH ROW EXECUTE FUNCTION eora_guard_wo_unplanned_reason();

            -- a re-allocation as a whole: one location, named by the unplanned work order it serves, by that work order's reporter
            CREATE OR REPLACE FUNCTION eora_guard_material_reallocation() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.doc_type <> 'MAT_REALLOCATE' THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'UPDATE' THEN
                IF (NEW.source_type, NEW.source_id) IS DISTINCT FROM (OLD.source_type, OLD.source_id) THEN
                  RAISE EXCEPTION 'a re-allocation keeps its work order' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
              END IF;
              IF NEW.source_type IS DISTINCT FROM 'work_order' OR NOT public.eora_unplanned_by_actor(NEW.tenant_id, NEW.source_id) THEN
                RAISE EXCEPTION 'material is re-allocated by who reports the unplanned work order' USING ERRCODE = '42501';
              END IF;
              RETURN NEW;
            END $fn$;
            REVOKE ALL ON FUNCTION eora_guard_material_reallocation() FROM PUBLIC;
            CREATE TRIGGER guard_material_reallocation BEFORE INSERT OR UPDATE ON inventory_documents FOR EACH ROW EXECUTE FUNCTION eora_guard_material_reallocation();

            CREATE OR REPLACE FUNCTION eora_check_material_reallocation() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF TG_OP = 'UPDATE' AND OLD.status = 'POSTED' THEN
                RETURN NULL;
              END IF;
              IF NEW.status = 'POSTED' AND (SELECT count(DISTINCT m.location_id) FROM public.inventory_movements m
                                              WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id) <> 1 THEN
                RAISE EXCEPTION 'a re-allocation stays at one work center' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END $fn$;
            REVOKE ALL ON FUNCTION eora_check_material_reallocation() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_material_reallocation AFTER INSERT OR UPDATE ON inventory_documents DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.doc_type = 'MAT_REALLOCATE') EXECUTE FUNCTION eora_check_material_reallocation();
            SQL);
        $this->patch(false);
    }

    public function down(): void
    {
        // posted reports and re-allocations are ledger history: a rollback would leave them unexplained
        // the migration owner sees no rows under FORCE ROW LEVEL SECURITY: lift it for this check only (DDL is transactional)
        DB::unprepared('ALTER TABLE work_orders NO FORCE ROW LEVEL SECURITY');
        $made = DB::selectOne("select 1 as made from work_orders where reason_code = 'UNPLANNED' limit 1") !== null;
        DB::unprepared('ALTER TABLE work_orders FORCE ROW LEVEL SECURITY');
        if ($made) {
            throw new RuntimeException('Unplanned output reports exist; this migration cannot be rolled back without losing their history.');
        }
        $this->patch(true);
        $docTypes = self::DOC_TYPES;
        $reasons = self::REASONS;
        DB::unprepared(<<<SQL
            DROP TRIGGER check_material_reallocation ON inventory_documents;
            DROP FUNCTION eora_check_material_reallocation();
            DROP TRIGGER guard_material_reallocation ON inventory_documents;
            DROP FUNCTION eora_guard_material_reallocation();
            DROP TRIGGER guard_unplanned_close ON work_orders;
            DROP FUNCTION eora_guard_unplanned_close();
            DROP TRIGGER guard_unplanned_reason ON work_orders;
            DROP FUNCTION eora_guard_wo_unplanned_reason();
            DROP TRIGGER check_unplanned_wo_report ON work_orders;
            DROP FUNCTION eora_check_wo_unplanned_report();
            DROP TABLE unplanned_output_reports;
            DROP FUNCTION eora_guard_unplanned_report();
            DROP FUNCTION eora_unplanned_by_actor(uuid, uuid);
            ALTER TABLE work_orders DROP CONSTRAINT work_orders_reason_code_check;
            ALTER TABLE work_orders ADD CONSTRAINT work_orders_reason_code_check CHECK (reason_code IN ({$reasons})) NOT VALID;
            ALTER TABLE inventory_documents DROP CONSTRAINT inventory_documents_doc_type_check;
            ALTER TABLE inventory_documents ADD CONSTRAINT inventory_documents_doc_type_check CHECK (doc_type IN ({$docTypes})) NOT VALID;
            SQL);
        foreach (self::PERMISSIONS as [$code]) {
            DB::delete('delete from role_template_permissions where permission_code = ?', [$code]);
            try {
                DB::transaction(fn () => DB::delete('delete from permissions where code = ?', [$code]));
            } catch (QueryException $e) {
                // still held by a tenant role: the catalogue entry stays (as migration 002300)
                if ($e->getCode() !== '23503') {
                    throw $e;
                }
            }
        }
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
