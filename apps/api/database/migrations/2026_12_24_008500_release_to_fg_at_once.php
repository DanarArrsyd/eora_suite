<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A21 PR-6 (D-171, doc 57 R-1..R-3): in a plant with `qc_ok_to_fg` a QC release of a finished part becomes FG stock at once.
 *
 * - Two documents stay two documents (D-014): the FG receipt names its disposition as its source. Whoever posted that
 *   disposition may insert the receipt without the FG warehouse permission, only in the same transaction and only for
 *   exactly what the disposition released: item, lot, quantity and place.
 * - They are reversed together: the reversal of such a receipt names the reversal of its disposition, is decided by a
 *   quality supervisor (D-113 (5)) and never stands without it; the disposition is not reversed while the receipt stands.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE plants ADD COLUMN qc_ok_to_fg boolean NOT NULL DEFAULT false;

            CREATE UNIQUE INDEX inventory_documents_released_receipt_uq ON inventory_documents (tenant_id, source_id)
              WHERE doc_type = 'FG_RECEIPT' AND source_type = 'qc_disposition';

            CREATE OR REPLACE FUNCTION eora_guard_fg_receipt_document() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.doc_type <> 'FG_RECEIPT' THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'INSERT' THEN
                IF NEW.status <> 'POSTED' OR NEW.requested_by IS NOT NULL THEN
                  RAISE EXCEPTION 'an FG receipt is posted directly' USING ERRCODE = '23514';
                END IF;
                IF NEW.source_type IS NOT DISTINCT FROM 'qc_disposition' THEN
                  IF NOT EXISTS (
                    SELECT 1 FROM public.inventory_documents q JOIN public.plants p ON p.tenant_id = q.tenant_id AND p.id = q.plant_id AND p.qc_ok_to_fg
                     WHERE q.tenant_id = NEW.tenant_id AND q.id = NEW.source_id AND q.doc_type = 'QC_DISPOSITION' AND q.status = 'POSTED' AND q.plant_id = NEW.plant_id
                       AND q.posted_at = pg_catalog.now() AND q.posted_by = (SELECT c.actor FROM ctx_api.context() c) AND q.effective_date = NEW.effective_date) THEN
                    RAISE EXCEPTION 'a released lot is received only with its own disposition, in a plant that receives it at once' USING ERRCODE = '42501';
                  END IF;
                ELSIF NEW.source_type IS NOT NULL THEN
                  RAISE EXCEPTION 'an FG receipt names no source but its disposition' USING ERRCODE = '23514';
                ELSIF NOT public.eora_actor_may('warehouse.fg_receipt.post', NEW.plant_id) THEN
                  RAISE EXCEPTION 'an FG receipt is posted by the FG warehouse of its plant' USING ERRCODE = '42501';
                END IF;
              END IF;
              RETURN NEW;
            END
            $fn$;

            -- what is received is what was released, no more and no less
            CREATE OR REPLACE FUNCTION eora_check_released_receipt() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF EXISTS (
                SELECT 1 FROM (
                    SELECT m.location_id, m.item_id, m.lot_id, m.ownership, sum(m.qty_signed) AS qty FROM public.inventory_movements m
                     WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.source_id AND m.movement_code = 'QC_RELEASE' AND m.stock_status = 'QC_RELEASED'
                     GROUP BY 1, 2, 3, 4) released
                  FULL JOIN (
                    SELECT m.location_id, m.item_id, m.lot_id, m.ownership, -sum(m.qty_signed) AS qty FROM public.inventory_movements m
                     WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND m.stock_status = 'QC_RELEASED'
                     GROUP BY 1, 2, 3, 4) received
                    ON received.location_id = released.location_id AND received.item_id = released.item_id AND received.ownership = released.ownership
                   AND coalesce(received.lot_id, '00000000-0000-0000-0000-000000000000') = coalesce(released.lot_id, '00000000-0000-0000-0000-000000000000')
                 WHERE released.qty IS DISTINCT FROM received.qty)
              THEN
                RAISE EXCEPTION 'a released lot is received exactly as it was released' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            CREATE CONSTRAINT TRIGGER check_released_receipt AFTER INSERT ON inventory_documents DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.doc_type = 'FG_RECEIPT' AND NEW.source_type = 'qc_disposition') EXECUTE FUNCTION eora_check_released_receipt();

            CREATE OR REPLACE FUNCTION eora_guard_released_reversal() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              disposition uuid := (SELECT o.source_id FROM public.inventory_documents o
                                    WHERE o.tenant_id = NEW.tenant_id AND o.id = NEW.reverses_document_id AND o.doc_type = 'FG_RECEIPT' AND o.source_type = 'qc_disposition');
            BEGIN
              IF TG_OP = 'INSERT' THEN
                IF disposition IS NOT NULL THEN
                  IF NEW.source_type IS DISTINCT FROM 'reversal' OR NOT EXISTS (
                    SELECT 1 FROM public.inventory_documents r
                     WHERE r.tenant_id = NEW.tenant_id AND r.id = NEW.source_id AND r.doc_type = 'REVERSAL' AND r.status = 'SUBMITTED'
                       AND r.reverses_document_id = disposition AND r.requested_by = NEW.requested_by) THEN
                    RAISE EXCEPTION 'an FG receipt posted by a QC release is reversed together with it' USING ERRCODE = '23514';
                  END IF;
                ELSIF NEW.source_type IS NOT NULL THEN
                  RAISE EXCEPTION 'only the reversal of a released receipt names another reversal' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
              END IF;
              IF (NEW.source_type, NEW.source_id) IS DISTINCT FROM (OLD.source_type, OLD.source_id) THEN
                RAISE EXCEPTION 'a reversal keeps what it is asked with' USING ERRCODE = '23514';
              END IF;
              IF OLD.status = 'SUBMITTED' AND NEW.status IS DISTINCT FROM OLD.status THEN
                IF disposition IS NOT NULL AND NOT public.eora_actor_may('quality.disposition_release.approve', NEW.plant_id) THEN
                  RAISE EXCEPTION 'the reversal of a QC release is decided by a quality supervisor of its plant' USING ERRCODE = '42501';
                END IF;
                IF NEW.status = 'POSTED' AND EXISTS (
                  SELECT 1 FROM public.inventory_documents f
                   WHERE f.tenant_id = NEW.tenant_id AND f.doc_type = 'FG_RECEIPT' AND f.source_type = 'qc_disposition' AND f.source_id = NEW.reverses_document_id AND f.status = 'POSTED') THEN
                  RAISE EXCEPTION 'the FG receipt of this QC release is reversed first' USING ERRCODE = '23514';
                END IF;
              END IF;
              RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER guard_released_reversal BEFORE INSERT OR UPDATE ON inventory_documents
              FOR EACH ROW WHEN (NEW.doc_type = 'REVERSAL') EXECUTE FUNCTION eora_guard_released_reversal();

            -- both halves share one fate when the transaction ends
            CREATE OR REPLACE FUNCTION eora_check_released_reversal() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF (SELECT r.status FROM public.inventory_documents r WHERE r.tenant_id = NEW.tenant_id AND r.id = NEW.source_id)
                 IS DISTINCT FROM (SELECT x.status FROM public.inventory_documents x WHERE x.tenant_id = NEW.tenant_id AND x.id = NEW.id) THEN
                RAISE EXCEPTION 'the reversals of a QC release and of its FG receipt are decided together' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            CREATE CONSTRAINT TRIGGER check_released_reversal AFTER INSERT OR UPDATE ON inventory_documents DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.doc_type = 'REVERSAL' AND NEW.source_type = 'reversal') EXECUTE FUNCTION eora_check_released_reversal();

            -- the other direction: a disposition's reversal never leaves its receipt's reversal behind
            CREATE OR REPLACE FUNCTION eora_check_disposition_reversal() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF EXISTS (
                SELECT 1 FROM public.inventory_documents f
                 WHERE f.tenant_id = NEW.tenant_id AND f.doc_type = 'FG_RECEIPT' AND f.source_type = 'qc_disposition' AND f.source_id = NEW.reverses_document_id
                   AND NOT EXISTS (SELECT 1 FROM public.inventory_documents x WHERE x.tenant_id = f.tenant_id AND x.reverses_document_id = f.id AND x.source_id = NEW.id
                                      AND x.status = (SELECT r.status FROM public.inventory_documents r WHERE r.tenant_id = NEW.tenant_id AND r.id = NEW.id))) THEN
                RAISE EXCEPTION 'the reversals of a QC release and of its FG receipt are decided together' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            CREATE CONSTRAINT TRIGGER check_disposition_reversal AFTER INSERT OR UPDATE ON inventory_documents DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.doc_type = 'REVERSAL' AND NEW.source_type IS NULL) EXECUTE FUNCTION eora_check_disposition_reversal();

            REVOKE ALL ON FUNCTION eora_check_released_receipt(), eora_guard_released_reversal(), eora_check_released_reversal(), eora_check_disposition_reversal() FROM PUBLIC;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS check_disposition_reversal ON inventory_documents;
            DROP TRIGGER IF EXISTS check_released_reversal ON inventory_documents;
            DROP TRIGGER IF EXISTS guard_released_reversal ON inventory_documents;
            DROP TRIGGER IF EXISTS check_released_receipt ON inventory_documents;
            DROP FUNCTION IF EXISTS eora_check_disposition_reversal();
            DROP FUNCTION IF EXISTS eora_check_released_reversal();
            DROP FUNCTION IF EXISTS eora_guard_released_reversal();
            DROP FUNCTION IF EXISTS eora_check_released_receipt();
            CREATE OR REPLACE FUNCTION eora_guard_fg_receipt_document() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.doc_type <> 'FG_RECEIPT' THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'INSERT' THEN
                IF NEW.status <> 'POSTED' OR NEW.requested_by IS NOT NULL THEN
                  RAISE EXCEPTION 'an FG receipt is posted directly' USING ERRCODE = '23514';
                END IF;
                IF NOT public.eora_actor_may('warehouse.fg_receipt.post', NEW.plant_id) THEN
                  RAISE EXCEPTION 'an FG receipt is posted by the FG warehouse of its plant' USING ERRCODE = '42501';
                END IF;
              END IF;
              RETURN NEW;
            END
            $fn$;
            -- fails while a linked receipt exists: without its rules the two halves could be reversed apart
            ALTER TABLE inventory_documents ADD CONSTRAINT no_released_receipts CHECK (NOT (doc_type = 'FG_RECEIPT' AND source_type IS NOT DISTINCT FROM 'qc_disposition'));
            ALTER TABLE inventory_documents DROP CONSTRAINT no_released_receipts;
            DROP INDEX IF EXISTS inventory_documents_released_receipt_uq;
            ALTER TABLE plants DROP COLUMN qc_ok_to_fg;
            SQL);
    }
};
