<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * M5 step 9b (doc 42 §4, D-145 C-1/C-2/C-3/C-6, M5-D9, doc 16 §7, BR-REC-02/04): the reconciliation case workflow.
 *
 * REQUIRED → EXPLAINED (the production leader or planner, `recon.case.create`: resolution type, explanation, evidence as
 * text) → CLOSED (inventory control or the controller, `recon.case.approve`, never who explained) or back to REQUIRED
 * with a reason. A closed case is not reopened; a new case is opened instead. ACTUAL_MATERIAL_LOSS_CONFIRMED names a
 * POSTED stock adjustment of the plant (the two-person adjustment); an unmeasured consumption case closes only as an
 * APPROVED_EXCEPTION ("measurement impossible", BR-REC-04). The full doc 16 §7 chain stays the M7 target.
 *
 * Existing tenants receive the template permissions through `eora:tenants:sync`.
 */
return new class extends Migration
{
    /** [code, action, sensitive, templates] — doc 18 row `recon.case`: PRL C (evidence), INV / CSA A. */
    private const array PERMISSIONS = [
        ['recon.case.create', 'create', false, ['PRL', 'PPC', 'SUP']],
        ['recon.case.approve', 'approve', true, ['INV', 'CSA', 'SUP']],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$code, $action, $sensitive, $templates]) {
            DB::insert("insert into permissions (code, module, action, sensitive) values (?, 'recon', ?, ?) on conflict (code) do nothing", [$code, $action, $sensitive]);
            foreach ($templates as $template) {
                DB::insert('insert into role_template_permissions (template_code, permission_code) values (?, ?) on conflict do nothing', [$template, $code]);
            }
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_status_check;
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_status_check
              CHECK (status IN ('REQUIRED', 'EXPLAINED', 'INVESTIGATION_OPEN', 'EVIDENCE_COLLECTED', 'REVIEWED', 'APPROVED_RESOLUTION', 'CLOSED'));
            ALTER TABLE recon_cases
              ADD COLUMN resolution_type text CHECK (resolution_type IN ('MEASUREMENT_ERROR', 'UNREPORTED_OUTPUT', 'STANDARD_INCORRECT',
                'PROCESS_LOSS_EXPLAINED', 'ACTUAL_MATERIAL_LOSS_CONFIRMED', 'APPROVED_EXCEPTION')),
              ADD COLUMN explanation text CHECK (length(btrim(explanation)) BETWEEN 3 AND 2000),
              ADD COLUMN evidence text CHECK (length(btrim(evidence)) BETWEEN 1 AND 2000),
              ADD COLUMN adjustment_document_id uuid,
              ADD COLUMN explained_by uuid,
              ADD COLUMN explained_at timestamptz,
              ADD COLUMN decided_by uuid,
              ADD COLUMN decided_at timestamptz,
              ADD COLUMN reject_reason text CHECK (length(btrim(reject_reason)) BETWEEN 3 AND 500),
              ADD CONSTRAINT recon_cases_adjustment_fk FOREIGN KEY (tenant_id, adjustment_document_id) REFERENCES inventory_documents (tenant_id, id),
              ADD CONSTRAINT recon_cases_explained_check
                CHECK (status NOT IN ('EXPLAINED', 'CLOSED') OR (resolution_type IS NOT NULL AND explanation IS NOT NULL AND explained_by IS NOT NULL AND explained_at IS NOT NULL)),
              ADD CONSTRAINT recon_cases_decided_check
                CHECK (status <> 'CLOSED' OR (decided_by IS NOT NULL AND decided_at IS NOT NULL AND decided_by <> explained_by)),
              ADD CONSTRAINT recon_cases_loss_check
                CHECK ((resolution_type = 'ACTUAL_MATERIAL_LOSS_CONFIRMED') = (adjustment_document_id IS NOT NULL));
            GRANT UPDATE (status, resolution_type, explanation, evidence, adjustment_document_id, explained_by, explained_at, decided_by, decided_at, reject_reason)
              ON recon_cases TO eora_app;

            -- the workflow, as the database sees it: who moves a case, which step, and what never changes
            CREATE OR REPLACE FUNCTION eora_guard_recon_case_update() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              a uuid := (SELECT c.actor FROM ctx_api.context() c);
            BEGIN
              IF (NEW.tenant_id, NEW.plant_id, NEW.case_no, NEW.case_type, NEW.work_order_id, NEW.run_id, NEW.document_id, NEW.summary, NEW.variance_result_id)
                 IS DISTINCT FROM (OLD.tenant_id, OLD.plant_id, OLD.case_no, OLD.case_type, OLD.work_order_id, OLD.run_id, OLD.document_id, OLD.summary, OLD.variance_result_id) THEN
                RAISE EXCEPTION 'a reconciliation case keeps what it was opened for' USING ERRCODE = '23514';
              END IF;
              IF OLD.status = 'REQUIRED' AND NEW.status = 'EXPLAINED' THEN
                IF NOT public.eora_actor_may('recon.case.create', NEW.plant_id) OR NEW.explained_by IS DISTINCT FROM a THEN
                  RAISE EXCEPTION 'a case is explained by the production leader or planner, in their own name' USING ERRCODE = '42501';
                END IF;
                IF NEW.case_type = 'UNMEASURED_CONSUMPTION' AND NEW.resolution_type <> 'APPROVED_EXCEPTION' THEN
                  RAISE EXCEPTION 'an unmeasured consumption closes only as an approved exception' USING ERRCODE = '23514';
                END IF;
                IF NEW.adjustment_document_id IS NOT NULL AND NOT EXISTS (
                     SELECT 1 FROM public.inventory_documents d WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.adjustment_document_id
                        AND d.doc_type = 'STOCK_ADJUSTMENT' AND d.status = 'POSTED' AND d.plant_id = NEW.plant_id
                        AND EXISTS (SELECT 1 FROM public.inventory_movements m WHERE m.document_id = d.id AND m.movement_code = 'ADJ_MINUS')) THEN
                  RAISE EXCEPTION 'a confirmed loss names a posted minus stock adjustment of the plant' USING ERRCODE = '23514';
                END IF;
              ELSIF OLD.status = 'EXPLAINED' AND NEW.status IN ('CLOSED', 'REQUIRED') THEN
                IF NOT public.eora_actor_may('recon.case.approve', NEW.plant_id) OR a = OLD.explained_by THEN
                  RAISE EXCEPTION 'a second person decides the case, never who explained it' USING ERRCODE = '42501';
                END IF;
                IF (NEW.resolution_type, NEW.explanation, NEW.evidence, NEW.adjustment_document_id, NEW.explained_by, NEW.explained_at)
                   IS DISTINCT FROM (OLD.resolution_type, OLD.explanation, OLD.evidence, OLD.adjustment_document_id, OLD.explained_by, OLD.explained_at) THEN
                  RAISE EXCEPTION 'the decision keeps the explanation it decided' USING ERRCODE = '23514';
                END IF;
                IF NEW.status = 'CLOSED' AND NEW.decided_by IS DISTINCT FROM a THEN
                  RAISE EXCEPTION 'the decision is taken in the decider''s own name' USING ERRCODE = '42501';
                END IF;
                IF NEW.status = 'CLOSED' AND NEW.adjustment_document_id IS NOT NULL AND NOT EXISTS (
                     SELECT 1 FROM public.inventory_documents d WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.adjustment_document_id AND d.status = 'POSTED') THEN
                  RAISE EXCEPTION 'a confirmed loss closes only while its stock adjustment stands' USING ERRCODE = '23514';
                END IF;
                -- BR-REC-04: a variance or over-report closes on a FINAL work order result, or as an approved exception
                IF NEW.status = 'CLOSED' AND NEW.case_type IN ('VARIANCE_BREACH', 'OVER_REPORT') AND NEW.resolution_type <> 'APPROVED_EXCEPTION'
                   AND NOT EXISTS (SELECT 1 FROM (SELECT v.gyv_status, v.umv_status FROM public.variance_results v
                                                   WHERE v.tenant_id = NEW.tenant_id AND v.work_order_id = NEW.work_order_id AND v.scope_type = 'WORK_ORDER'
                                                   ORDER BY v.version_no DESC LIMIT 1) l WHERE 'FINAL' IN (l.gyv_status, l.umv_status)) THEN
                  RAISE EXCEPTION 'a variance case closes on a final work order result, or as an approved exception' USING ERRCODE = '23514';
                END IF;
                IF NEW.status = 'REQUIRED' AND NEW.reject_reason IS NULL THEN
                  RAISE EXCEPTION 'a case sent back carries the reason' USING ERRCODE = '23514';
                END IF;
              ELSE
                RAISE EXCEPTION 'a reconciliation case moves Required → Explained → Closed, or back to Required' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_recon_case_update() FROM PUBLIC;
            CREATE TRIGGER guard_recon_case_update BEFORE UPDATE ON recon_cases FOR EACH ROW EXECUTE FUNCTION eora_guard_recon_case_update();
            -- the open-case index of a work order counts every not closed state
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER guard_recon_case_update ON recon_cases;
            DROP FUNCTION eora_guard_recon_case_update();
            REVOKE UPDATE (status, resolution_type, explanation, evidence, adjustment_document_id, explained_by, explained_at, decided_by, decided_at, reject_reason)
              ON recon_cases FROM eora_app;
            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_loss_check, DROP CONSTRAINT recon_cases_decided_check, DROP CONSTRAINT recon_cases_explained_check,
              DROP CONSTRAINT recon_cases_adjustment_fk;
            ALTER TABLE recon_cases DROP COLUMN resolution_type, DROP COLUMN explanation, DROP COLUMN evidence, DROP COLUMN adjustment_document_id,
              DROP COLUMN explained_by, DROP COLUMN explained_at, DROP COLUMN decided_by, DROP COLUMN decided_at, DROP COLUMN reject_reason;
            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_status_check;
            -- cases moved meanwhile keep their state: the old rule holds for new rows only
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_status_check
              CHECK (status IN ('REQUIRED', 'INVESTIGATION_OPEN', 'EVIDENCE_COLLECTED', 'REVIEWED', 'APPROVED_RESOLUTION', 'CLOSED')) NOT VALID;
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
};
