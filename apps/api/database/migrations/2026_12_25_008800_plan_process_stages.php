<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Planning per process (A22 PR-2, doc 58 §4.2, §4.4, D-173, D-174).
 *
 * - `work_order_stages.planned_qty`, `from_stock_qty`: what each process of a released work order has to make, and how much of
 *   its input comes from leftovers in a rack. Written by the release; empty on work orders released before.
 * - `work_order_materials.pieces_per_sheet`: sheets are asked for whole. The need of a line is that of its process's plan,
 *   and zero when leftovers cover the process.
 * - `work_order_needs`: everything a released work order must be issued, material lines and leftovers alike.
 * - `mrp_order_stages`: why a planned order asks for less material than its quantity would.
 */
return new class extends Migration
{
    /** [function, original text, replacement] patched in place (asserted exactly once), restored by down(). */
    private const array PATCHES = [
        ['eora_guard_work_order_material()',
            'CASE WHEN v.pairs_per_sheet IS NULL THEN pg_catalog.round(w.qty * l.gross_qty_per, 6) WHEN',
            'CASE WHEN v.pairs_per_sheet IS NULL THEN public.eora_material_need(NEW.tenant_id, NEW.stage_id, w.qty, l.gross_qty_per, l.uom_id, NEW.pieces_per_sheet, NEW.required_qty) WHEN'],
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE work_order_stages ADD COLUMN planned_qty numeric(20, 6) CHECK (planned_qty >= 0),
              ADD COLUMN from_stock_qty numeric(20, 6) NOT NULL DEFAULT 0 CHECK (from_stock_qty >= 0),
              ADD CONSTRAINT work_order_stages_from_stock_check CHECK (from_stock_qty <= coalesce(planned_qty, 0));
            ALTER TABLE work_order_materials ADD COLUMN pieces_per_sheet numeric(20, 6) CHECK (pieces_per_sheet > 0);
            ALTER TABLE work_order_materials DROP CONSTRAINT work_order_materials_required_qty_check;
            ALTER TABLE work_order_materials ADD CONSTRAINT work_order_materials_required_qty_check CHECK (required_qty >= 0);

            -- the need of a material line: whole sheets, their yield that of the BOM line, else plan × gross; a sheet without a whole
            -- yield is whole or as before
            CREATE OR REPLACE FUNCTION eora_material_need(tenant uuid, stage uuid, wo_qty numeric, gross numeric, uom uuid, pieces numeric, given numeric)
              RETURNS numeric LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT CASE WHEN pieces IS NOT NULL THEN CASE WHEN x.sheet AND pg_catalog.abs(pieces * gross - 1) <= 0.001 THEN pg_catalog.ceil(x.plan / pieces) END
                          WHEN x.sheet AND given = pg_catalog.ceil(pg_catalog.round(x.plan * gross, 6)) THEN given
                          ELSE pg_catalog.round(x.plan * gross, 6) END
                FROM (SELECT coalesce((SELECT s.planned_qty FROM public.work_order_stages s WHERE s.tenant_id = tenant AND s.id = stage), wo_qty) AS plan,
                             EXISTS (SELECT 1 FROM public.uoms u WHERE u.tenant_id = tenant AND u.id = uom AND u.code = 'SHEET') AS sheet) x
            $fn$;
            REVOKE ALL ON FUNCTION eora_material_need(uuid, uuid, numeric, numeric, uuid, numeric, numeric) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_material_need(uuid, uuid, numeric, numeric, uuid, numeric, numeric) TO eora_app;

            -- the last process makes the work order's quantity; the one before makes at least what is not taken from a rack
            CREATE OR REPLACE FUNCTION eora_check_stage_plan() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF EXISTS (SELECT 1 FROM (
                    SELECT s.stage_no, s.planned_qty, s.from_stock_qty, s.output_item_id, w.qty,
                           pg_catalog.lag(s.planned_qty) OVER (ORDER BY s.stage_no) AS before
                      FROM public.work_order_stages s JOIN public.work_orders w ON w.tenant_id = s.tenant_id AND w.id = s.work_order_id
                     WHERE s.tenant_id = NEW.tenant_id AND s.work_order_id = NEW.work_order_id) x
                   WHERE x.planned_qty IS NULL OR (x.output_item_id IS NULL AND x.planned_qty <> x.qty)
                      OR (x.stage_no = 1 AND x.from_stock_qty <> 0) OR (x.stage_no > 1 AND x.before < x.planned_qty - x.from_stock_qty)) THEN
                RAISE EXCEPTION 'the plan of the processes adds up to the work order' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_check_stage_plan() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_stage_plan AFTER INSERT ON work_order_stages DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW EXECUTE FUNCTION eora_check_stage_plan();

            -- what a released work order must be issued. `leftover`: pieces of the process before, from a rack: those its release
            -- planned with and those it put away itself, as far as its next process still has to work on them (`open_qty`, still to
            -- fetch). `required_qty` less what was issued to it net of returns is what it still needs, as for a material line
            CREATE VIEW work_order_needs WITH (security_invoker = true) AS
              SELECT m.tenant_id, m.id, m.work_order_id, m.stage_id, m.line_no, m.component_item_id AS item_id, m.uom_id, m.required_qty, false AS leftover, NULL::numeric AS open_qty
                FROM work_order_materials m
              UNION ALL
              SELECT s.tenant_id, s.id, s.work_order_id, s.id, 0, p.output_item_id, i.base_uom_id, f.net + o.qty, true, o.qty
                FROM work_order_stages s JOIN work_orders w ON w.tenant_id = s.tenant_id AND w.id = s.work_order_id
                JOIN work_order_stages p ON p.tenant_id = s.tenant_id AND p.work_order_id = s.work_order_id AND p.stage_no = s.stage_no - 1
                JOIN items i ON i.tenant_id = p.tenant_id AND i.id = p.output_item_id
                CROSS JOIN LATERAL (
                  SELECT coalesce(sum(m.qty_signed) FILTER (WHERE m.movement_code IN ('ISSUE_TO_PROD', 'RETURN_FROM_PROD')), 0) AS net,
                         coalesce(-sum(m.qty_signed) FILTER (WHERE m.movement_code = 'CONSUME'), 0) AS used, coalesce(sum(m.qty_signed), 0) AS at_line
                    FROM inventory_movements m JOIN locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id AND l.location_type = 'MAT_AT_PROD'
                   WHERE m.tenant_id = s.tenant_id AND m.wo_id = s.work_order_id AND m.item_id = p.output_item_id) f
                CROSS JOIN LATERAL (SELECT greatest(least(s.from_stock_qty - f.net, coalesce(s.planned_qty, w.qty) - f.used - f.at_line), 0) AS qty) o
               WHERE s.from_stock_qty > 0 OR f.net <> 0;
            GRANT SELECT ON work_order_needs TO eora_app;

            CREATE TABLE mrp_order_stages (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid NOT NULL DEFAULT uuidv7(),
              mrp_run_id uuid NOT NULL,
              mrp_order_id uuid NOT NULL,
              stage_no integer NOT NULL CHECK (stage_no BETWEEN 1 AND 200),
              -- what the process makes; empty on the last one, which makes the order's item
              output_item_id uuid,
              planned_qty numeric(20, 6) NOT NULL CHECK (planned_qty >= 0),
              from_stock_qty numeric(20, 6) NOT NULL CHECK (from_stock_qty BETWEEN 0 AND planned_qty),
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (id),
              UNIQUE (tenant_id, id),
              UNIQUE (tenant_id, mrp_order_id, stage_no),
              FOREIGN KEY (tenant_id, mrp_order_id, mrp_run_id) REFERENCES mrp_orders (tenant_id, id, mrp_run_id),
              FOREIGN KEY (tenant_id, output_item_id) REFERENCES items (tenant_id, id)
            );
            CREATE INDEX mrp_order_stages_run_idx ON mrp_order_stages (tenant_id, mrp_run_id);
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON mrp_order_stages FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            CREATE TRIGGER guard_mrp BEFORE INSERT ON mrp_order_stages FOR EACH ROW EXECUTE FUNCTION eora_guard_mrp();
            ALTER TABLE mrp_order_stages ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON mrp_order_stages TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT ON mrp_order_stages TO eora_app;
            SQL);
        $this->patch(false);
    }

    public function down(): void
    {
        // a process planned for another quantity than its work order cannot be described by the schema before this; the
        // migration owner sees no rows under FORCE ROW LEVEL SECURITY, so it is lifted for this check only
        $tables = ['work_order_stages', 'work_orders', 'work_order_materials'];
        foreach ($tables as $table) {
            DB::unprepared("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
        }
        $planned = DB::selectOne('select 1 as found from work_order_stages s join work_orders w on w.tenant_id = s.tenant_id and w.id = s.work_order_id
                                   where s.planned_qty <> w.qty or s.from_stock_qty <> 0 limit 1') !== null
            || DB::selectOne('select 1 as found from work_order_materials where required_qty = 0 limit 1') !== null;
        foreach ($tables as $table) {
            DB::unprepared("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        }
        if ($planned) {
            throw new RuntimeException('Processes are planned for another quantity than their work order; this migration cannot be rolled back without losing their plan.');
        }
        $this->patch(true);
        DB::unprepared(<<<'SQL'
            DROP TABLE mrp_order_stages;
            DROP VIEW work_order_needs;
            DROP TRIGGER check_stage_plan ON work_order_stages;
            DROP FUNCTION eora_check_stage_plan();
            DROP FUNCTION eora_material_need(uuid, uuid, numeric, numeric, uuid, numeric, numeric);
            ALTER TABLE work_order_materials DROP CONSTRAINT work_order_materials_required_qty_check;
            ALTER TABLE work_order_materials ADD CONSTRAINT work_order_materials_required_qty_check CHECK (required_qty > 0);
            ALTER TABLE work_order_materials DROP COLUMN pieces_per_sheet;
            ALTER TABLE work_order_stages DROP CONSTRAINT work_order_stages_from_stock_check, DROP COLUMN from_stock_qty, DROP COLUMN planned_qty;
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
