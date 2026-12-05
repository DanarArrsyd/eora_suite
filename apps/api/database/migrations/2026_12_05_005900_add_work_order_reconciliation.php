<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * M5 step 9a (doc 34 §1 step 9, doc 42 §4, D-144 B-3/B-4/B-6, D-145 C-4/C-5, ADR-0005, BR-REC-01/03): reconciliation
 * per work order.
 *
 * - `recon_settings`: one row per tenant — default tolerance (GYV pieces AND %, UMV kg AND %; both of a pair or none)
 *   and the scale resolution (kg, default 0.1) behind the UMV measurement floor. Kept by `recon.settings.create` (CSA).
 * - Per item and plant: the same tolerances on `item_plan_parameters` (planners, `planning.plan_parameter.create`).
 *   Without either the strict default holds (D-061, D-075): GYV |v| ≥ 1 pc, UMV |v| above the floor.
 * - `variance_results` scope `WORK_ORDER`: the WO's postings summed, written at the WO close and on demand
 *   (`recon.result.create`, PPC / INV); FINAL only for this scope (B-6), with the breach of each indicator.
 * - A FINAL breach opens one reconciliation case `VARIANCE_BREACH` per work order while it is not closed.
 *
 * Existing tenants receive the template permissions through `eora:tenants:sync`.
 */
