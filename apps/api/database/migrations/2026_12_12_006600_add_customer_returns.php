<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Customer returns and replacement obligations (A10 PR-1, doc 45 §3.1–§3.4a, D-152 R-1..R-5, R-7, R-9, R-10).
 *
 * - New document `CUSTOMER_RETURN` (`CRT-…`) with movement `RETURN_FROM_CUSTOMER`: goods of one shipment and item come
 *   back from the plant's `V_CUSTOMER` into a QC area as HOLD, lot and owner unchanged. Posted directly by delivery or
 *   the FG warehouse of the plant (`delivery.customer_return.post`, R-4). What was delivered on the schedule line does
 *   not change (R-2): the legs name no schedule line.
 * - `customer_returns`: the return's shipment, customer, item, reason (R-7 codes; OTHER with a note), customer document.
 * - `replacement_obligations`: one per return (§3.2), what is owed to the customer: OPEN → PARTIALLY_REPLACED → REPLACED
 *   (replacement shipments, A10 PR-2), CANCELLED (asked by delivery / planning, decided by a second person holding
 *   `delivery.replacement.approve`, R-5, D-060), VOIDED (its return reversed).
 * - `customer_return_dispositions`: QC decisions (and release requests) on returned goods; they do not reopen the work
 *   orders that made the lot (R-10).
 * - A shipment with a posted return is not reversed until the return is (§3.4a); a return is reversed only while
 *   nothing of its obligation was replaced.
 *
 * Existing tenants receive the template permissions through `eora:tenants:sync`.
 */
