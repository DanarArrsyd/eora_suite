<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Return to sender (A10 PR-4, doc 45 §3.5, D-152 R-6, R-7): raw material found defective goes back to who it came from.
 *
 * New document `RETURN_TO_SENDER` (`RTS-…`) with movement `RETURN_TO_SENDER`: UNRESTRICTED or BLOCKED stock of one item and
 * lot out of a raw-material location into the plant's `V_SUPPLIER`, status, lot and owner unchanged. It starts as a request
 * of the materials PIC (`materials.return_to_sender.create`) and is posted or rejected by a second person holding
 * `materials.return_to_sender.approve`. The document names who it goes to (source): the owner of a customer's lot, the
 * supplier otherwise.
 *
 * Existing tenants receive the template permissions through `eora:tenants:sync`.
 */
return new class extends Migration
{
    /** [code, action, sensitive, templates] */
    private const array PERMISSIONS = [
        ['materials.return_to_sender.view', 'view', false, ['MAT', 'INV', 'PPC', 'CSA', 'QCI', 'QCS', 'AUD', 'SUP']],
        ['materials.return_to_sender.create', 'create', false, ['MAT', 'SUP']],
        ['materials.return_to_sender.approve', 'approve', true, ['INV', 'SUP']],
    ];

    /** [function, original text, replacement] patched in place (asserted), restored by down(). */
    private const array PATCHES = [
        ['eora_check_inventory_posting()',
            "WHEN 'CUSTOMER_RETURN' THEN ARRAY['RETURN_FROM_CUSTOMER']",
            "WHEN 'CUSTOMER_RETURN' THEN ARRAY['RETURN_FROM_CUSTOMER']
                     WHEN 'RETURN_TO_SENDER' THEN ARRAY['RETURN_TO_SENDER']", ],
        ['eora_guard_inventory_document()',
            "NEW.doc_type IN ('STOCK_ADJUSTMENT', 'REVERSAL', 'WO_CLOSE_EXCEPTION', 'OPENING_BALANCE')",
            "NEW.doc_type IN ('STOCK_ADJUSTMENT', 'REVERSAL', 'WO_CLOSE_EXCEPTION', 'OPENING_BALANCE', 'RETURN_TO_SENDER')"],
    ];

    private const string DOC_TYPES = "'RM_RECEIPT', 'INCOMING_RELEASE', 'MAT_ISSUE', 'CUSTODY_ACCEPT', 'MAT_TRANSFER', 'MAT_RETURN', 'LOT_SPLIT', 'PRODUCTION_POSTING',
              'QC_DISPOSITION', 'FG_RECEIPT', 'PICK', 'SHIPMENT', 'SCRAP_DISPOSITION', 'REWORK_POSTING', 'STOCK_ADJUSTMENT', 'REVERSAL', 'WO_CLOSE_EXCEPTION', 'OPENING_BALANCE', 'CUSTOMER_RETURN'";

    private const string CODES = "'RCPT_SUPPLIER', 'INCOMING_RELEASE', 'ISSUE_TO_PROD', 'CUSTODY_ACCEPT', 'TRANSFER_LOC', 'TRANSFER_PLANT_OUT', 'TRANSFER_PLANT_IN', 'CONSUME',
              'RETURN_FROM_PROD', 'LOT_SPLIT_OUT', 'LOT_SPLIT_IN', 'OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT', 'OUTPUT_SCRAP', 'OUTPUT_OTHER', 'QC_RELEASE',
              'QC_HOLD', 'QC_REWORK', 'QC_REJECT', 'REWORK_IN', 'REWORK_OUT', 'FG_RECEIPT', 'PICK', 'SHIP', 'ADJ_PLUS', 'ADJ_MINUS', 'SCRAP_DISPOSAL', 'WO_CLOSE_SCRAP', 'OPENING_IN',
              'RETURN_FROM_CUSTOMER', 'SHIP_REPLACEMENT'";

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$code, $action, $sensitive, $templates]) {
            DB::insert("insert into permissions (code, module, action, sensitive) values (?, 'materials', ?, ?) on conflict (code) do nothing", [$code, $action, $sensitive]);
            foreach ($templates as $template) {
                DB::insert('insert into role_template_permissions (template_code, permission_code) values (?, ?) on conflict do nothing', [$template, $code]);
            }
        }
        $docTypes = self::DOC_TYPES;
        $codes = self::CODES;
        DB::unprepared(<<<SQL
            ALTER TABLE inventory_documents DROP CONSTRAINT inventory_documents_doc_type_check;
            ALTER TABLE inventory_documents ADD CONSTRAINT inventory_documents_doc_type_check CHECK (doc_type IN ({$docTypes}, 'RETURN_TO_SENDER'));
            ALTER TABLE inventory_movements DROP CONSTRAINT inventory_movements_movement_code_check;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_code_check CHECK (movement_code IN ({$codes}, 'RETURN_TO_SENDER'));
            SQL);
        DB::unprepared(<<<'SQL'
            -- who asks for and decides a return to sender, and what the request names: who it goes to and why (R-6, R-7)
            CREATE OR REPLACE FUNCTION eora_guard_return_to_sender() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.doc_type <> 'RETURN_TO_SENDER' THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'INSERT' THEN
                IF NOT public.eora_actor_may('materials.return_to_sender.create', NEW.plant_id) THEN
                  RAISE EXCEPTION 'a return to sender is asked by the materials PIC of its plant' USING ERRCODE = '42501';
                END IF;
                IF NOT coalesce(CASE NEW.source_type
                       WHEN 'customer' THEN EXISTS (SELECT 1 FROM public.customers c WHERE c.tenant_id = NEW.tenant_id AND c.id = NEW.source_id)
                       WHEN 'supplier' THEN EXISTS (SELECT 1 FROM public.suppliers s WHERE s.tenant_id = NEW.tenant_id AND s.id = NEW.source_id) END, false)
                   OR coalesce(NEW.reason_code NOT IN ('RUST', 'DENT', 'DIMENSION', 'SURFACE', 'WRONG_ITEM', 'QTY_DIFF', 'OTHER'), true)
                   OR (NEW.reason_code = 'OTHER' AND coalesce(pg_catalog.length(pg_catalog.btrim(NEW.note)), 0) < 3) THEN
                  RAISE EXCEPTION 'a return to sender names the supplier or customer it goes to and its reason' USING ERRCODE = '23514';
                END IF;
              ELSE
                IF (NEW.source_type, NEW.source_id) IS DISTINCT FROM (OLD.source_type, OLD.source_id) THEN
                  RAISE EXCEPTION 'a return to sender keeps who it goes to' USING ERRCODE = '23514';
                END IF;
                IF OLD.status = 'SUBMITTED' AND NEW.status IN ('POSTED', 'REJECTED') AND NOT public.eora_actor_may('materials.return_to_sender.approve', NEW.plant_id) THEN
                  RAISE EXCEPTION 'a return to sender is decided by an approver of its plant' USING ERRCODE = '42501';
                END IF;
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_return_to_sender() FROM PUBLIC;
            CREATE TRIGGER guard_return_to_sender BEFORE INSERT OR UPDATE ON inventory_documents FOR EACH ROW EXECUTE FUNCTION eora_guard_return_to_sender();

            -- the posted return as a whole: one item and lot in one status, out of a raw-material location into V_SUPPLIER; a
            -- customer's lot goes back to that customer only, any other to the supplier that delivered it; never goods made here
            CREATE OR REPLACE FUNCTION eora_check_return_to_sender() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF TG_OP = 'UPDATE' AND OLD.status = 'POSTED' THEN
                RETURN NULL;
              END IF;
              IF NEW.status <> 'POSTED' THEN
                RETURN NULL;
              END IF;
              IF EXISTS (SELECT 1 FROM public.inventory_movements m JOIN public.locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id
                           JOIN public.items i ON i.tenant_id = m.tenant_id AND i.id = m.item_id
                           LEFT JOIN public.lots lt ON lt.tenant_id = m.tenant_id AND lt.id = m.lot_id
                          WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND NOT coalesce(
                            m.movement_code = 'RETURN_TO_SENDER' AND m.wo_id IS NULL AND m.run_id IS NULL AND l.plant_id = NEW.plant_id
                            AND m.stock_status IN ('UNRESTRICTED', 'BLOCKED') AND i.item_type IN ('RAW', 'CONSUMABLE')
                            AND l.location_type = CASE WHEN m.qty_signed < 0 THEN 'RM_WAREHOUSE' ELSE 'V_SUPPLIER' END
                            AND CASE WHEN lt.owner_customer_id IS NULL THEN NEW.source_type = 'supplier'
                                     ELSE NEW.source_type = 'customer' AND NEW.source_id = lt.owner_customer_id END, false))
                 OR (SELECT count(DISTINCT (m.item_id, m.lot_id, m.stock_status)) FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id) <> 1
                 OR EXISTS (
                   WITH RECURSIVE line (id, parent_lot_id, origin) AS (
                     SELECT lt.id, lt.parent_lot_id, lt.origin FROM public.lots lt
                      WHERE lt.tenant_id = NEW.tenant_id AND lt.id IN (SELECT m.lot_id FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id)
                     UNION
                     SELECT p.id, p.parent_lot_id, p.origin FROM line JOIN public.lots p ON p.tenant_id = NEW.tenant_id AND p.id = line.parent_lot_id)
                   SELECT 1 FROM line WHERE line.origin = 'OUTPUT'
                      OR (NEW.source_type = 'supplier' AND EXISTS (
                            SELECT 1 FROM public.inventory_movements r JOIN public.inventory_documents rd ON rd.tenant_id = r.tenant_id AND rd.id = r.document_id
                             WHERE r.tenant_id = NEW.tenant_id AND r.lot_id = line.id AND rd.doc_type = 'RM_RECEIPT' AND rd.status = 'POSTED' AND rd.source_id IS DISTINCT FROM NEW.source_id))) THEN
                RAISE EXCEPTION 'a return to sender moves one received lot out of a raw-material location, back to its owner customer or the supplier that delivered it' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_check_return_to_sender() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_return_to_sender AFTER INSERT OR UPDATE ON inventory_documents DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.doc_type = 'RETURN_TO_SENDER') EXECUTE FUNCTION eora_check_return_to_sender();
            SQL);
        $this->patch(false);
    }

    public function down(): void
    {
        $this->patch(true);
        $docTypes = self::DOC_TYPES;
        $codes = self::CODES;
        DB::unprepared(<<<SQL
            DROP TRIGGER IF EXISTS check_return_to_sender ON inventory_documents;
            DROP FUNCTION IF EXISTS eora_check_return_to_sender();
            DROP TRIGGER IF EXISTS guard_return_to_sender ON inventory_documents;
            DROP FUNCTION IF EXISTS eora_guard_return_to_sender();
            ALTER TABLE inventory_movements DROP CONSTRAINT inventory_movements_movement_code_check;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_code_check CHECK (movement_code IN ({$codes})) NOT VALID;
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
