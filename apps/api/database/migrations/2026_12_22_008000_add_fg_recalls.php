<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Pull FG back to repair (A17 PR-2, doc 54 W-11, D-165).
 *
 * New document `FG_RECALL` (`FRC-…`) with movement `FG_RECALL`: UNRESTRICTED finished goods of one item and lot out of an
 * FG warehouse location into the repair area as REWORK, lot and owner unchanged. It starts as a request of an inspector
 * (`quality.fg_recall.create`) with a reason and is posted or rejected by a second person holding
 * `quality.fg_recall.approve`. The request reserves nothing; what is allocated never leaves (checked with the balance
 * locked when it is posted). From there the goods follow a rework order (W-4).
 *
 * Existing tenants receive the template permissions through `eora:tenants:sync`.
 */
return new class extends Migration
{
    /** [code, action, sensitive, templates]; SUP by trigger (D-126), and here when a rollback left the permission */
    private const array PERMISSIONS = [
        ['quality.fg_recall.view', 'view', false, ['QCI', 'QCS', 'RPR', 'FGW', 'DLV', 'PRL', 'PPC', 'INV', 'CSA', 'AUD', 'SUP']],
        ['quality.fg_recall.create', 'create', false, ['QCI', 'QCS', 'SUP']],
        ['quality.fg_recall.approve', 'approve', true, ['QCS', 'SUP']],
    ];

    /** [function, original text, replacement] patched in place (asserted), restored by down(). */
    private const array PATCHES = [
        ['eora_check_inventory_posting()',
            "WHEN 'RETURN_TO_SENDER' THEN ARRAY['RETURN_TO_SENDER']",
            "WHEN 'RETURN_TO_SENDER' THEN ARRAY['RETURN_TO_SENDER']
                     WHEN 'FG_RECALL' THEN ARRAY['FG_RECALL']", ],
        ['eora_guard_inventory_document()',
            "'OPENING_BALANCE', 'RETURN_TO_SENDER')",
            "'OPENING_BALANCE', 'RETURN_TO_SENDER', 'FG_RECALL')"],
    ];

    private const string DOC_TYPES = "'RM_RECEIPT', 'INCOMING_RELEASE', 'MAT_ISSUE', 'CUSTODY_ACCEPT', 'MAT_TRANSFER', 'MAT_RETURN', 'LOT_SPLIT', 'PRODUCTION_POSTING',
              'QC_DISPOSITION', 'FG_RECEIPT', 'PICK', 'SHIPMENT', 'SCRAP_DISPOSITION', 'REWORK_POSTING', 'STOCK_ADJUSTMENT', 'REVERSAL', 'WO_CLOSE_EXCEPTION', 'OPENING_BALANCE',
              'CUSTOMER_RETURN', 'RETURN_TO_SENDER', 'MAT_REALLOCATE'";

    private const string CODES = "'RCPT_SUPPLIER', 'INCOMING_RELEASE', 'ISSUE_TO_PROD', 'CUSTODY_ACCEPT', 'TRANSFER_LOC', 'TRANSFER_PLANT_OUT', 'TRANSFER_PLANT_IN', 'CONSUME',
              'RETURN_FROM_PROD', 'LOT_SPLIT_OUT', 'LOT_SPLIT_IN', 'OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT', 'OUTPUT_SCRAP', 'OUTPUT_OTHER', 'QC_RELEASE',
              'QC_HOLD', 'QC_REWORK', 'QC_REJECT', 'REWORK_IN', 'REWORK_OUT', 'FG_RECEIPT', 'PICK', 'SHIP', 'ADJ_PLUS', 'ADJ_MINUS', 'SCRAP_DISPOSAL', 'WO_CLOSE_SCRAP', 'OPENING_IN',
              'RETURN_FROM_CUSTOMER', 'SHIP_REPLACEMENT', 'RETURN_TO_SENDER'";

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$code, $action, $sensitive, $templates]) {
            DB::insert("insert into permissions (code, module, action, sensitive) values (?, 'quality', ?, ?) on conflict (code) do nothing", [$code, $action, $sensitive]);
            foreach ($templates as $template) {
                DB::insert('insert into role_template_permissions (template_code, permission_code) values (?, ?) on conflict do nothing', [$template, $code]);
            }
        }
        $docTypes = self::DOC_TYPES;
        $codes = self::CODES;
        DB::unprepared(<<<SQL
            ALTER TABLE inventory_documents DROP CONSTRAINT inventory_documents_doc_type_check;
            ALTER TABLE inventory_documents ADD CONSTRAINT inventory_documents_doc_type_check CHECK (doc_type IN ({$docTypes}, 'FG_RECALL'));
            ALTER TABLE inventory_movements DROP CONSTRAINT inventory_movements_movement_code_check;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_code_check CHECK (movement_code IN ({$codes}, 'FG_RECALL'));
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION eora_guard_fg_recall() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF TG_OP = 'INSERT' THEN
                IF NOT public.eora_actor_may('quality.fg_recall.create', NEW.plant_id) THEN
                  RAISE EXCEPTION 'pulling FG back to repair is asked by quality of its plant' USING ERRCODE = '42501';
                END IF;
                IF coalesce(NEW.reason_code NOT IN ('DIMENSION', 'VISUAL', 'BURR', 'CRACK', 'MATERIAL', 'OTHER'), true)
                   OR (NEW.reason_code = 'OTHER' AND coalesce(pg_catalog.length(pg_catalog.btrim(NEW.note)), 0) < 3) THEN
                  RAISE EXCEPTION 'pulling FG back to repair gives its reason' USING ERRCODE = '23514';
                END IF;
              ELSIF OLD.status = 'SUBMITTED' AND NEW.status IN ('POSTED', 'REJECTED') AND NOT public.eora_actor_may('quality.fg_recall.approve', NEW.plant_id) THEN
                RAISE EXCEPTION 'pulling FG back to repair is decided by a quality approver of its plant' USING ERRCODE = '42501';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_fg_recall() FROM PUBLIC;
            CREATE TRIGGER guard_fg_recall BEFORE INSERT OR UPDATE ON inventory_documents
              FOR EACH ROW WHEN (NEW.doc_type = 'FG_RECALL') EXECUTE FUNCTION eora_guard_fg_recall();

            -- the posted recall as a whole: finished goods of one item and lot, unrestricted in the FG warehouse, to REWORK in
            -- an NG area of the same plant
            CREATE OR REPLACE FUNCTION eora_check_fg_recall() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.status <> 'POSTED' OR (TG_OP = 'UPDATE' AND OLD.status = 'POSTED') THEN
                RETURN NULL;
              END IF;
              IF EXISTS (SELECT 1 FROM public.inventory_movements m JOIN public.locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id
                           JOIN public.items i ON i.tenant_id = m.tenant_id AND i.id = m.item_id
                          WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND NOT coalesce(
                            m.movement_code = 'FG_RECALL' AND l.plant_id = NEW.plant_id AND i.item_type = 'FINISHED'
                            AND (m.wo_id, m.run_id, m.schedule_line_id, m.replacement_obligation_id) IS NOT DISTINCT FROM (NULL::uuid, NULL::uuid, NULL::uuid, NULL::uuid)
                            AND CASE WHEN m.qty_signed < 0 THEN l.location_type = 'FG_WAREHOUSE' AND m.stock_status = 'UNRESTRICTED'
                                     ELSE l.location_type = 'NG_AREA' AND m.stock_status = 'REWORK' END, false))
                 OR (SELECT count(DISTINCT (m.item_id, m.lot_id)) FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id) <> 1 THEN
                RAISE EXCEPTION 'a recall moves unrestricted finished goods of one lot from the FG warehouse to rework in an NG area' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_check_fg_recall() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_fg_recall AFTER INSERT OR UPDATE ON inventory_documents DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.doc_type = 'FG_RECALL') EXECUTE FUNCTION eora_check_fg_recall();

            -- W-11: once a repair, transfer or split took goods from where the recall put them, that is reversed first — other
            -- goods of the lot on the same line do not stand in for them. Goods back from the customer are told apart by their
            -- mark and do not count. Movement ids are time-ordered.
            CREATE OR REPLACE FUNCTION eora_recall_moved_on_by(p_document uuid) RETURNS text LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT string_agg(DISTINCT d.doc_no, ', ') FROM public.inventory_documents r
                JOIN public.inventory_movements i ON i.tenant_id = r.tenant_id AND i.document_id = r.id AND i.qty_signed > 0
                JOIN public.inventory_movements o ON o.tenant_id = i.tenant_id AND o.location_id = i.location_id AND o.item_id = i.item_id
                                                 AND o.lot_id IS NOT DISTINCT FROM i.lot_id AND o.stock_status = 'REWORK' AND o.qty_signed < 0 AND o.id > i.id
                JOIN public.inventory_documents d ON d.tenant_id = o.tenant_id AND d.id = o.document_id AND d.doc_type IN ('REWORK_POSTING', 'MAT_TRANSFER', 'LOT_SPLIT') AND d.status = 'POSTED'
               WHERE r.tenant_id = (SELECT c.tenant FROM ctx_api.context() c) AND r.id = p_document AND r.doc_type = 'FG_RECALL'
                 AND NOT EXISTS (SELECT 1 FROM public.customer_return_dispositions x WHERE x.tenant_id = d.tenant_id AND x.document_id = d.id)
            $fn$;
            REVOKE ALL ON FUNCTION eora_recall_moved_on_by(uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_recall_moved_on_by(uuid) TO eora_app;

            CREATE OR REPLACE FUNCTION eora_guard_recall_reversal() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF public.eora_recall_moved_on_by(NEW.reverses_document_id) IS NOT NULL THEN
                RAISE EXCEPTION 'goods pulled back to repair were repaired or moved since: that is reversed first' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_recall_reversal() FROM PUBLIC;
            CREATE TRIGGER guard_recall_reversal BEFORE UPDATE ON inventory_documents
              FOR EACH ROW WHEN (NEW.doc_type = 'REVERSAL' AND NEW.status = 'POSTED' AND OLD.status <> 'POSTED') EXECUTE FUNCTION eora_guard_recall_reversal();
            SQL);
        $this->patch(false);
    }

    public function down(): void
    {
        $this->patch(true);
        $docTypes = self::DOC_TYPES;
        $codes = self::CODES;
        // recalls already posted stay in the ledger (NOT VALID), as migration 006900
        DB::unprepared(<<<SQL
            DROP TRIGGER IF EXISTS guard_recall_reversal ON inventory_documents;
            DROP FUNCTION IF EXISTS eora_guard_recall_reversal();
            DROP FUNCTION IF EXISTS eora_recall_moved_on_by(uuid);
            DROP TRIGGER IF EXISTS check_fg_recall ON inventory_documents;
            DROP FUNCTION IF EXISTS eora_check_fg_recall();
            DROP TRIGGER IF EXISTS guard_fg_recall ON inventory_documents;
            DROP FUNCTION IF EXISTS eora_guard_fg_recall();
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
