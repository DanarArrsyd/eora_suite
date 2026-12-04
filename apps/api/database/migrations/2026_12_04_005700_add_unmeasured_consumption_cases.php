<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * M5 step 7 (doc 34 §1 step 7, doc 42, D-144 B-1, ADR-0003 §3): consumption by difference and the reconciliation case.
 *
 * - A production posting may consume an input lot `UNMEASURED_BY_DIFFERENCE`: no quantity is measured or typed; the
 *   posting consumes everything the work order still has of that lot at the work center (nothing of it is left there)
 *   and the reason is kept as the leg's evidence.
 * - Such a posting is provisional and opens a reconciliation case `UNMEASURED_CONSUMPTION` in the same transaction
 *   (`recon_cases`, `RC-<plant>-<year>-NNNN`, doc 17 §J, states doc 16 §7). The database refuses the posting without
 *   its case. Explaining and resolving cases arrive with step 9; here a case is opened and read (`recon.case.view`).
 *
 * Existing tenants receive the template permissions through `eora:tenants:sync`.
 */
return new class extends Migration
{
    /** [code, action, sensitive, templates] — doc 18 row `recon.case` (view); explain / approve arrive with step 9. */
    private const array PERMISSIONS = [
        ['recon.case.view', 'view', false, ['CSA', 'PPC', 'MAT', 'PRL', 'QCI', 'QCS', 'INV', 'AUD', 'SUP']],
    ];

    /** [function, original text, replacement] patched in place (asserted), restored by down(). */
    private const array PATCHES = [
        // a consumption leg may be by difference: no measured quantity, the reason as evidence
        ['eora_check_production_posting()',
            "AND coalesce(m.measurement_method IN ('WEIGHED_REMAINING', 'COUNTED_REMAINING', 'WEIGHED_CONSUMED'), false)",
            "AND coalesce(m.measurement_method IN ('WEIGHED_REMAINING', 'COUNTED_REMAINING', 'WEIGHED_CONSUMED', 'UNMEASURED_BY_DIFFERENCE'), false)"],
        ['eora_check_production_posting()',
            'AND m.measured_qty IS NOT NULL AND m.measurement_evidence IS NOT NULL',
            "AND (m.measured_qty IS NOT NULL) = (m.measurement_method <> 'UNMEASURED_BY_DIFFERENCE') AND m.measurement_evidence IS NOT NULL"],
        // by difference leaves nothing of the lot for the work order at the work center (a remaining of zero)
        ['eora_check_production_posting()',
            "AND m.measurement_method IN ('WEIGHED_REMAINING', 'COUNTED_REMAINING')",
            "AND m.measurement_method IN ('WEIGHED_REMAINING', 'COUNTED_REMAINING', 'UNMEASURED_BY_DIFFERENCE')"],
        ['eora_check_production_posting()',
            'AND m.measured_qty IS DISTINCT FROM (SELECT',
            'AND coalesce(m.measured_qty, 0) IS DISTINCT FROM (SELECT'],
        // and the posting opens its case (ADR-0003 §3)
        ['eora_check_production_posting()',
            "RAISE EXCEPTION 'the remaining quantity is what the work order has left at the work center' USING ERRCODE = '23514';",
            "RAISE EXCEPTION 'the remaining quantity is what the work order has left at the work center' USING ERRCODE = '23514';
              END IF;
              IF EXISTS (SELECT 1 FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id
                          AND m.measurement_method = 'UNMEASURED_BY_DIFFERENCE')
                 AND NOT EXISTS (SELECT 1 FROM public.recon_cases c WHERE c.tenant_id = NEW.tenant_id AND c.document_id = NEW.id
                                  AND c.case_type = 'UNMEASURED_CONSUMPTION') THEN
                RAISE EXCEPTION 'consumption by difference opens a reconciliation case' USING ERRCODE = '23514';", ],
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
            CREATE TABLE recon_cases (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid NOT NULL DEFAULT uuidv7(),
              plant_id uuid NOT NULL,
              case_no text NOT NULL CHECK (case_no ~ '^RC-[A-Z0-9_-]+-[0-9]{4}-[0-9]{4,}$'),
              case_type text NOT NULL CHECK (case_type IN ('UNMEASURED_CONSUMPTION')),
              status text NOT NULL DEFAULT 'REQUIRED'
                CHECK (status IN ('REQUIRED', 'INVESTIGATION_OPEN', 'EVIDENCE_COLLECTED', 'REVIEWED', 'APPROVED_RESOLUTION', 'CLOSED')),
              work_order_id uuid NOT NULL,
              run_id uuid,
              document_id uuid,
              summary text NOT NULL CHECK (length(btrim(summary)) BETWEEN 3 AND 1000),
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (id),
              UNIQUE (tenant_id, id),
              UNIQUE (tenant_id, case_no),
              FOREIGN KEY (tenant_id, plant_id) REFERENCES plants (tenant_id, id),
              FOREIGN KEY (tenant_id, work_order_id) REFERENCES work_orders (tenant_id, id),
              FOREIGN KEY (tenant_id, plant_id, run_id) REFERENCES production_runs (tenant_id, plant_id, id),
              FOREIGN KEY (tenant_id, document_id) REFERENCES inventory_documents (tenant_id, id),
              -- an unmeasured consumption case belongs to the posting that consumed by difference, once
              CHECK (case_type <> 'UNMEASURED_CONSUMPTION' OR (run_id IS NOT NULL AND document_id IS NOT NULL))
            );
            CREATE UNIQUE INDEX recon_cases_document_uq ON recon_cases (tenant_id, case_type, document_id) WHERE document_id IS NOT NULL;
            CREATE INDEX recon_cases_wo_idx ON recon_cases (tenant_id, work_order_id);
            CREATE INDEX recon_cases_open_idx ON recon_cases (tenant_id, plant_id, created_at DESC) WHERE status <> 'CLOSED';
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON recon_cases FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            ALTER TABLE recon_cases ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON recon_cases TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            -- opened, never deleted; changes of state arrive with step 9
            GRANT SELECT, INSERT ON recon_cases TO eora_app;

            -- an unmeasured consumption case is opened as REQUIRED for a production posting of its work order and run
            CREATE OR REPLACE FUNCTION eora_guard_recon_case() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.status <> 'REQUIRED' THEN
                RAISE EXCEPTION 'a reconciliation case is opened as required' USING ERRCODE = '23514';
              END IF;
              IF NEW.case_type = 'UNMEASURED_CONSUMPTION' AND NOT EXISTS (
                   SELECT 1 FROM public.inventory_documents d JOIN public.production_runs r ON r.tenant_id = d.tenant_id AND r.id = d.source_id
                    WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.document_id AND d.doc_type = 'PRODUCTION_POSTING'
                      AND r.id = NEW.run_id AND r.work_order_id = NEW.work_order_id AND d.plant_id = NEW.plant_id) THEN
                RAISE EXCEPTION 'an unmeasured consumption case belongs to a production posting of its run and work order' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_recon_case() FROM PUBLIC;
            CREATE TRIGGER guard_recon_case BEFORE INSERT ON recon_cases FOR EACH ROW EXECUTE FUNCTION eora_guard_recon_case();
            SQL);

        $this->patch(false);
    }

    public function down(): void
    {
        $this->patch(true);
        DB::unprepared(<<<'SQL'
            DROP TABLE recon_cases;
            DROP FUNCTION eora_guard_recon_case();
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
        $patches = $back ? array_reverse(self::PATCHES) : self::PATCHES;
        foreach ($patches as [$function, $from, $to]) {
            [$find, $replace] = $back ? [$to, $from] : [$from, $to];
            $definition = (string) DB::selectOne('select pg_get_functiondef(?::regprocedure) as d', [$function])->d;
            if (substr_count($definition, $find) !== 1) {
                throw new RuntimeException("Cannot patch {$function}: the expected text is not there exactly once.");
            }
            // the definition comes from the database itself (pg_get_functiondef), changed only by the constant texts above
            DB::connection()->getPdo()->exec(str_replace($find, $replace, $definition));
        }
    }
};
