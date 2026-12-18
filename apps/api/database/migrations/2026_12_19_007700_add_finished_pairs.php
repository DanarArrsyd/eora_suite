<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A16 PR-2 (doc 53, D-164 R-3, R-6): two finished parts made together by one operation (e.g. RH and LH of a footrest nut).
 *
 * - A paired routing takes two finished items, or two semi-finished ones as before; never one of each.
 * - An MPS planned order may make a pair: it stands on the routing's own item, names the item row of the second part
 *   (`paired_mps_item_id`) and the paired routing it was planned with, and counts whole cycles.
 * - Daily Recovery plans of both parts may point to the one draft work order that makes them, for at least the planned
 *   pieces. A plan may also point to the work order Generate SPK made and released for it (D-139 G-1), which the old rule
 *   (draft work orders only) refused; that one may be smaller, capped by the material.
 */
return new class extends Migration
{
    private const string TYPES = "i.item_type = 'SEMI_FINISHED' AND p.item_type = 'SEMI_FINISHED'";

    private const string TYPES_NOW = "i.item_type IN ('SEMI_FINISHED', 'FINISHED') AND p.item_type = i.item_type";

    private const string MESSAGE = 'paired routing requires two distinct lot-controlled semi-finished PCS items';

    private const string MESSAGE_NOW = 'paired routing requires two distinct lot-controlled PCS items, both semi-finished or both finished';

    private const string LINK = "AND w.tenant_id = NEW.tenant_id AND w.plant_id = NEW.plant_id AND w.item_id = NEW.item_id
                   AND w.status = 'DRAFT' AND w.due_date = NEW.target_date
                   AND w.qty = NEW.shift_1_qty + NEW.shift_2_qty + NEW.shift_3_qty)) THEN";

    private const string LINK_NOW = "AND w.tenant_id = NEW.tenant_id AND w.plant_id = NEW.plant_id AND w.due_date = NEW.target_date
                   AND (w.item_id = NEW.item_id OR (w.routing_version_id IS NULL AND public.eora_made_together(w.tenant_id, w.plant_id, w.item_id, NEW.item_id))
                        -- a released work order makes what its own routing says
                        OR EXISTS (SELECT 1 FROM public.routing_versions v WHERE v.tenant_id = w.tenant_id AND v.id = w.routing_version_id AND v.paired_item_id = NEW.item_id))
                   AND ((w.status = 'DRAFT' AND (w.qty = NEW.shift_1_qty + NEW.shift_2_qty + NEW.shift_3_qty
                          -- a pair is made in whole cycles of the larger side
                          OR (w.qty > NEW.shift_1_qty + NEW.shift_2_qty + NEW.shift_3_qty
                              AND public.eora_made_together(w.tenant_id, w.plant_id, w.item_id, NULL))))
                     -- Generate SPK links the work order it just made and released for the plan (D-139)
                     OR (w.status = 'RELEASED' AND w.reason_code = 'SPK' AND EXISTS (SELECT 1 FROM public.spk_generated_orders g
                          WHERE g.tenant_id = w.tenant_id AND g.work_order_id = w.id AND g.generated_by = (SELECT c.actor FROM ctx_api.context() c)))))) THEN";

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE mps_planned_orders ADD COLUMN paired_mps_item_id uuid, ADD COLUMN paired_routing_version_id uuid,
              ADD CONSTRAINT mps_planned_orders_pair_check CHECK ((paired_mps_item_id IS NULL) = (paired_routing_version_id IS NULL)
                                                                  AND paired_mps_item_id IS DISTINCT FROM mps_item_id),
              ADD CONSTRAINT mps_planned_orders_paired_item_fk FOREIGN KEY (tenant_id, paired_mps_item_id, mps_version_id)
                REFERENCES mps_items (tenant_id, id, mps_version_id),
              ADD CONSTRAINT mps_planned_orders_paired_routing_fk FOREIGN KEY (tenant_id, paired_routing_version_id)
                REFERENCES routing_versions (tenant_id, id);
            COMMENT ON COLUMN mps_planned_orders.paired_mps_item_id IS 'The second part the order makes, qty pieces of each (D-164 R-6)';
            CREATE INDEX mps_planned_orders_paired_item_idx ON mps_planned_orders (tenant_id, paired_mps_item_id) WHERE paired_mps_item_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION eora_guard_mps_paired_order() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF TG_OP = 'UPDATE' AND (NEW.paired_mps_item_id, NEW.paired_routing_version_id)
                   IS DISTINCT FROM (OLD.paired_mps_item_id, OLD.paired_routing_version_id) THEN
                RAISE EXCEPTION 'a planned order keeps the pair it was calculated for' USING ERRCODE = '23514';
              END IF;
              IF NEW.paired_routing_version_id IS NOT NULL AND NOT EXISTS (
                   SELECT 1 FROM public.routing_versions v
                     JOIN public.routings r ON r.tenant_id = v.tenant_id AND r.id = v.routing_id
                     JOIN public.mps_items a ON a.tenant_id = v.tenant_id AND a.id = NEW.mps_item_id AND a.item_id = r.item_id
                     JOIN public.mps_items b ON b.tenant_id = v.tenant_id AND b.id = NEW.paired_mps_item_id AND b.item_id = v.paired_item_id
                     JOIN public.mps_versions m ON m.tenant_id = a.tenant_id AND m.id = a.mps_version_id AND m.plant_id = r.plant_id
                    WHERE v.tenant_id = NEW.tenant_id AND v.id = NEW.paired_routing_version_id AND v.status IN ('APPROVED', 'SUPERSEDED')
                      AND mod(NEW.qty, v.pairs_per_sheet) = 0) THEN
                RAISE EXCEPTION 'a paired planned order makes both parts of an approved paired routing in whole cycles' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END $fn$;
            REVOKE ALL ON FUNCTION eora_guard_mps_paired_order() FROM PUBLIC;
            CREATE TRIGGER guard_mps_paired_order BEFORE INSERT OR UPDATE ON mps_planned_orders
              FOR EACH ROW EXECUTE FUNCTION eora_guard_mps_paired_order();

            -- whether an approved paired primary routing of `main` at the plant makes `other` too (NULL: any second part)
            CREATE OR REPLACE FUNCTION eora_made_together(t uuid, plant uuid, main uuid, other uuid) RETURNS boolean LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT EXISTS (SELECT 1 FROM public.routings r JOIN public.routing_versions v ON v.tenant_id = r.tenant_id AND v.routing_id = r.id
                              WHERE r.tenant_id = t AND r.plant_id = plant AND r.item_id = main AND r.routing_kind = 'PRIMARY'
                                AND v.status IN ('APPROVED', 'SUPERSEDED') AND v.paired_item_id IS NOT NULL
                                AND (other IS NULL OR v.paired_item_id = other))
            $fn$;
            REVOKE ALL ON FUNCTION eora_made_together(uuid, uuid, uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_made_together(uuid, uuid, uuid, uuid) TO eora_app;

            ALTER TABLE daily_recovery_plans DROP CONSTRAINT daily_recovery_plans_tenant_id_work_order_id_key;
            ALTER TABLE daily_recovery_plans ADD CONSTRAINT daily_recovery_plans_work_order_item_key UNIQUE (tenant_id, work_order_id, item_id);
            SQL);
        $this->patch('eora_check_paired_routing()', [self::TYPES => self::TYPES_NOW, self::MESSAGE => self::MESSAGE_NOW]);
        $this->patch('eora_guard_daily_recovery_plan()', [self::LINK => self::LINK_NOW]);
    }

    public function down(): void
    {
        // an MPS that plans pairs, and two plans on one work order, cannot be read by the old rules: these constraints refuse the
        // rollback then (the migration role reads no tenant rows, but a constraint checks them all). A routing that already
        // pairs two finished parts stays; the old rule refuses new ones.
        DB::unprepared(<<<'SQL'
            ALTER TABLE mps_planned_orders ADD CONSTRAINT no_paired_orders_on_downgrade CHECK (paired_mps_item_id IS NULL);
            ALTER TABLE daily_recovery_plans DROP CONSTRAINT daily_recovery_plans_work_order_item_key;
            ALTER TABLE daily_recovery_plans ADD CONSTRAINT daily_recovery_plans_tenant_id_work_order_id_key UNIQUE (tenant_id, work_order_id);
            SQL);
        $this->patch('eora_guard_daily_recovery_plan()', [self::LINK_NOW => self::LINK]);
        $this->patch('eora_check_paired_routing()', [self::TYPES_NOW => self::TYPES, self::MESSAGE_NOW => self::MESSAGE]);
        DB::unprepared(<<<'SQL'
            DROP FUNCTION eora_made_together(uuid, uuid, uuid, uuid);
            DROP TRIGGER guard_mps_paired_order ON mps_planned_orders;
            DROP FUNCTION eora_guard_mps_paired_order();
            ALTER TABLE mps_planned_orders DROP COLUMN paired_mps_item_id, DROP COLUMN paired_routing_version_id;
            SQL);
    }

    /** @param  array<string, string>  $changes  original text => replacement, each there exactly once */
    private function patch(string $function, array $changes): void
    {
        $definition = (string) DB::selectOne('select pg_get_functiondef(?::regprocedure) as d', [$function])->d;
        foreach ($changes as $from => $to) {
            if (substr_count($definition, $from) !== 1) {
                throw new RuntimeException("Cannot patch {$function}: the expected text is not there exactly once.");
            }
            $definition = str_replace($from, $to, $definition);
        }
        // the definition comes from the database itself (pg_get_functiondef), changed only by the constant texts above
        DB::connection()->getPdo()->exec($definition);
    }
};