return new class extends Migration
{
    /** [code, action, sensitive, templates] */
    private const array PERMISSIONS = [
        ['delivery.customer_return.view', 'view', false, ['DLV', 'FGW', 'CSA', 'PPC', 'QCI', 'QCS', 'INV', 'AUD', 'SUP']],
        ['delivery.customer_return.post', 'post', false, ['DLV', 'FGW', 'SUP']],
        ['delivery.replacement.create', 'create', false, ['DLV', 'PPC', 'SUP']],
        ['delivery.replacement.approve', 'approve', true, ['CSA', 'SUP']],
    ];

    /** [function, original text, replacement] patched in place (asserted), restored by down(). */
    private const array PATCHES = [
        ['eora_check_inventory_posting()',
            "WHEN 'OPENING_BALANCE' THEN ARRAY['OPENING_IN']",
            "WHEN 'OPENING_BALANCE' THEN ARRAY['OPENING_IN']
                     WHEN 'CUSTOMER_RETURN' THEN ARRAY['RETURN_FROM_CUSTOMER']", ],
    ];

    private const string DOC_TYPES = "'RM_RECEIPT', 'INCOMING_RELEASE', 'MAT_ISSUE', 'CUSTODY_ACCEPT', 'MAT_TRANSFER', 'MAT_RETURN', 'LOT_SPLIT', 'PRODUCTION_POSTING',
              'QC_DISPOSITION', 'FG_RECEIPT', 'PICK', 'SHIPMENT', 'SCRAP_DISPOSITION', 'REWORK_POSTING', 'STOCK_ADJUSTMENT', 'REVERSAL', 'WO_CLOSE_EXCEPTION', 'OPENING_BALANCE'";

    private const string CODES = "'RCPT_SUPPLIER', 'INCOMING_RELEASE', 'ISSUE_TO_PROD', 'CUSTODY_ACCEPT', 'TRANSFER_LOC', 'TRANSFER_PLANT_OUT', 'TRANSFER_PLANT_IN', 'CONSUME',
              'RETURN_FROM_PROD', 'LOT_SPLIT_OUT', 'LOT_SPLIT_IN', 'OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT', 'OUTPUT_SCRAP', 'OUTPUT_OTHER', 'QC_RELEASE',
              'QC_HOLD', 'QC_REWORK', 'QC_REJECT', 'REWORK_IN', 'REWORK_OUT', 'FG_RECEIPT', 'PICK', 'SHIP', 'ADJ_PLUS', 'ADJ_MINUS', 'SCRAP_DISPOSAL', 'WO_CLOSE_SCRAP', 'OPENING_IN'";

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$code, $action, $sensitive, $templates]) {
            DB::insert("insert into permissions (code, module, action, sensitive) values (?, 'delivery', ?, ?) on conflict (code) do nothing", [$code, $action, $sensitive]);
            foreach ($templates as $template) {
                DB::insert('insert into role_template_permissions (template_code, permission_code) values (?, ?) on conflict do nothing', [$template, $code]);
            }
        }
        $docTypes = self::DOC_TYPES;
        $codes = self::CODES;
        DB::unprepared(<<<SQL
            ALTER TABLE inventory_documents DROP CONSTRAINT inventory_documents_doc_type_check;
            ALTER TABLE inventory_documents ADD CONSTRAINT inventory_documents_doc_type_check CHECK (doc_type IN ({$docTypes}, 'CUSTOMER_RETURN'));
            ALTER TABLE inventory_movements DROP CONSTRAINT inventory_movements_movement_code_check;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_code_check CHECK (movement_code IN ({$codes}, 'RETURN_FROM_CUSTOMER'));
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TABLE customer_returns (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              document_id uuid NOT NULL,
              plant_id uuid NOT NULL,
              customer_id uuid NOT NULL,
              shipment_document_id uuid NOT NULL,
              item_id uuid NOT NULL,
              reason_code text NOT NULL CHECK (reason_code IN ('RUST', 'DENT', 'DIMENSION', 'SURFACE', 'WRONG_ITEM', 'QTY_DIFF', 'OTHER')),
              reason_note text CHECK (length(reason_note) BETWEEN 3 AND 500 AND reason_note = btrim(reason_note)),
              customer_doc_no text CHECK (length(customer_doc_no) BETWEEN 1 AND 60 AND customer_doc_no = btrim(customer_doc_no)),
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (tenant_id, document_id),
              FOREIGN KEY (tenant_id, document_id) REFERENCES inventory_documents (tenant_id, id),
              FOREIGN KEY (tenant_id, shipment_document_id) REFERENCES inventory_documents (tenant_id, id),
              FOREIGN KEY (tenant_id, plant_id) REFERENCES plants (tenant_id, id),
              FOREIGN KEY (tenant_id, customer_id) REFERENCES customers (tenant_id, id),
              FOREIGN KEY (tenant_id, item_id) REFERENCES items (tenant_id, id),
              CHECK (reason_code <> 'OTHER' OR reason_note IS NOT NULL)
            );
            CREATE INDEX customer_returns_shipment_idx ON customer_returns (tenant_id, shipment_document_id);
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON customer_returns FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            ALTER TABLE customer_returns ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON customer_returns TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT ON customer_returns TO eora_app;

            -- a return's details are written with its posting, by who posts it, naming a shipment of the same customer
            CREATE OR REPLACE FUNCTION eora_guard_customer_return_details() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM public.inventory_documents d WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.document_id AND d.doc_type = 'CUSTOMER_RETURN'
                               AND d.plant_id = NEW.plant_id AND d.source_type = 'customer' AND d.source_id = NEW.customer_id
                               AND d.posted_by = (SELECT c.actor FROM ctx_api.context() c) AND d.posted_at = pg_catalog.now())
                 OR NOT EXISTS (SELECT 1 FROM public.inventory_documents s WHERE s.tenant_id = NEW.tenant_id AND s.id = NEW.shipment_document_id
                                  AND s.doc_type = 'SHIPMENT' AND s.status = 'POSTED' AND s.plant_id = NEW.plant_id AND s.source_id = NEW.customer_id) THEN
                RAISE EXCEPTION 'a customer return is written with its posting, against a posted shipment of its customer' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_customer_return_details() FROM PUBLIC;
            CREATE TRIGGER guard_customer_return_details BEFORE INSERT ON customer_returns FOR EACH ROW EXECUTE FUNCTION eora_guard_customer_return_details();

            -- who posts a return: delivery or the FG warehouse of its plant, directly, for one customer
            CREATE OR REPLACE FUNCTION eora_guard_customer_return_document() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.doc_type <> 'CUSTOMER_RETURN' THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'INSERT' THEN
                IF NEW.status <> 'POSTED' OR NEW.requested_by IS NOT NULL OR NEW.source_type IS DISTINCT FROM 'customer'
                   OR NOT EXISTS (SELECT 1 FROM public.customers c WHERE c.tenant_id = NEW.tenant_id AND c.id = NEW.source_id) THEN
                  RAISE EXCEPTION 'a customer return is posted directly, for one customer' USING ERRCODE = '23514';
                END IF;
                IF NOT public.eora_actor_may('delivery.customer_return.post', NEW.plant_id) THEN
                  RAISE EXCEPTION 'a customer return is posted by delivery or the FG warehouse of its plant' USING ERRCODE = '42501';
                END IF;
              ELSIF (NEW.source_type, NEW.source_id) IS DISTINCT FROM (OLD.source_type, OLD.source_id) THEN
                RAISE EXCEPTION 'a customer return keeps its customer' USING ERRCODE = '23514';
              ELSIF OLD.status = 'POSTED' AND NEW.status = 'REVERSED' AND EXISTS (
                      SELECT 1 FROM public.replacement_obligations o WHERE o.tenant_id = NEW.tenant_id AND o.return_document_id = NEW.id
                         AND o.status NOT IN ('OPEN', 'CANCELLED')) THEN
                RAISE EXCEPTION 'a customer return whose replacement was shipped is not reversed' USING ERRCODE = '23514';
              ELSIF OLD.status = 'POSTED' AND NEW.status = 'REVERSED' AND EXISTS (
                      SELECT 1 FROM public.inventory_movements c
                        JOIN public.customer_return_dispositions x ON x.tenant_id = c.tenant_id
                        JOIN public.inventory_documents q ON q.tenant_id = x.tenant_id AND q.id = x.document_id AND q.status IN ('POSTED', 'SUBMITTED')
                       WHERE c.tenant_id = NEW.tenant_id AND c.document_id = NEW.id AND c.qty_signed > 0 AND q.created_at >= OLD.posted_at
                         AND (EXISTS (SELECT 1 FROM public.inventory_movements m WHERE m.tenant_id = q.tenant_id AND m.document_id = q.id
                                        AND m.location_id = c.location_id AND m.item_id = c.item_id AND m.lot_id IS NOT DISTINCT FROM c.lot_id)
                              OR (q.request -> 'legs' -> 0 ->> 'locationId' = c.location_id::text AND q.request -> 'legs' -> 0 ->> 'itemId' = c.item_id::text
                                  AND q.request -> 'legs' -> 0 ->> 'lotId' IS NOT DISTINCT FROM c.lot_id::text))) THEN
                RAISE EXCEPTION 'a customer return whose goods QC decided since is not reversed' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_customer_return_document() FROM PUBLIC;

            -- §3.4a: a shipment with a posted return is reversed after its return
            CREATE OR REPLACE FUNCTION eora_guard_returned_shipment() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.doc_type = 'SHIPMENT' AND OLD.status = 'POSTED' AND NEW.status = 'REVERSED' AND EXISTS (
                   SELECT 1 FROM public.customer_returns r JOIN public.inventory_documents d ON d.tenant_id = r.tenant_id AND d.id = r.document_id
                    WHERE r.tenant_id = NEW.tenant_id AND r.shipment_document_id = NEW.id AND d.status = 'POSTED') THEN
                RAISE EXCEPTION 'a shipment with a posted customer return is reversed after its return' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_returned_shipment() FROM PUBLIC;
            CREATE TRIGGER guard_returned_shipment BEFORE UPDATE ON inventory_documents FOR EACH ROW EXECUTE FUNCTION eora_guard_returned_shipment();

            -- the posted return as a whole: unrestricted goods of one item out of the plant's customer location, into a QC area
            -- of the plant as HOLD, each lot netting to zero, no work order and no schedule line
            CREATE OR REPLACE FUNCTION eora_check_customer_return() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF TG_OP = 'UPDATE' AND OLD.status = 'POSTED' THEN
                RETURN NULL;
              END IF;
              IF NEW.status <> 'POSTED' THEN
                RETURN NULL;
              END IF;
              IF EXISTS (SELECT 1 FROM public.inventory_movements m JOIN public.locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id
                          WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND NOT coalesce(
                            m.movement_code = 'RETURN_FROM_CUSTOMER' AND m.wo_id IS NULL AND m.run_id IS NULL AND m.schedule_line_id IS NULL AND l.plant_id = NEW.plant_id
                            AND CASE WHEN m.qty_signed < 0 THEN l.location_type = 'V_CUSTOMER' AND m.stock_status = 'UNRESTRICTED'
                                     ELSE l.location_type = 'QC_AREA' AND m.stock_status = 'HOLD' END, false))
                 OR (SELECT count(DISTINCT m.item_id) FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id) <> 1
                 OR NOT EXISTS (SELECT 1 FROM public.customer_returns r WHERE r.tenant_id = NEW.tenant_id AND r.document_id = NEW.id)
                 OR NOT EXISTS (SELECT 1 FROM public.replacement_obligations o JOIN public.customer_returns r ON r.tenant_id = o.tenant_id AND r.document_id = o.return_document_id
                                 WHERE o.tenant_id = NEW.tenant_id AND o.return_document_id = NEW.id AND o.item_id = r.item_id
                                   AND o.qty = (SELECT sum(m.qty_signed) FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND m.qty_signed > 0)
                                   AND NOT EXISTS (SELECT 1 FROM public.inventory_movements m WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND m.item_id <> r.item_id))
                 -- BR-RET-01: per item and lot, the posted returns of a shipment never exceed what it delivered (a backstop: concurrent
                 -- returns are serialized by the service's advisory lock per shipment)
                 OR EXISTS (SELECT 1 FROM public.customer_returns r
                              JOIN public.inventory_movements x ON x.tenant_id = r.tenant_id AND x.document_id = r.document_id AND x.qty_signed < 0
                              JOIN public.inventory_documents rd ON rd.tenant_id = r.tenant_id AND rd.id = r.document_id AND rd.status = 'POSTED'
                             WHERE r.tenant_id = NEW.tenant_id AND r.shipment_document_id = (SELECT cr.shipment_document_id FROM public.customer_returns cr
                                                                                             WHERE cr.tenant_id = NEW.tenant_id AND cr.document_id = NEW.id)
                             GROUP BY r.shipment_document_id, x.item_id, x.lot_id
                            HAVING -sum(x.qty_signed) > coalesce((SELECT sum(m.qty_signed) FROM public.inventory_movements m
                                     JOIN public.locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id AND l.location_type = 'V_CUSTOMER'
                                    WHERE m.tenant_id = NEW.tenant_id AND m.document_id = r.shipment_document_id AND m.qty_signed > 0
                                      AND m.item_id = x.item_id AND m.lot_id IS NOT DISTINCT FROM x.lot_id), 0)) THEN
                RAISE EXCEPTION 'a customer return moves one item from the customer into a QC area on hold, with its details and obligation, never more than its shipment delivered' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_check_customer_return() FROM PUBLIC;

            CREATE TABLE replacement_obligations (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid NOT NULL DEFAULT uuidv7(),
              plant_id uuid NOT NULL,
              customer_id uuid NOT NULL,
              item_id uuid NOT NULL,
              return_document_id uuid NOT NULL,
              schedule_line_id uuid,
              qty numeric(20, 6) NOT NULL CHECK (qty > 0),
              need_date date NOT NULL,
              status text NOT NULL CHECK (status IN ('OPEN', 'PARTIALLY_REPLACED', 'REPLACED', 'CANCELLED', 'VOIDED')),
              cancel_reason text CHECK (length(cancel_reason) BETWEEN 3 AND 500),
              cancel_requested_by uuid,
              cancel_requested_at timestamptz,
              cancel_decided_by uuid,
              cancel_decided_at timestamptz,
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (id),
              UNIQUE (tenant_id, id),
              UNIQUE (tenant_id, return_document_id),
              FOREIGN KEY (tenant_id, plant_id) REFERENCES plants (tenant_id, id),
              FOREIGN KEY (tenant_id, customer_id) REFERENCES customers (tenant_id, id),
              FOREIGN KEY (tenant_id, item_id) REFERENCES items (tenant_id, id),
              FOREIGN KEY (tenant_id, return_document_id) REFERENCES customer_returns (tenant_id, document_id),
              FOREIGN KEY (tenant_id, schedule_line_id) REFERENCES delivery_schedule_lines (tenant_id, id),
              CHECK ((cancel_requested_by IS NULL) = (cancel_requested_at IS NULL) AND (cancel_requested_by IS NULL) = (cancel_reason IS NULL)),
              CHECK ((cancel_decided_by IS NULL) = (cancel_decided_at IS NULL)),
              CHECK (status <> 'CANCELLED' OR (cancel_decided_by IS NOT NULL AND cancel_requested_by IS NOT NULL AND cancel_decided_by <> cancel_requested_by))
            );
            CREATE INDEX replacement_obligations_open_idx ON replacement_obligations (tenant_id, plant_id, item_id) WHERE status IN ('OPEN', 'PARTIALLY_REPLACED');
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON replacement_obligations FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            ALTER TABLE replacement_obligations ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON replacement_obligations TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            -- what changes is held by eora_guard_replacement_obligation
            GRANT SELECT, INSERT, UPDATE ON replacement_obligations TO eora_app;

            -- an obligation is opened with its return; its need date and a cancellation request by delivery / planning; the
            -- cancellation decided by a second person (R-5, D-060); voided only when its return is reversed
            CREATE OR REPLACE FUNCTION eora_guard_replacement_obligation() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              a uuid := (SELECT c.actor FROM ctx_api.context() c);
            BEGIN
              IF a IS NULL THEN
                RAISE EXCEPTION 'no signed actor context' USING ERRCODE = '42501';
              END IF;
              IF TG_OP = 'INSERT' THEN
                IF NEW.status <> 'OPEN' OR NEW.cancel_requested_by IS NOT NULL OR NEW.cancel_decided_by IS NOT NULL
                   OR NOT EXISTS (SELECT 1 FROM public.customer_returns r JOIN public.inventory_documents d ON d.tenant_id = r.tenant_id AND d.id = r.document_id
                                   WHERE r.tenant_id = NEW.tenant_id AND r.document_id = NEW.return_document_id AND d.posted_at = pg_catalog.now()
                                     AND (r.plant_id, r.customer_id, r.item_id) = (NEW.plant_id, NEW.customer_id, NEW.item_id)) THEN
                  RAISE EXCEPTION 'a replacement obligation opens with its customer return' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
              END IF;
              IF (NEW.tenant_id, NEW.plant_id, NEW.customer_id, NEW.item_id, NEW.return_document_id, NEW.schedule_line_id, NEW.qty)
                 IS DISTINCT FROM (OLD.tenant_id, OLD.plant_id, OLD.customer_id, OLD.item_id, OLD.return_document_id, OLD.schedule_line_id, OLD.qty) THEN
                RAISE EXCEPTION 'a replacement obligation keeps what it owes' USING ERRCODE = '23514';
              END IF;
              IF OLD.status IN ('REPLACED', 'CANCELLED', 'VOIDED') THEN
                RAISE EXCEPTION 'a % replacement obligation never changes', pg_catalog.lower(OLD.status) USING ERRCODE = '23514';
              END IF;
              IF NEW.status = 'VOIDED' THEN
                IF NOT EXISTS (SELECT 1 FROM public.inventory_documents d WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.return_document_id AND d.status = 'REVERSED')
                   OR OLD.status <> 'OPEN' THEN
                  RAISE EXCEPTION 'an obligation is voided when its return is reversed, before any replacement' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
              END IF;
              -- replacement shipments arrive with A10 PR-2; until then nothing replaces an obligation
              IF NEW.status IN ('PARTIALLY_REPLACED', 'REPLACED') THEN
                RAISE EXCEPTION 'an obligation is replaced only by its replacement shipments' USING ERRCODE = '23514';
              END IF;
              IF NEW.status = 'CANCELLED' OR NEW.cancel_decided_by IS DISTINCT FROM OLD.cancel_decided_by THEN
                -- the decision, in one statement: cancelled by a second person allowed to approve, as asked
                IF NEW.status <> 'CANCELLED' OR OLD.status <> 'OPEN' OR OLD.cancel_decided_by IS NOT NULL OR NEW.cancel_decided_by IS DISTINCT FROM a
                   OR NEW.cancel_decided_at IS DISTINCT FROM pg_catalog.now()
                   OR OLD.cancel_requested_by IS NULL OR a = OLD.cancel_requested_by OR NOT public.eora_actor_may('delivery.replacement.approve', NEW.plant_id)
                   OR (NEW.cancel_reason, NEW.cancel_requested_by, NEW.need_date) IS DISTINCT FROM (OLD.cancel_reason, OLD.cancel_requested_by, OLD.need_date) THEN
                  RAISE EXCEPTION 'a cancellation is decided by a second person' USING ERRCODE = '42501';
                END IF;
              ELSIF NEW.cancel_requested_by IS NULL AND OLD.cancel_requested_by IS NOT NULL THEN
                -- a refused cancellation: the request cleared by a second person allowed to approve
                IF a = OLD.cancel_requested_by OR NOT public.eora_actor_may('delivery.replacement.approve', NEW.plant_id)
                   OR NEW.need_date IS DISTINCT FROM OLD.need_date OR NEW.cancel_reason IS NOT NULL OR NEW.cancel_requested_at IS NOT NULL THEN
                  RAISE EXCEPTION 'a cancellation is refused by a second person' USING ERRCODE = '42501';
                END IF;
              ELSIF (NEW.cancel_requested_by, NEW.cancel_requested_at, NEW.cancel_reason, NEW.need_date)
                    IS DISTINCT FROM (OLD.cancel_requested_by, OLD.cancel_requested_at, OLD.cancel_reason, OLD.need_date) THEN
                IF NOT public.eora_actor_may('delivery.replacement.create', NEW.plant_id)
                   OR (NEW.cancel_requested_by IS DISTINCT FROM OLD.cancel_requested_by AND (OLD.cancel_requested_by IS NOT NULL OR NEW.cancel_requested_by <> a
                                                                             OR NEW.cancel_requested_at IS DISTINCT FROM pg_catalog.now()))
                   OR (OLD.cancel_requested_by IS NOT NULL AND (NEW.cancel_reason, NEW.cancel_requested_at) IS DISTINCT FROM (OLD.cancel_reason, OLD.cancel_requested_at)) THEN
                  RAISE EXCEPTION 'delivery or planning of its plant changes an obligation or asks to cancel it' USING ERRCODE = '42501';
                END IF;
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_replacement_obligation() FROM PUBLIC;
            CREATE TRIGGER guard_replacement_obligation BEFORE INSERT OR UPDATE ON replacement_obligations FOR EACH ROW EXECUTE FUNCTION eora_guard_replacement_obligation();

            -- R-10: a QC decision (or release request) on returned goods; it never reopens the work orders that made the lot
            CREATE TABLE customer_return_dispositions (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              document_id uuid NOT NULL,
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (tenant_id, document_id),
              FOREIGN KEY (tenant_id, document_id) REFERENCES inventory_documents (tenant_id, id)
            );
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON customer_return_dispositions FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            ALTER TABLE customer_return_dispositions ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON customer_return_dispositions TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT ON customer_return_dispositions TO eora_app;

            CREATE OR REPLACE FUNCTION eora_guard_customer_return_disposition() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM public.inventory_documents d WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.document_id AND d.doc_type = 'QC_DISPOSITION'
                               AND (d.posted_at = pg_catalog.now() OR (d.status = 'SUBMITTED' AND d.submitted_at = pg_catalog.now()))) THEN
                RAISE EXCEPTION 'a QC decision on returned goods is marked with its posting or request' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_customer_return_disposition() FROM PUBLIC;
            CREATE TRIGGER guard_customer_return_disposition BEFORE INSERT ON customer_return_dispositions FOR EACH ROW EXECUTE FUNCTION eora_guard_customer_return_disposition();

            CREATE TRIGGER guard_customer_return BEFORE INSERT OR UPDATE ON inventory_documents FOR EACH ROW EXECUTE FUNCTION eora_guard_customer_return_document();
            CREATE CONSTRAINT TRIGGER check_customer_return AFTER INSERT OR UPDATE ON inventory_documents DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.doc_type = 'CUSTOMER_RETURN') EXECUTE FUNCTION eora_check_customer_return();
            SQL);

        $this->patch(false);
    }

    public function down(): void
    {
        $this->patch(true);
        $docTypes = self::DOC_TYPES;
        $codes = self::CODES;
        DB::unprepared(<<<SQL
            DROP TRIGGER IF EXISTS check_customer_return ON inventory_documents;
            DROP TRIGGER IF EXISTS guard_customer_return ON inventory_documents;
            DROP TRIGGER IF EXISTS guard_returned_shipment ON inventory_documents;
            DROP TABLE IF EXISTS customer_return_dispositions;
            DROP FUNCTION IF EXISTS eora_guard_customer_return_disposition();
            DROP TABLE IF EXISTS replacement_obligations;
            DROP TABLE IF EXISTS customer_returns;
            DROP FUNCTION IF EXISTS eora_guard_replacement_obligation();
            DROP FUNCTION IF EXISTS eora_check_customer_return();
            DROP FUNCTION IF EXISTS eora_guard_returned_shipment();
            DROP FUNCTION IF EXISTS eora_guard_customer_return_document();
            DROP FUNCTION IF EXISTS eora_guard_customer_return_details();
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
