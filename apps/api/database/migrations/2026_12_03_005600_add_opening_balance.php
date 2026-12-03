<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Opening balance (doc 41, D-143): stock that is on the floor when a plant goes live.
 *
 * - New document `OPENING_BALANCE` with movement `OPENING_IN`: out of the plant's virtual `V_OPENING`, into a stock
 *   location (raw-material or FG warehouse), one item and lot per line. A lot-controlled line gets a new lot of origin
 *   `OPENING` (owner Company or an active customer, like a receipt).
 * - A request decided by a second person (D-060): inventory control asks (`inventory.opening.create`), the controller
 *   approves or rejects (`inventory.opening.approve`, never who asked). Stock moves only on approval.
 *
 * Existing tenants receive the template permissions through `eora:tenants:sync`.
 */
return new class extends Migration
{
    /** [code, action, sensitive, templates] */
    private const array PERMISSIONS = [
        ['inventory.opening.view', 'view', false, ['INV', 'CSA', 'AUD', 'SUP']],
        ['inventory.opening.create', 'create', true, ['INV', 'SUP']],
        ['inventory.opening.approve', 'approve', true, ['CSA', 'SUP']],
    ];

    /** [function, original text, replacement] patched in place (asserted), restored by down(). */
    private const array PATCHES = [
        // the opening balance posts its own movement code
        ['eora_check_inventory_posting()',
            "WHEN 'WO_CLOSE_EXCEPTION' THEN ARRAY['WO_CLOSE_SCRAP']",
            "WHEN 'WO_CLOSE_EXCEPTION' THEN ARRAY['WO_CLOSE_SCRAP']
                     WHEN 'OPENING_BALANCE' THEN ARRAY['OPENING_IN']", ],
        // it starts as a request, decided by a second person
        ['eora_guard_inventory_document()',
            "approved boolean := NEW.doc_type IN ('STOCK_ADJUSTMENT', 'REVERSAL', 'WO_CLOSE_EXCEPTION')",
            "approved boolean := NEW.doc_type IN ('STOCK_ADJUSTMENT', 'REVERSAL', 'WO_CLOSE_EXCEPTION', 'OPENING_BALANCE')"],
        // an opening lot names its owner customer like a received lot
        ['eora_guard_lot_owner()',
            "IF NEW.origin='RECEIPT' AND NEW.owner_customer_id IS NOT NULL",
            "IF NEW.origin IN ('RECEIPT', 'OPENING') AND NEW.owner_customer_id IS NOT NULL"],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$code, $action, $sensitive, $templates]) {
            DB::insert("insert into permissions (code, module, action, sensitive) values (?, 'inventory', ?, ?) on conflict (code) do nothing", [$code, $action, $sensitive]);
            foreach ($templates as $template) {
                DB::insert('insert into role_template_permissions (template_code, permission_code) values (?, ?) on conflict do nothing', [$template, $code]);
            }
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE inventory_documents DROP CONSTRAINT inventory_documents_doc_type_check;
            ALTER TABLE inventory_documents ADD CONSTRAINT inventory_documents_doc_type_check CHECK (doc_type IN ('RM_RECEIPT', 'INCOMING_RELEASE', 'MAT_ISSUE',
              'CUSTODY_ACCEPT', 'MAT_TRANSFER', 'MAT_RETURN', 'LOT_SPLIT', 'PRODUCTION_POSTING', 'QC_DISPOSITION', 'FG_RECEIPT', 'PICK', 'SHIPMENT',
              'SCRAP_DISPOSITION', 'REWORK_POSTING', 'STOCK_ADJUSTMENT', 'REVERSAL', 'WO_CLOSE_EXCEPTION', 'OPENING_BALANCE'));
            ALTER TABLE inventory_movements DROP CONSTRAINT inventory_movements_movement_code_check;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_code_check CHECK (movement_code IN ('RCPT_SUPPLIER', 'INCOMING_RELEASE',
              'ISSUE_TO_PROD', 'CUSTODY_ACCEPT', 'TRANSFER_LOC', 'TRANSFER_PLANT_OUT', 'TRANSFER_PLANT_IN', 'CONSUME', 'RETURN_FROM_PROD', 'LOT_SPLIT_OUT',
              'LOT_SPLIT_IN', 'OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT', 'OUTPUT_SCRAP', 'OUTPUT_OTHER', 'QC_RELEASE', 'QC_HOLD', 'QC_REWORK',
              'QC_REJECT', 'REWORK_IN', 'REWORK_OUT', 'FG_RECEIPT', 'PICK', 'SHIP', 'ADJ_PLUS', 'ADJ_MINUS', 'SCRAP_DISPOSAL', 'WO_CLOSE_SCRAP', 'OPENING_IN'));
            ALTER TABLE lots DROP CONSTRAINT lots_origin_check;
            ALTER TABLE lots ADD CONSTRAINT lots_origin_check CHECK (origin IN ('RECEIPT', 'OUTPUT', 'SPLIT', 'OPENING'));
            -- an opening balance keeps up to 500 lines (and their legs) in its request, and its reversal copies those 1,000 legs:
            -- 1 MiB for both, 64 KiB for any other request
            ALTER TABLE inventory_documents DROP CONSTRAINT inventory_documents_request_check;
            ALTER TABLE inventory_documents ADD CONSTRAINT inventory_documents_request_check CHECK (request IS NULL OR (jsonb_typeof(request) = 'object'
              AND pg_column_size(request) <= CASE WHEN doc_type IN ('OPENING_BALANCE', 'REVERSAL') THEN 1048576 ELSE 65536 END));

            -- who asks for and decides an opening balance: inventory control asks, the controller decides
            CREATE OR REPLACE FUNCTION eora_guard_opening_balance() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.doc_type <> 'OPENING_BALANCE' THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'INSERT' THEN
                IF NOT public.eora_actor_may('inventory.opening.create', NEW.plant_id) THEN
                  RAISE EXCEPTION 'an opening balance is asked by inventory control of its plant' USING ERRCODE = '42501';
                END IF;
              ELSIF OLD.status = 'SUBMITTED' AND NEW.status IN ('POSTED', 'REJECTED')
                    AND NOT public.eora_actor_may('inventory.opening.approve', NEW.plant_id) THEN
                RAISE EXCEPTION 'an opening balance is decided by an approver of its plant' USING ERRCODE = '42501';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_opening_balance() FROM PUBLIC;
            CREATE TRIGGER guard_opening_balance BEFORE INSERT OR UPDATE ON inventory_documents FOR EACH ROW EXECUTE FUNCTION eora_guard_opening_balance();

            -- the posted opening balance as a whole: every leg OPENING_IN, out of the plant's V_OPENING, into a raw-material or
            -- FG warehouse location of the plant with no work order; a lot it moves was created for it (origin OPENING)
            CREATE OR REPLACE FUNCTION eora_check_opening_balance() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF TG_OP = 'UPDATE' AND OLD.status = 'POSTED' THEN
                RETURN NULL;
              END IF;
              IF NEW.status <> 'POSTED' THEN
                RETURN NULL;
              END IF;
              IF EXISTS (SELECT 1 FROM public.inventory_movements m JOIN public.locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id
                          LEFT JOIN public.lots lt ON lt.tenant_id = m.tenant_id AND lt.id = m.lot_id
                          WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND NOT coalesce(
                            m.movement_code = 'OPENING_IN' AND m.wo_id IS NULL AND m.run_id IS NULL AND l.plant_id = NEW.plant_id
                            AND (m.lot_id IS NULL OR lt.origin = 'OPENING')
                            AND CASE WHEN m.qty_signed < 0 THEN l.location_type = 'V_OPENING'
                                     ELSE l.location_type IN ('RM_WAREHOUSE', 'FG_WAREHOUSE') END, false)) THEN
                RAISE EXCEPTION 'an opening balance moves stock from the opening location into a warehouse location' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_check_opening_balance() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_opening_balance AFTER INSERT OR UPDATE ON inventory_documents DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.doc_type = 'OPENING_BALANCE') EXECUTE FUNCTION eora_check_opening_balance();
            SQL);

        $this->patch(false);
    }

    public function down(): void
    {
        $this->patch(true);
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS check_opening_balance ON inventory_documents;
            DROP FUNCTION IF EXISTS eora_check_opening_balance();
            DROP TRIGGER IF EXISTS guard_opening_balance ON inventory_documents;
            DROP FUNCTION IF EXISTS eora_guard_opening_balance();
            ALTER TABLE inventory_documents DROP CONSTRAINT inventory_documents_request_check;
            ALTER TABLE inventory_documents ADD CONSTRAINT inventory_documents_request_check CHECK (request IS NULL OR (jsonb_typeof(request) = 'object'
              AND pg_column_size(request) <= 65536)) NOT VALID; -- opening balances written meanwhile keep their request
            ALTER TABLE lots DROP CONSTRAINT lots_origin_check;
            ALTER TABLE lots ADD CONSTRAINT lots_origin_check CHECK (origin IN ('RECEIPT', 'OUTPUT', 'SPLIT')) NOT VALID; -- lots created meanwhile keep their origin
            ALTER TABLE inventory_movements DROP CONSTRAINT inventory_movements_movement_code_check;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_code_check CHECK (movement_code IN ('RCPT_SUPPLIER', 'INCOMING_RELEASE',
              'ISSUE_TO_PROD', 'CUSTODY_ACCEPT', 'TRANSFER_LOC', 'TRANSFER_PLANT_OUT', 'TRANSFER_PLANT_IN', 'CONSUME', 'RETURN_FROM_PROD', 'LOT_SPLIT_OUT',
              'LOT_SPLIT_IN', 'OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT', 'OUTPUT_SCRAP', 'OUTPUT_OTHER', 'QC_RELEASE', 'QC_HOLD', 'QC_REWORK',
              'QC_REJECT', 'REWORK_IN', 'REWORK_OUT', 'FG_RECEIPT', 'PICK', 'SHIP', 'ADJ_PLUS', 'ADJ_MINUS', 'SCRAP_DISPOSAL', 'WO_CLOSE_SCRAP')) NOT VALID;
            ALTER TABLE inventory_documents DROP CONSTRAINT inventory_documents_doc_type_check;
            ALTER TABLE inventory_documents ADD CONSTRAINT inventory_documents_doc_type_check CHECK (doc_type IN ('RM_RECEIPT', 'INCOMING_RELEASE', 'MAT_ISSUE',
              'CUSTODY_ACCEPT', 'MAT_TRANSFER', 'MAT_RETURN', 'LOT_SPLIT', 'PRODUCTION_POSTING', 'QC_DISPOSITION', 'FG_RECEIPT', 'PICK', 'SHIPMENT',
              'SCRAP_DISPOSITION', 'REWORK_POSTING', 'STOCK_ADJUSTMENT', 'REVERSAL', 'WO_CLOSE_EXCEPTION')) NOT VALID;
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
