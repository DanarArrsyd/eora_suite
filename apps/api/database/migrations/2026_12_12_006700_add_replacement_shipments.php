<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Replacement shipments (A10 PR-2, doc 45 §3.3, §3.4a, D-152): goods that replace what a customer sent back serve the
 * replacement obligation, never a schedule line.
 *
 * - `inventory_movements.replacement_obligation_id`: the obligation a pick or shipment leg serves, instead of a schedule
 *   line (never both), kept by its reversal. `stock_allocations.demand_type` gets `REPLACEMENT`.
 * - A `SHIPMENT` ships either schedule lines (`SHIP`) or obligations (`SHIP_REPLACEMENT`), never both in one document.
 * - What an obligation has allocated, staged and shipped never exceeds what it owes; its status follows what was shipped
 *   (OPEN → PARTIALLY_REPLACED → REPLACED, back on a reversal) and is set by nothing else.
 * - FG is allocated only to an open obligation with no cancellation asked; a cancellation is asked, and a return reversed,
 *   only while nothing is allocated, staged or shipped for the obligation.
 */
return new class extends Migration
{
    /** [function, original text, replacement] patched in place (asserted), restored by down(). */
    private const array PATCHES = [
        ['eora_check_inventory_posting()', "WHEN 'SHIPMENT' THEN ARRAY['SHIP']", "WHEN 'SHIPMENT' THEN ARRAY['SHIP', 'SHIP_REPLACEMENT']"],

        // allocations: a schedule line, or an open replacement obligation, of the balance's item and plant
        ['eora_guard_allocation()',
            "IF NEW.demand_type <> 'SCHEDULE_LINE' OR NEW.status",
            "IF NEW.demand_type = 'REPLACEMENT' THEN
      SELECT o.plant_id, CASE WHEN o.status IN ('OPEN', 'PARTIALLY_REPLACED') AND o.cancel_requested_by IS NULL THEN 'FIRM' ELSE 'CLOSED' END AS status, o.item_id INTO s
        FROM public.replacement_obligations o WHERE o.tenant_id = NEW.tenant_id AND o.id = NEW.demand_id;
    END IF;
    IF NEW.demand_type NOT IN ('SCHEDULE_LINE', 'REPLACEMENT') OR s.status IS NULL OR NEW.status", ],
        ['eora_guard_allocation()',
            'SELECT x.balance_id, x.demand_id, x.qty, x.status INTO p',
            'SELECT x.balance_id, x.demand_id, x.demand_type, x.qty, x.status INTO p'],
        ['eora_guard_allocation()',
            'OR p.demand_id <> NEW.demand_id OR',
            'OR p.demand_id <> NEW.demand_id OR p.demand_type <> NEW.demand_type OR'],
        ['eora_check_allocation()',
            '  IF public.eora_schedule_line_committed(NEW.tenant_id, NEW.demand_id)',
            "  IF NEW.demand_type = 'REPLACEMENT' AND public.eora_replacement_committed(NEW.tenant_id, NEW.demand_id)
     > (SELECT o.qty FROM public.replacement_obligations o WHERE o.tenant_id = NEW.tenant_id AND o.id = NEW.demand_id) THEN
    RAISE EXCEPTION 'a replacement obligation gets no more allocated, staged and shipped than it owes' USING ERRCODE = '23514';
  END IF;
  IF public.eora_schedule_line_committed(NEW.tenant_id, NEW.demand_id)", ],
        ['eora_guard_allocation_owner()',
            'IF customer IS DISTINCT FROM owner THEN',
            "IF NEW.demand_type = 'REPLACEMENT' THEN
      SELECT o.customer_id INTO customer FROM public.replacement_obligations o WHERE o.tenant_id=NEW.tenant_id AND o.id=NEW.demand_id;
    END IF;
    IF customer IS DISTINCT FROM owner THEN", ],

        // legs: the obligation is kept by a reversal, named only by picks and shipments, for its item and plant
        ['eora_guard_delivery_leg()',
            '    IF NEW.schedule_line_id IS DISTINCT FROM (SELECT m.schedule_line_id FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.id = NEW.reverses_movement_id) THEN',
            '    IF NEW.replacement_obligation_id IS DISTINCT FROM (SELECT m.replacement_obligation_id FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.id = NEW.reverses_movement_id)
       OR NEW.schedule_line_id IS DISTINCT FROM (SELECT m.schedule_line_id FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.id = NEW.reverses_movement_id) THEN', ],
        ['eora_guard_delivery_leg()',
            '    IF NEW.schedule_line_id IS NOT NULL THEN',
            '    IF NEW.schedule_line_id IS NOT NULL OR NEW.replacement_obligation_id IS NOT NULL THEN'],
        ['eora_guard_delivery_leg()',
            '  SELECT sl.plant_id, sl.status, ol.item_id INTO s FROM',
            "  IF NEW.replacement_obligation_id IS NOT NULL THEN
    SELECT o.plant_id, o.status, o.item_id, o.cancel_requested_by INTO s FROM public.replacement_obligations o WHERE o.tenant_id = NEW.tenant_id AND o.id = NEW.replacement_obligation_id;
    IF NEW.schedule_line_id IS NOT NULL OR s.plant_id IS DISTINCT FROM NEW.plant_id OR s.item_id IS DISTINCT FROM NEW.item_id THEN
      RAISE EXCEPTION 'a replacement leg names an obligation of its item and plant, and no schedule line' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
  END IF;
  SELECT sl.plant_id, sl.status, ol.item_id INTO s FROM", ],
        ['eora_guard_stock_owner()',
            '    IF owner IS NOT NULL AND NEW.schedule_line_id IS NOT NULL THEN',
            "    IF owner IS NOT NULL AND NEW.replacement_obligation_id IS NOT NULL
       AND owner IS DISTINCT FROM (SELECT o.customer_id FROM public.replacement_obligations o WHERE o.tenant_id=NEW.tenant_id AND o.id=NEW.replacement_obligation_id) THEN
      RAISE EXCEPTION 'customer-owned goods only serve their owner customer delivery' USING ERRCODE='23514';
    END IF;
    IF owner IS NOT NULL AND NEW.schedule_line_id IS NOT NULL THEN", ],

        // a pick conserves and consumes per demand, schedule line or obligation
        ['eora_check_pick()', 'GROUP BY m.schedule_line_id, m.item_id', 'GROUP BY m.schedule_line_id, m.replacement_obligation_id, m.item_id'],
        ['eora_check_pick()', 'SELECT m.schedule_line_id AS line', 'SELECT coalesce(m.schedule_line_id, m.replacement_obligation_id) AS line'],

        // a shipment: schedule lines of its customer (SHIP), or obligations of its customer (SHIP_REPLACEMENT), not both
        ['eora_check_shipment()',
            '               LEFT JOIN public.sales_order_lines ol ON ol.tenant_id = sl.tenant_id AND ol.id = sl.so_line_id
',
            '               LEFT JOIN public.sales_order_lines ol ON ol.tenant_id = sl.tenant_id AND ol.id = sl.so_line_id
               LEFT JOIN public.replacement_obligations ro ON ro.tenant_id = m.tenant_id AND ro.id = m.replacement_obligation_id
', ],
        ['eora_check_shipment()',
            "m.movement_code = 'SHIP' AND m.stock_status",
            "m.movement_code = (CASE WHEN m.replacement_obligation_id IS NULL THEN 'SHIP' ELSE 'SHIP_REPLACEMENT' END) AND m.stock_status"],
        ['eora_check_shipment()', 'AND ol.customer_id = NEW.source_id', 'AND coalesce(ol.customer_id, ro.customer_id) = NEW.source_id'],
        ['eora_check_shipment()',
            'GROUP BY m.schedule_line_id, m.item_id, m.lot_id HAVING sum(m.qty_signed) <> 0)',
            'GROUP BY m.schedule_line_id, m.replacement_obligation_id, m.item_id, m.lot_id HAVING sum(m.qty_signed) <> 0)
     OR (SELECT count(DISTINCT m.movement_code) FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id) > 1', ],

        // the obligation: OPEN / PARTIALLY_REPLACED / REPLACED follow what was shipped, nothing else sets them
        ['eora_guard_replacement_obligation()',
            "  IF OLD.status IN ('REPLACED', 'CANCELLED', 'VOIDED') THEN",
            "  IF NEW.status IS DISTINCT FROM OLD.status AND NEW.status IN ('OPEN', 'PARTIALLY_REPLACED', 'REPLACED') THEN
    IF OLD.status IN ('CANCELLED', 'VOIDED') OR NEW.status <> public.eora_replacement_status(NEW.tenant_id, NEW.id)
       OR (NEW.need_date, NEW.cancel_reason, NEW.cancel_requested_by, NEW.cancel_requested_at, NEW.cancel_decided_by, NEW.cancel_decided_at)
          IS DISTINCT FROM (OLD.need_date, OLD.cancel_reason, OLD.cancel_requested_by, OLD.cancel_requested_at, OLD.cancel_decided_by, OLD.cancel_decided_at) THEN
      RAISE EXCEPTION 'an obligation is replaced only by its replacement shipments' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
  END IF;
  IF public.eora_replacement_committed(NEW.tenant_id, NEW.id) > 0
     AND (NEW.status IN ('CANCELLED', 'VOIDED') OR (NEW.cancel_requested_by IS NOT NULL AND OLD.cancel_requested_by IS NULL)) THEN
    RAISE EXCEPTION 'an obligation with goods allocated, staged or shipped for it is not cancelled or voided' USING ERRCODE = '23514';
  END IF;
  IF OLD.status IN ('REPLACED', 'CANCELLED', 'VOIDED') THEN", ],
        ['eora_guard_replacement_obligation()',
            "  -- replacement shipments arrive with A10 PR-2; until then nothing replaces an obligation
  IF NEW.status IN ('PARTIALLY_REPLACED', 'REPLACED') THEN
    RAISE EXCEPTION 'an obligation is replaced only by its replacement shipments' USING ERRCODE = '23514';
  END IF;",
            "  IF OLD.status <> 'OPEN' THEN
    RAISE EXCEPTION 'only an open obligation, with nothing replaced yet, changes' USING ERRCODE = '23514';
  END IF;", ],
        ['eora_guard_customer_return_document()',
            "AND o.status NOT IN ('OPEN', 'CANCELLED')) THEN",
            "AND (o.status NOT IN ('OPEN', 'CANCELLED') OR public.eora_replacement_committed(o.tenant_id, o.id) > 0)) THEN"],
    ];

    private const string CODES = "'RCPT_SUPPLIER', 'INCOMING_RELEASE', 'ISSUE_TO_PROD', 'CUSTODY_ACCEPT', 'TRANSFER_LOC', 'TRANSFER_PLANT_OUT', 'TRANSFER_PLANT_IN', 'CONSUME',
              'RETURN_FROM_PROD', 'LOT_SPLIT_OUT', 'LOT_SPLIT_IN', 'OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT', 'OUTPUT_SCRAP', 'OUTPUT_OTHER', 'QC_RELEASE',
              'QC_HOLD', 'QC_REWORK', 'QC_REJECT', 'REWORK_IN', 'REWORK_OUT', 'FG_RECEIPT', 'PICK', 'SHIP', 'ADJ_PLUS', 'ADJ_MINUS', 'SCRAP_DISPOSAL', 'WO_CLOSE_SCRAP', 'OPENING_IN',
              'RETURN_FROM_CUSTOMER'";

    public function up(): void
    {
        $codes = self::CODES;
        DB::unprepared(<<<SQL
            ALTER TABLE inventory_movements DROP CONSTRAINT inventory_movements_movement_code_check;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_code_check CHECK (movement_code IN ({$codes}, 'SHIP_REPLACEMENT'));
            SQL);
        DB::unprepared(<<<'SQL'
            ALTER TABLE stock_allocations DROP CONSTRAINT stock_allocations_demand_type_check;
            ALTER TABLE stock_allocations ADD CONSTRAINT stock_allocations_demand_type_check CHECK (demand_type IN ('WO', 'SCHEDULE_LINE', 'REPLACEMENT'));
            ALTER TABLE inventory_movements ADD COLUMN replacement_obligation_id uuid;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_replacement_obligation_fk
              FOREIGN KEY (tenant_id, replacement_obligation_id) REFERENCES replacement_obligations (tenant_id, id);
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_one_demand_check CHECK (schedule_line_id IS NULL OR replacement_obligation_id IS NULL);
            CREATE INDEX inventory_movements_replacement_obligation_idx ON inventory_movements (tenant_id, replacement_obligation_id) WHERE replacement_obligation_id IS NOT NULL;

            -- what an obligation has already: ACTIVE allocations, goods at staging and goods shipped (as a schedule line's)
            CREATE OR REPLACE FUNCTION eora_replacement_committed(t uuid, obligation uuid) RETURNS numeric LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT coalesce((SELECT sum(x.qty) FROM public.stock_allocations x WHERE x.tenant_id = t AND x.demand_type = 'REPLACEMENT' AND x.demand_id = obligation AND x.status = 'ACTIVE'), 0)
                   + coalesce((SELECT sum(m.qty_signed) FROM public.inventory_movements m JOIN public.locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id
                                WHERE m.tenant_id = t AND m.replacement_obligation_id = obligation AND l.location_type IN ('STAGING', 'V_CUSTOMER')), 0)
            $fn$;
            REVOKE ALL ON FUNCTION eora_replacement_committed(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_replacement_committed(uuid, uuid) TO eora_app;

            -- the status that follows from what was shipped for the obligation (net of reversals)
            CREATE OR REPLACE FUNCTION eora_replacement_status(t uuid, obligation uuid) RETURNS text LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT CASE WHEN x.shipped >= o.qty THEN 'REPLACED' WHEN x.shipped > 0 THEN 'PARTIALLY_REPLACED' ELSE 'OPEN' END
                FROM public.replacement_obligations o CROSS JOIN LATERAL (
                  SELECT coalesce(sum(m.qty_signed), 0) AS shipped FROM public.inventory_movements m JOIN public.locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id
                   WHERE m.tenant_id = o.tenant_id AND m.replacement_obligation_id = o.id AND l.location_type = 'V_CUSTOMER') x
               WHERE o.tenant_id = t AND o.id = obligation
            $fn$;
            REVOKE ALL ON FUNCTION eora_replacement_status(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_replacement_status(uuid, uuid) TO eora_app;

            -- an obligation gets no more than it owes; goods enter staging only for an open one; it takes from staging no more
            -- than was picked for it
            CREATE OR REPLACE FUNCTION eora_check_replacement_staged() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              staging boolean := EXISTS (SELECT 1 FROM public.locations l WHERE l.tenant_id = NEW.tenant_id AND l.id = NEW.location_id AND l.location_type = 'STAGING');
              o record;
            BEGIN
              SELECT x.qty, x.status, x.cancel_requested_by INTO o FROM public.replacement_obligations x WHERE x.tenant_id = NEW.tenant_id AND x.id = NEW.replacement_obligation_id;
              IF public.eora_replacement_committed(NEW.tenant_id, NEW.replacement_obligation_id) > o.qty THEN
                RAISE EXCEPTION 'a replacement obligation gets no more allocated, staged and shipped than it owes' USING ERRCODE = '23514';
              END IF;
              IF staging AND NEW.qty_signed > 0 AND (o.status IN ('CANCELLED', 'VOIDED') OR o.cancel_requested_by IS NOT NULL) THEN
                RAISE EXCEPTION 'goods are staged for an open replacement obligation' USING ERRCODE = '23514';
              END IF;
              IF staging AND (SELECT sum(m.qty_signed) FROM public.inventory_movements m
                               WHERE m.tenant_id = NEW.tenant_id AND m.replacement_obligation_id = NEW.replacement_obligation_id AND m.location_id = NEW.location_id
                                 AND m.item_id = NEW.item_id AND m.lot_id IS NOT DISTINCT FROM NEW.lot_id) < 0 THEN
                RAISE EXCEPTION 'a replacement obligation takes from staging no more than was picked for it' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_check_replacement_staged() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_replacement_staged AFTER INSERT ON inventory_movements DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.replacement_obligation_id IS NOT NULL) EXECUTE FUNCTION eora_check_replacement_staged();

            -- the obligation's status follows its replacement shipments and their reversals
            CREATE OR REPLACE FUNCTION eora_follow_replaced() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              target text := public.eora_replacement_status(NEW.tenant_id, NEW.replacement_obligation_id);
            BEGIN
              IF EXISTS (SELECT 1 FROM public.locations l WHERE l.tenant_id = NEW.tenant_id AND l.id = NEW.location_id AND l.location_type = 'V_CUSTOMER') THEN
                UPDATE public.replacement_obligations SET status = target WHERE tenant_id = NEW.tenant_id AND id = NEW.replacement_obligation_id AND status <> target;
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_follow_replaced() FROM PUBLIC;
            CREATE TRIGGER follow_replaced AFTER INSERT ON inventory_movements FOR EACH ROW WHEN (NEW.replacement_obligation_id IS NOT NULL) EXECUTE FUNCTION eora_follow_replaced();
            SQL);

        $this->patch(false);
    }

    public function down(): void
    {
        $this->patch(true);
        $codes = self::CODES;
        DB::unprepared(<<<SQL
            DROP TRIGGER IF EXISTS follow_replaced ON inventory_movements;
            DROP TRIGGER IF EXISTS check_replacement_staged ON inventory_movements;
            DROP FUNCTION IF EXISTS eora_follow_replaced();
            DROP FUNCTION IF EXISTS eora_check_replacement_staged();
            DROP FUNCTION IF EXISTS eora_replacement_status(uuid, uuid);
            DROP FUNCTION IF EXISTS eora_replacement_committed(uuid, uuid);
            ALTER TABLE inventory_movements DROP COLUMN replacement_obligation_id;
            ALTER TABLE stock_allocations DROP CONSTRAINT stock_allocations_demand_type_check;
            ALTER TABLE stock_allocations ADD CONSTRAINT stock_allocations_demand_type_check CHECK (demand_type IN ('WO', 'SCHEDULE_LINE')) NOT VALID;
            ALTER TABLE inventory_movements DROP CONSTRAINT inventory_movements_movement_code_check;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_code_check CHECK (movement_code IN ({$codes})) NOT VALID;
            SQL);
    }

    private function patch(bool $back): void
    {
        foreach ($back ? array_reverse(self::PATCHES) : self::PATCHES as [$function, $from, $to]) {
            [$find, $replace] = $back ? [$to, $from] : [$from, $to];
            $definition = (string) DB::selectOne('select pg_get_functiondef(?::regprocedure) as d', [$function])->d;
            if (substr_count($definition, $find) !== 1) {
                throw new RuntimeException("Cannot patch {$function}: the expected text is not there exactly once: ".substr($find, 0, 80));
            }
            // the definition comes from the database itself (pg_get_functiondef), changed only by the constant texts above
            DB::connection()->getPdo()->exec(str_replace($find, $replace, $definition));
        }
    }
};
