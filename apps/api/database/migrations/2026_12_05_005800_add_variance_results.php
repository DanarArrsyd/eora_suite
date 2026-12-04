<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M5 step 8 (doc 34 §1 step 8, doc 42, D-144 B-2/B-5/B-8, doc 02, ADR-0005): theoretical output and variance indicators.
 *
 * - `variance_results`: per production posting, append-only versions (never updated in place) of the theoretical output
 *   T and the three indicators GYV / PvS / UMV with their status (NOT_CALCULABLE with the missing inputs, or PROVISIONAL;
 *   FINAL arrives with the WO close of step 9), the formula, the versions used and every input (snapshot), so a result
 *   is reproducible. Written by the posting's transaction; read with `production.posting.view` through the postings.
 * - Over-report guard (BR-OUT-07, B-2): reported pieces above T need a reason; the posting goes through, is marked
 *   over-reported and opens a reconciliation case `OVER_REPORT`.
 */
return new class extends Migration
{
    /** [function, original text, replacement] patched in place (asserted), restored by down(). */
    private const array PATCHES = [
        // an over-report case belongs to a production posting of its run and work order, like an unmeasured one
        ['eora_guard_recon_case()',
            "IF NEW.case_type = 'UNMEASURED_CONSUMPTION' AND NOT EXISTS (",
            "IF NEW.case_type IN ('UNMEASURED_CONSUMPTION', 'OVER_REPORT') AND NOT EXISTS ("],
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_case_type_check;
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_case_type_check CHECK (case_type IN ('UNMEASURED_CONSUMPTION', 'OVER_REPORT'));
            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_check;
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_posting_check
              CHECK (case_type NOT IN ('UNMEASURED_CONSUMPTION', 'OVER_REPORT') OR (run_id IS NOT NULL AND document_id IS NOT NULL));

            CREATE TABLE variance_results (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid NOT NULL DEFAULT uuidv7(),
              plant_id uuid NOT NULL,
              scope_type text NOT NULL CHECK (scope_type IN ('POSTING')),
              document_id uuid NOT NULL,
              work_order_id uuid NOT NULL,
              run_id uuid NOT NULL,
              version_no integer NOT NULL CHECK (version_no > 0),
              formula_code text CHECK (formula_code IN ('SHEET_V1', 'COIL_V1')),
              profile_version_id uuid,
              -- every input of the calculation as used (quantities, units, CP / SY / NW values and versions)
              inputs jsonb NOT NULL,
              t_raw numeric(20, 6),
              t numeric(20, 0),
              accounted numeric(20, 6) NOT NULL CHECK (accounted >= 0),
              good numeric(20, 6) NOT NULL CHECK (good >= 0),
              gyv numeric(20, 0),
              gyv_pct numeric(12, 4),
              e_raw numeric(20, 6),
              e numeric(20, 0),
              pvs numeric(20, 0),
              pvs_pct numeric(12, 4),
              ckg numeric(20, 6),
              scrap_kg numeric(20, 6),
              umv numeric(20, 6),
              umv_pct numeric(12, 4),
              gyv_status text NOT NULL CHECK (gyv_status IN ('NOT_CALCULABLE', 'PROVISIONAL', 'FINAL')),
              pvs_status text NOT NULL CHECK (pvs_status IN ('NOT_CALCULABLE', 'PROVISIONAL', 'FINAL')),
              umv_status text NOT NULL CHECK (umv_status IN ('NOT_CALCULABLE', 'PROVISIONAL', 'FINAL')),
              -- per indicator, what is missing for NOT_CALCULABLE: {"gyv": [...], "pvs": [...], "umv": [...]}
              missing jsonb NOT NULL DEFAULT '{}'::jsonb,
              over_reported boolean NOT NULL DEFAULT false,
              over_report_reason text CHECK (length(btrim(over_report_reason)) BETWEEN 3 AND 500),
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (id),
              UNIQUE (tenant_id, id),
              UNIQUE (tenant_id, document_id, version_no),
              FOREIGN KEY (tenant_id, plant_id) REFERENCES plants (tenant_id, id),
              FOREIGN KEY (tenant_id, document_id) REFERENCES inventory_documents (tenant_id, id),
              FOREIGN KEY (tenant_id, work_order_id) REFERENCES work_orders (tenant_id, id),
              FOREIGN KEY (tenant_id, plant_id, run_id) REFERENCES production_runs (tenant_id, plant_id, id),
              FOREIGN KEY (tenant_id, profile_version_id) REFERENCES conversion_profile_versions (tenant_id, id),
              CHECK ((gyv_status = 'NOT_CALCULABLE') = (t IS NULL)),
              CHECK (gyv_status = 'NOT_CALCULABLE' OR (gyv IS NOT NULL AND formula_code IS NOT NULL)),
              CHECK ((pvs_status = 'NOT_CALCULABLE') = (pvs IS NULL)),
              CHECK ((umv_status = 'NOT_CALCULABLE') = (umv IS NULL)),
              -- FINAL arrives with the WO close (step 9, B-6)
              CHECK (gyv_status <> 'FINAL' AND pvs_status <> 'FINAL' AND umv_status <> 'FINAL'),
              CHECK (over_reported = (over_report_reason IS NOT NULL))
            );
            CREATE INDEX variance_results_wo_idx ON variance_results (tenant_id, work_order_id);
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON variance_results FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            ALTER TABLE variance_results ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON variance_results TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            -- append-only: a recalculation is a new version
            GRANT SELECT, INSERT ON variance_results TO eora_app;

            -- a result belongs to a production posting of its run and work order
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
            REVOKE ALL ON FUNCTION eora_guard_variance_result() FROM PUBLIC;
            CREATE TRIGGER guard_variance_result BEFORE INSERT ON variance_results FOR EACH ROW EXECUTE FUNCTION eora_guard_variance_result();
            SQL);

        $this->patch(false);
    }

    public function down(): void
    {
        $this->patch(true);
        DB::unprepared(<<<'SQL'
            DROP TABLE variance_results;
            DROP FUNCTION eora_guard_variance_result();
            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_posting_check;
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_check
              CHECK (case_type <> 'UNMEASURED_CONSUMPTION' OR (run_id IS NOT NULL AND document_id IS NOT NULL));
            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_case_type_check;
            -- over-report cases opened meanwhile stay (cases are never deleted): the old rule holds for new rows only
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_case_type_check CHECK (case_type IN ('UNMEASURED_CONSUMPTION')) NOT VALID;
            SQL);
    }

    private function patch(bool $back): void
    {
        foreach (self::PATCHES as [$function, $from, $to]) {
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