return new class extends Migration
{
    /** [code, action, sensitive, templates] */
    private const array PERMISSIONS = [
        ['recon.settings.create', 'create', true, ['CSA', 'SUP']],
        ['recon.result.create', 'create', false, ['PPC', 'INV', 'SUP']],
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
            CREATE TABLE recon_settings (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid NOT NULL DEFAULT uuidv7(),
              gyv_abs_pcs numeric(20, 0) CHECK (gyv_abs_pcs >= 0),
              gyv_pct numeric(7, 2) CHECK (gyv_pct >= 0),
              umv_abs_kg numeric(20, 6) CHECK (umv_abs_kg >= 0),
              umv_pct numeric(7, 2) CHECK (umv_pct >= 0),
              scale_resolution_kg numeric(12, 6) NOT NULL DEFAULT 0.1 CHECK (scale_resolution_kg > 0),
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (id),
              UNIQUE (tenant_id),
              -- a tolerance is "abs AND %" (ADR-0005): both or neither
              CHECK ((gyv_abs_pcs IS NULL) = (gyv_pct IS NULL)),
              CHECK ((umv_abs_kg IS NULL) = (umv_pct IS NULL))
            );
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON recon_settings FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            ALTER TABLE recon_settings ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON recon_settings TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT, UPDATE ON recon_settings TO eora_app;
            CREATE OR REPLACE FUNCTION eora_guard_recon_settings() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              -- tenant-wide settings: the actor holds the permission in any active assignment
              IF NOT EXISTS (
                   SELECT 1 FROM public.role_assignments ra
                     JOIN public.memberships m ON m.tenant_id = ra.tenant_id AND m.id = ra.membership_id AND m.status = 'ACTIVE'
                      AND m.user_id = (SELECT c.actor FROM ctx_api.context() c)
                     JOIN public.role_permissions rp ON rp.tenant_id = ra.tenant_id AND rp.role_id = ra.role_id AND rp.permission_code = 'recon.settings.create'
                    WHERE ra.tenant_id = NEW.tenant_id AND ra.revoked_at IS NULL AND ra.valid_from <= pg_catalog.now()
                      AND (ra.valid_until IS NULL OR ra.valid_until > pg_catalog.now())) THEN
                RAISE EXCEPTION 'reconciliation settings are kept by a controller' USING ERRCODE = '42501';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_recon_settings() FROM PUBLIC;
            CREATE TRIGGER guard_recon_settings BEFORE INSERT OR UPDATE ON recon_settings FOR EACH ROW EXECUTE FUNCTION eora_guard_recon_settings();

            ALTER TABLE item_plan_parameters
              ADD COLUMN gyv_tol_abs_pcs numeric(20, 0) CHECK (gyv_tol_abs_pcs >= 0),
              ADD COLUMN gyv_tol_pct numeric(7, 2) CHECK (gyv_tol_pct >= 0),
              ADD COLUMN umv_tol_abs_kg numeric(20, 6) CHECK (umv_tol_abs_kg >= 0),
              ADD COLUMN umv_tol_pct numeric(7, 2) CHECK (umv_tol_pct >= 0),
              ADD CONSTRAINT item_plan_parameters_gyv_tol_check CHECK ((gyv_tol_abs_pcs IS NULL) = (gyv_tol_pct IS NULL)),
              ADD CONSTRAINT item_plan_parameters_umv_tol_check CHECK ((umv_tol_abs_kg IS NULL) = (umv_tol_pct IS NULL));

            -- the WO scope: no posting, no run; FINAL and the breaches belong to it only
            ALTER TABLE variance_results DROP CONSTRAINT variance_results_scope_type_check;
            ALTER TABLE variance_results ADD CONSTRAINT variance_results_scope_type_check CHECK (scope_type IN ('POSTING', 'WORK_ORDER'));
            ALTER TABLE variance_results ALTER COLUMN document_id DROP NOT NULL, ALTER COLUMN run_id DROP NOT NULL;
            ALTER TABLE variance_results ADD COLUMN gyv_breach boolean, ADD COLUMN umv_breach boolean;
            ALTER TABLE variance_results ADD CONSTRAINT variance_results_scope_check CHECK (
              (scope_type = 'POSTING' AND document_id IS NOT NULL AND run_id IS NOT NULL AND gyv_breach IS NULL AND umv_breach IS NULL)
              OR (scope_type = 'WORK_ORDER' AND document_id IS NULL AND run_id IS NULL AND NOT over_reported));
            ALTER TABLE variance_results DROP CONSTRAINT variance_results_check4;
            ALTER TABLE variance_results ADD CONSTRAINT variance_results_final_check
              CHECK (scope_type = 'WORK_ORDER' OR (gyv_status <> 'FINAL' AND pvs_status <> 'FINAL' AND umv_status <> 'FINAL'));
            ALTER TABLE variance_results ADD CONSTRAINT variance_results_breach_check
              CHECK ((gyv_breach IS NULL OR gyv_status = 'FINAL') AND (umv_breach IS NULL OR umv_status = 'FINAL'));
            CREATE UNIQUE INDEX variance_results_wo_version_uq ON variance_results (tenant_id, work_order_id, version_no) WHERE scope_type = 'WORK_ORDER';

            CREATE OR REPLACE FUNCTION eora_guard_variance_result() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.scope_type = 'WORK_ORDER' THEN
                IF NOT EXISTS (SELECT 1 FROM public.work_orders w WHERE w.tenant_id = NEW.tenant_id AND w.id = NEW.work_order_id AND w.plant_id = NEW.plant_id) THEN
                  RAISE EXCEPTION 'a work order result belongs to a work order of its plant' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
              END IF;
              IF NOT EXISTS (
                   SELECT 1 FROM public.inventory_documents d JOIN public.production_runs r ON r.tenant_id = d.tenant_id AND r.id = d.source_id
                    WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.document_id AND d.doc_type = 'PRODUCTION_POSTING'
                      AND r.id = NEW.run_id AND r.work_order_id = NEW.work_order_id AND d.plant_id = NEW.plant_id) THEN
                RAISE EXCEPTION 'a variance result belongs to a production posting of its run and work order' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;

            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_case_type_check;
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_case_type_check CHECK (case_type IN ('UNMEASURED_CONSUMPTION', 'OVER_REPORT', 'VARIANCE_BREACH'));
            ALTER TABLE recon_cases ADD COLUMN variance_result_id uuid;
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_variance_result_fk FOREIGN KEY (tenant_id, variance_result_id) REFERENCES variance_results (tenant_id, id);
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_breach_check CHECK ((case_type = 'VARIANCE_BREACH') = (variance_result_id IS NOT NULL));
            -- one breach case per work order while it is not closed
            CREATE UNIQUE INDEX recon_cases_open_breach_uq ON recon_cases (tenant_id, work_order_id) WHERE case_type = 'VARIANCE_BREACH' AND status <> 'CLOSED';
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX recon_cases_open_breach_uq;
            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_breach_check, DROP CONSTRAINT recon_cases_variance_result_fk;
            ALTER TABLE recon_cases DROP COLUMN variance_result_id;
            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_case_type_check;
            -- breach cases opened meanwhile stay (cases are never deleted): the old rule holds for new rows only
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_case_type_check CHECK (case_type IN ('UNMEASURED_CONSUMPTION', 'OVER_REPORT')) NOT VALID;

            CREATE OR REPLACE FUNCTION eora_guard_variance_result() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NOT EXISTS (
                   SELECT 1 FROM public.inventory_documents d JOIN public.production_runs r ON r.tenant_id = d.tenant_id AND r.id = d.source_id
                    WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.document_id AND d.doc_type = 'PRODUCTION_POSTING'
                      AND r.id = NEW.run_id AND r.work_order_id = NEW.work_order_id AND d.plant_id = NEW.plant_id) THEN
                RAISE EXCEPTION 'a variance result belongs to a production posting of its run and work order' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            DROP INDEX variance_results_wo_version_uq;
            ALTER TABLE variance_results DROP CONSTRAINT variance_results_breach_check, DROP CONSTRAINT variance_results_final_check, DROP CONSTRAINT variance_results_scope_check;
            -- work order results written meanwhile stay; the posting-only rules hold for new rows
            ALTER TABLE variance_results ADD CONSTRAINT variance_results_check4
              CHECK (gyv_status <> 'FINAL' AND pvs_status <> 'FINAL' AND umv_status <> 'FINAL') NOT VALID;
            ALTER TABLE variance_results DROP COLUMN gyv_breach, DROP COLUMN umv_breach;
            ALTER TABLE variance_results DROP CONSTRAINT variance_results_scope_type_check;
            ALTER TABLE variance_results ADD CONSTRAINT variance_results_scope_type_check CHECK (scope_type IN ('POSTING')) NOT VALID;

            ALTER TABLE item_plan_parameters DROP CONSTRAINT item_plan_parameters_gyv_tol_check, DROP CONSTRAINT item_plan_parameters_umv_tol_check,
              DROP COLUMN gyv_tol_abs_pcs, DROP COLUMN gyv_tol_pct, DROP COLUMN umv_tol_abs_kg, DROP COLUMN umv_tol_pct;
            DROP TABLE recon_settings;
            DROP FUNCTION eora_guard_recon_settings();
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
