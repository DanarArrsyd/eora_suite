<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Rework Order: repair before the final QC (A17 PR-1, doc 54 W-1..W-8, D-165).
 *
 * - Role template `RPR` (Repair) and the permissions `production.rework.*` (W-1): repair team, production leader and
 *   Supervisor post repair results; a quality supervisor only creates orders.
 * - `rework_orders` (`RWO-…`, W-3): a quantity of one REWORK stock line to repair; OPEN until its whole quantity is
 *   posted (COMPLETED) or the rest is given up (CANCELLED). A reversed result opens a completed order again.
 * - `REWORK_POSTING` (`RWK-…`, W-4) is no longer refused: REWORK out of the NG area, Good into the QC area as
 *   PENDING_QC, Reject into the NG area as REJECTED with a reason; same lot, same owner, never more than its order.
 * - Origin of stock in quality: every repair result, and every QC decision, transfer or split of such stock, is marked —
 *   as goods back from the customer (`customer_return_dispositions`, R-10) or else as repaired goods
 *   (`repaired_stock_documents`). `eora_stock_pools` counts what is left of both on a stock line; the marks keep repaired
 *   stock out of work order finality and never reopen a FINAL result (W-4, W-8).
 * - W-6: a HOLD quantity may go to rework in policy; goods back from the customer are released only through a request
 *   approved by a second person, also after their repair.
 * - W-7: who posted a repair of a lot (without a lot: of the item in the plant) never releases it.
 *
 * Existing tenants receive the role and its permissions through `eora:tenants:sync`.
 */
return new class extends Migration
{
    /** [code, action, templates]; SUP receives every new permission by trigger (D-126), and here when a rollback left the permission */
    private const array PERMISSIONS = [
        ['production.rework.view', 'view', ['RPR', 'PRL', 'OPR', 'QCI', 'QCS', 'PPC', 'INV', 'CSA', 'AUD']],
        ['production.rework.create', 'create', ['RPR', 'PRL', 'QCS']],
        ['production.rework.post', 'post', ['RPR', 'PRL']],
    ];

    /** What the repair team sees and may ask besides its own work. */
    private const array ROLE = ['core.calendar.view', 'exchange.export.export', 'inventory.reversal.request_correction', 'inventory.stock.view',
        'master.org.view', 'master.part.view', 'quality.inspection.view'];

    private const string IS_RETURNED = 'EXISTS (SELECT 1 FROM public.customer_return_dispositions r WHERE r.tenant_id = NEW.tenant_id AND r.document_id = NEW.id)';

    /** [function, original text, replacement] patched in place (asserted exactly once), restored by down(). */
    private const array PATCHES = [
        ['eora_check_inventory_posting()',
            "IF d.doc_type IN ('SCRAP_DISPOSITION', 'REWORK_POSTING') THEN",
            "IF d.doc_type IN ('SCRAP_DISPOSITION') THEN"],
        ['eora_guard_production_leg()',
            "IF t NOT IN ('PRODUCTION_POSTING', 'QC_DISPOSITION') AND",
            "IF t NOT IN ('PRODUCTION_POSTING', 'QC_DISPOSITION', 'REWORK_POSTING') AND"],
        // W-6: from HOLD also to rework in policy
        ['eora_check_qc_disposition()',
            "(o.stock_status = 'HOLD' AND NOT approved AND o.movement_code <> 'QC_REJECT')",
            "(o.stock_status = 'HOLD' AND NOT approved AND o.movement_code NOT IN ('QC_REJECT', 'QC_REWORK'))"],
        // W-6: goods back from the customer, repaired and waiting for QC again, are released only by an approved request
        ['eora_check_qc_disposition()',
            "OR (approved AND (o.stock_status = 'PENDING_QC' OR o.movement_code <> 'QC_RELEASE'))))",
            "OR (approved AND ((o.stock_status = 'PENDING_QC' AND NOT ".self::IS_RETURNED.") OR o.movement_code <> 'QC_RELEASE'))
                   OR (NOT approved AND o.movement_code = 'QC_RELEASE' AND ".self::IS_RETURNED.')))'],
        // W-7: who repaired the lot does not release it
        ['eora_check_qc_disposition()',
            "RAISE EXCEPTION 'who reported the output does not decide its quality' USING ERRCODE = '42501';
  END IF;",
            "RAISE EXCEPTION 'who reported the output does not decide its quality' USING ERRCODE = '42501';
  END IF;
  IF EXISTS (SELECT 1 FROM (SELECT DISTINCT m.item_id, m.lot_id FROM public.inventory_movements m
                             WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND m.movement_code = 'QC_RELEASE') s
              CROSS JOIN LATERAL public.eora_repair_posters(NEW.plant_id, s.item_id, s.lot_id) p (who)
              WHERE p.who IN (NEW.requested_by, NEW.posted_by) AND NOT public.eora_self_exempt(p.who)) THEN
    RAISE EXCEPTION 'who repaired the lot does not release it' USING ERRCODE = '42501';
  END IF;", ],
        // ... so only a marked document that touched the return's own stock (its status too) comes before its reversal
        ['eora_guard_customer_return_document()',
            'AND m.location_id = c.location_id AND m.item_id = c.item_id AND m.lot_id IS NOT DISTINCT FROM c.lot_id)',
            'AND m.location_id = c.location_id AND m.item_id = c.item_id AND m.lot_id IS NOT DISTINCT FROM c.lot_id AND m.stock_status = c.stock_status)'],
        ['eora_guard_customer_return_document()',
            "AND q.request -> 'legs' -> 0 ->> 'lotId' IS NOT DISTINCT FROM c.lot_id::text)",
            "AND q.request -> 'legs' -> 0 ->> 'lotId' IS NOT DISTINCT FROM c.lot_id::text AND q.request -> 'legs' -> 0 ->> 'stockStatus' = c.stock_status)"],
        // a mark now also names the repair, transfer or split of goods back from the customer
        ['eora_guard_customer_return_disposition()',
            "AND d.doc_type = 'QC_DISPOSITION'",
            "AND d.doc_type IN ('QC_DISPOSITION', 'REWORK_POSTING', 'MAT_TRANSFER', 'LOT_SPLIT')
                               AND NOT EXISTS (SELECT 1 FROM public.repaired_stock_documents x WHERE x.tenant_id = NEW.tenant_id AND x.document_id = NEW.document_id)", ],
    ];

    public function up(): void
    {
        DB::unprepared("INSERT INTO role_templates (code, name, default_scope_type) VALUES ('RPR', 'Repair', 'PLANT') ON CONFLICT (code) DO NOTHING");
        foreach (self::PERMISSIONS as [$code, $action, $templates]) {
            DB::insert("insert into permissions (code, module, action, sensitive) values (?, 'production', ?, false) on conflict (code) do nothing", [$code, $action]);
            foreach ([...$templates, 'SUP'] as $template) {
                DB::insert('insert into role_template_permissions (template_code, permission_code) values (?, ?) on conflict do nothing', [$template, $code]);
            }
        }
        foreach (self::ROLE as $code) {
            DB::insert("insert into role_template_permissions (template_code, permission_code) values ('RPR', ?) on conflict do nothing", [$code]);
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE rework_orders (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid NOT NULL DEFAULT uuidv7(),
              plant_id uuid NOT NULL,
              rwo_no text NOT NULL CHECK (rwo_no ~ '^RWO-[A-Z0-9_-]{1,20}-[0-9]{4}-[0-9]{4,}$'),
              item_id uuid NOT NULL,
              lot_id uuid,
              location_id uuid NOT NULL,
              qty numeric(20, 6) NOT NULL CHECK (qty > 0),
              customer_return boolean NOT NULL,
              status text NOT NULL CHECK (status IN ('OPEN', 'COMPLETED', 'CANCELLED')),
              note text CHECK (length(note) BETWEEN 1 AND 500 AND note = btrim(note)),
              cancel_reason text CHECK (length(cancel_reason) BETWEEN 3 AND 500),
              cancelled_by uuid,
              cancelled_at timestamptz,
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (id),
              UNIQUE (tenant_id, id),
              UNIQUE (tenant_id, rwo_no),
              FOREIGN KEY (tenant_id, plant_id, location_id) REFERENCES locations (tenant_id, plant_id, id),
              FOREIGN KEY (tenant_id, item_id) REFERENCES items (tenant_id, id),
              FOREIGN KEY (tenant_id, item_id, lot_id) REFERENCES lots (tenant_id, item_id, id),
              CHECK ((status = 'CANCELLED') = (cancel_reason IS NOT NULL AND cancelled_by IS NOT NULL AND cancelled_at IS NOT NULL))
            );
            CREATE INDEX rework_orders_open_idx ON rework_orders (tenant_id, location_id, item_id, lot_id) WHERE status = 'OPEN';
            CREATE INDEX rework_orders_plant_idx ON rework_orders (tenant_id, plant_id, created_at DESC);
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON rework_orders FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            ALTER TABLE rework_orders ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON rework_orders TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            -- what changes is held by eora_guard_rework_order
            GRANT SELECT, INSERT, UPDATE ON rework_orders TO eora_app;

            -- W-4: a repair result, or a QC decision (or request), transfer or split of repaired stock
            CREATE TABLE repaired_stock_documents (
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
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON repaired_stock_documents FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            ALTER TABLE repaired_stock_documents ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON repaired_stock_documents TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT ON repaired_stock_documents TO eora_app;

            CREATE OR REPLACE FUNCTION eora_guard_repaired_stock_document() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM public.inventory_documents d WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.document_id
                               AND d.doc_type IN ('QC_DISPOSITION', 'REWORK_POSTING', 'MAT_TRANSFER', 'LOT_SPLIT')
                               AND (d.posted_at = pg_catalog.now() OR (d.status = 'SUBMITTED' AND d.submitted_at = pg_catalog.now())))
                 OR EXISTS (SELECT 1 FROM public.customer_return_dispositions r WHERE r.tenant_id = NEW.tenant_id AND r.document_id = NEW.document_id) THEN
                RAISE EXCEPTION 'a document of repaired stock is marked with its posting or request, once' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_repaired_stock_document() FROM PUBLIC;
            CREATE TRIGGER guard_repaired_stock_document BEFORE INSERT ON repaired_stock_documents FOR EACH ROW EXECUTE FUNCTION eora_guard_repaired_stock_document();

            -- what a stock line in quality holds: its balance, and of it goods back from the customer and repaired goods, as a
            -- running cap in the order written (movement ids are time-ordered; posted_at is when the transaction began):
            -- marked movements move their pool; any other movement leaves the pools at most what the line then holds,
            -- repaired goods giving way first (one lot, not told apart; BR-RET-05). Goods taken out and put back by a
            -- reversal never left; goods put in and taken out again stay in the replay, as others may have left meanwhile. REWORK stock is waiting for its repair whatever happened before, so nothing there counts as
            -- repaired. p_without leaves one document out: the line as that document found it.
            CREATE OR REPLACE FUNCTION eora_stock_pools(p_location uuid, p_item uuid, p_lot uuid, p_status text, p_without uuid DEFAULT NULL,
                                                        OUT balance numeric, OUT returned numeric, OUT repaired numeric)
            LANGUAGE plpgsql STABLE SET search_path = '' AS $fn$
            DECLARE
              t uuid := (SELECT c.tenant FROM ctx_api.context() c);
              m record;
            BEGIN
              balance := 0;
              returned := 0;
              repaired := 0;
              IF p_status NOT IN ('PENDING_QC', 'HOLD', 'REWORK', 'REJECTED')
                 OR NOT EXISTS (SELECT 1 FROM public.locations l WHERE l.tenant_id = t AND l.id = p_location AND l.location_type IN ('QC_AREA', 'NG_AREA')) THEN
                RETURN;
              END IF;
              FOR m IN
                SELECT x.qty_signed AS qty,
                       (x.movement_code = 'RETURN_FROM_CUSTOMER' OR EXISTS (SELECT 1 FROM public.customer_return_dispositions r
                           WHERE r.tenant_id = t AND r.document_id IN (d.id, d.reverses_document_id))) AS is_returned,
                       (p_status <> 'REWORK' AND EXISTS (SELECT 1 FROM public.repaired_stock_documents r
                           WHERE r.tenant_id = t AND r.document_id IN (d.id, d.reverses_document_id))) AS is_repaired
                  FROM public.inventory_movements x JOIN public.inventory_documents d ON d.tenant_id = x.tenant_id AND d.id = x.document_id
                 WHERE x.tenant_id = t AND x.location_id = p_location AND x.item_id = p_item AND x.lot_id IS NOT DISTINCT FROM p_lot AND x.stock_status = p_status
                   AND NOT (d.status = 'REVERSED' AND x.qty_signed < 0) AND NOT (d.doc_type = 'REVERSAL' AND x.qty_signed > 0)
                   AND d.id IS DISTINCT FROM p_without
                 ORDER BY x.id
              LOOP
                balance := balance + m.qty;
                IF m.is_returned THEN
                  returned := greatest(returned + m.qty, 0);
                ELSIF m.is_repaired THEN
                  repaired := greatest(repaired + m.qty, 0);
                END IF;
                returned := greatest(least(returned, balance), 0);
                repaired := greatest(least(repaired, balance - returned), 0);
              END LOOP;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_stock_pools(uuid, uuid, uuid, text, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_stock_pools(uuid, uuid, uuid, text, uuid) TO eora_app;

            -- a decision, repair, transfer or split takes no more than the line held of the origin it is marked with (none:
            -- production goods), so goods back from the customer are never passed off as production goods (W-6)
            CREATE OR REPLACE FUNCTION eora_check_stock_origin() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.status <> 'POSTED' OR (TG_OP = 'UPDATE' AND OLD.status = 'POSTED') THEN
                RETURN NULL;
              END IF;
              IF EXISTS (
                SELECT 1 FROM (
                  SELECT m.location_id, m.item_id, m.lot_id, m.stock_status, -sum(m.qty_signed) AS qty
                    FROM public.inventory_movements m JOIN public.locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id AND l.location_type IN ('QC_AREA', 'NG_AREA')
                   WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND m.stock_status IN ('PENDING_QC', 'HOLD', 'REWORK', 'REJECTED')
                   GROUP BY m.location_id, m.item_id, m.lot_id, m.stock_status HAVING sum(m.qty_signed) < 0) s
                  CROSS JOIN LATERAL public.eora_stock_pools(s.location_id, s.item_id, s.lot_id, s.stock_status, NEW.id) p
                 WHERE s.qty > CASE
                   WHEN EXISTS (SELECT 1 FROM public.customer_return_dispositions r WHERE r.tenant_id = NEW.tenant_id AND r.document_id = NEW.id) THEN p.returned
                   WHEN s.stock_status <> 'REWORK' AND EXISTS (SELECT 1 FROM public.repaired_stock_documents r WHERE r.tenant_id = NEW.tenant_id AND r.document_id = NEW.id) THEN p.repaired
                   ELSE p.balance - p.returned - p.repaired END) THEN
                RAISE EXCEPTION 'goods back from the customer, repaired goods and production goods are taken each on their own' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_check_stock_origin() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_stock_origin AFTER INSERT OR UPDATE ON inventory_documents DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.doc_type IN ('QC_DISPOSITION', 'REWORK_POSTING', 'MAT_TRANSFER', 'LOT_SPLIT')) EXECUTE FUNCTION eora_check_stock_origin();

            CREATE INDEX inventory_documents_rework_idx ON inventory_documents (tenant_id, source_id) WHERE doc_type = 'REWORK_POSTING';

            -- W-7: who posted a repair of this lot or of a lot it was split from (without a lot: of the item in the plant)
            CREATE OR REPLACE FUNCTION eora_repair_posters(p_plant uuid, p_item uuid, p_lot uuid) RETURNS SETOF uuid
            LANGUAGE sql STABLE SET search_path = '' AS $fn$
              WITH RECURSIVE line (lot_id) AS (
                SELECT p_lot WHERE p_lot IS NOT NULL
                UNION
                SELECT g.from_lot_id FROM line
                  JOIN public.genealogy_edges g ON g.tenant_id = (SELECT c.tenant FROM ctx_api.context() c) AND g.to_lot_id = line.lot_id
                  JOIN public.inventory_documents gd ON gd.tenant_id = g.tenant_id AND gd.id = g.document_id AND gd.doc_type = 'LOT_SPLIT')
              SELECT DISTINCT d.posted_by FROM public.inventory_movements m
                JOIN public.inventory_documents d ON d.tenant_id = m.tenant_id AND d.id = m.document_id AND d.doc_type = 'REWORK_POSTING'
               WHERE m.tenant_id = (SELECT c.tenant FROM ctx_api.context() c) AND m.item_id = p_item AND m.movement_code = 'REWORK_OUT'
                 AND (m.lot_id IN (SELECT line.lot_id FROM line) OR (p_lot IS NULL AND m.lot_id IS NULL AND d.plant_id = p_plant))
            $fn$;
            REVOKE ALL ON FUNCTION eora_repair_posters(uuid, uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_repair_posters(uuid, uuid, uuid) TO eora_app;

            -- what a rework order has repaired so far (reversed results do not count)
            CREATE OR REPLACE FUNCTION eora_rework_posted(p_order uuid) RETURNS numeric LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT coalesce(-sum(m.qty_signed), 0) FROM public.inventory_documents d
                JOIN public.inventory_movements m ON m.tenant_id = d.tenant_id AND m.document_id = d.id AND m.movement_code = 'REWORK_OUT'
               WHERE d.tenant_id = (SELECT c.tenant FROM ctx_api.context() c) AND d.source_type = 'rework_order' AND d.source_id = p_order
                 AND d.doc_type = 'REWORK_POSTING' AND d.status = 'POSTED'
            $fn$;
            REVOKE ALL ON FUNCTION eora_rework_posted(uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_rework_posted(uuid) TO eora_app;

            -- REWORK stock of one origin on a line that no open rework order asks for yet
            CREATE OR REPLACE FUNCTION eora_rework_free(p_location uuid, p_item uuid, p_lot uuid, p_customer_return boolean) RETURNS numeric
            LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT (CASE WHEN p_customer_return THEN p.returned ELSE p.balance - p.returned END)
                     - coalesce((SELECT sum(o.qty - public.eora_rework_posted(o.id)) FROM public.rework_orders o
                                  WHERE o.tenant_id = (SELECT c.tenant FROM ctx_api.context() c) AND o.status = 'OPEN' AND o.location_id = p_location AND o.item_id = p_item
                                    AND o.lot_id IS NOT DISTINCT FROM p_lot AND o.customer_return = p_customer_return), 0)
                FROM public.eora_stock_pools(p_location, p_item, p_lot, 'REWORK') p
            $fn$;
            REVOKE ALL ON FUNCTION eora_rework_free(uuid, uuid, uuid, boolean) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_rework_free(uuid, uuid, uuid, boolean) TO eora_app;

            CREATE OR REPLACE FUNCTION eora_guard_rework_order() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              a uuid := (SELECT c.actor FROM ctx_api.context() c);
            BEGIN
              IF a IS NULL THEN
                RAISE EXCEPTION 'no signed actor context' USING ERRCODE = '42501';
              END IF;
              IF TG_OP = 'INSERT' THEN
                IF NOT public.eora_actor_may('production.rework.create', NEW.plant_id) THEN
                  RAISE EXCEPTION 'a rework order is made by repair, production or quality of its plant' USING ERRCODE = '42501';
                END IF;
                IF NEW.status <> 'OPEN' OR NOT EXISTS (SELECT 1 FROM public.locations l WHERE l.tenant_id = NEW.tenant_id AND l.id = NEW.location_id AND l.location_type = 'NG_AREA') THEN
                  RAISE EXCEPTION 'a rework order opens on stock of an NG area' USING ERRCODE = '23514';
                END IF;
                IF NEW.qty > public.eora_rework_free(NEW.location_id, NEW.item_id, NEW.lot_id, NEW.customer_return) THEN
                  RAISE EXCEPTION 'a rework order takes at most the REWORK stock no other order asks for' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
              END IF;
              IF (NEW.tenant_id, NEW.id, NEW.plant_id, NEW.rwo_no, NEW.item_id, NEW.lot_id, NEW.location_id, NEW.qty, NEW.customer_return, NEW.note)
                 IS DISTINCT FROM (OLD.tenant_id, OLD.id, OLD.plant_id, OLD.rwo_no, OLD.item_id, OLD.lot_id, OLD.location_id, OLD.qty, OLD.customer_return, OLD.note) THEN
                RAISE EXCEPTION 'a rework order keeps what it repairs' USING ERRCODE = '23514';
              END IF;
              IF NOT coalesce(CASE OLD.status || '>' || NEW.status
                   WHEN 'OPEN>COMPLETED' THEN public.eora_rework_posted(NEW.id) = NEW.qty
                   WHEN 'COMPLETED>OPEN' THEN public.eora_rework_posted(NEW.id) < NEW.qty
                   WHEN 'OPEN>CANCELLED' THEN NEW.cancelled_by = a AND NEW.cancelled_at = pg_catalog.now()
                   ELSE false END, false) THEN
                RAISE EXCEPTION 'a % rework order does not become % now', pg_catalog.lower(OLD.status), pg_catalog.lower(NEW.status) USING ERRCODE = '23514';
              END IF;
              IF NEW.status = 'CANCELLED' AND NOT public.eora_actor_may('production.rework.create', NEW.plant_id) THEN
                RAISE EXCEPTION 'a rework order is cancelled by who may make one in its plant' USING ERRCODE = '42501';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_rework_order() FROM PUBLIC;
            CREATE TRIGGER guard_rework_order BEFORE INSERT OR UPDATE ON rework_orders FOR EACH ROW EXECUTE FUNCTION eora_guard_rework_order();

            CREATE OR REPLACE FUNCTION eora_guard_rework_document() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF TG_OP = 'UPDATE' THEN
                IF (NEW.source_type, NEW.source_id) IS DISTINCT FROM (OLD.source_type, OLD.source_id) THEN
                  RAISE EXCEPTION 'a rework posting keeps its order' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
              END IF;
              IF NOT public.eora_actor_may('production.rework.post', NEW.plant_id) THEN
                RAISE EXCEPTION 'a rework posting is made by repair or production of its plant' USING ERRCODE = '42501';
              END IF;
              IF NEW.status <> 'POSTED' OR NEW.requested_by IS NOT NULL OR NEW.source_type IS DISTINCT FROM 'rework_order'
                 OR NOT EXISTS (SELECT 1 FROM public.rework_orders o WHERE o.tenant_id = NEW.tenant_id AND o.id = NEW.source_id AND o.plant_id = NEW.plant_id AND o.status = 'OPEN') THEN
                RAISE EXCEPTION 'a rework posting is made directly, for an open rework order of its plant' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_rework_document() FROM PUBLIC;
            CREATE TRIGGER guard_rework BEFORE INSERT OR UPDATE ON inventory_documents
              FOR EACH ROW WHEN (NEW.doc_type = 'REWORK_POSTING') EXECUTE FUNCTION eora_guard_rework_document();

            -- the repair result as a whole (W-4): out of its order's REWORK stock, Good to the QC area again, Reject with its
            -- reason to the NG area, never more than the order, marked with the origin of its order
            CREATE OR REPLACE FUNCTION eora_check_rework_posting() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              o record;
            BEGIN
              IF NEW.status <> 'POSTED' OR (TG_OP = 'UPDATE' AND OLD.status = 'POSTED') THEN
                RETURN NULL;
              END IF;
              SELECT * INTO o FROM public.rework_orders r WHERE r.tenant_id = NEW.tenant_id AND r.id = NEW.source_id;
              IF EXISTS (SELECT 1 FROM public.inventory_movements m JOIN public.locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id
                          WHERE m.tenant_id = NEW.tenant_id AND m.document_id = NEW.id AND NOT coalesce(
                            m.item_id = o.item_id AND m.lot_id IS NOT DISTINCT FROM o.lot_id
                            AND (m.run_id, m.wo_id, m.schedule_line_id, m.replacement_obligation_id, m.measurement_method, m.measured_qty, m.measurement_evidence)
                                IS NOT DISTINCT FROM (NULL::uuid, NULL::uuid, NULL::uuid, NULL::uuid, NULL::text, NULL::numeric, NULL::text)
                            AND CASE
                              WHEN m.movement_code = 'REWORK_OUT' THEN m.qty_signed < 0 AND m.location_id = o.location_id AND m.stock_status = 'REWORK' AND m.reason_code IS NULL
                              WHEN m.stock_status = 'PENDING_QC' THEN m.qty_signed > 0 AND l.location_type = 'QC_AREA' AND m.reason_code IS NULL
                              ELSE m.qty_signed > 0 AND l.location_type = 'NG_AREA' AND m.stock_status = 'REJECTED'
                                   AND m.reason_code IN ('DIMENSION', 'VISUAL', 'BURR', 'CRACK', 'MATERIAL', 'OTHER') AND (m.reason_code <> 'OTHER' OR m.reason_note IS NOT NULL) END, false))
                 OR public.eora_rework_posted(o.id) > o.qty THEN
                RAISE EXCEPTION 'a rework posting moves its order''s REWORK stock to QC again or to rejected, never more than ordered' USING ERRCODE = '23514';
              END IF;
              IF o.customer_return IS DISTINCT FROM EXISTS (SELECT 1 FROM public.customer_return_dispositions r WHERE r.tenant_id = NEW.tenant_id AND r.document_id = NEW.id)
                 OR o.customer_return IS NOT DISTINCT FROM EXISTS (SELECT 1 FROM public.repaired_stock_documents r WHERE r.tenant_id = NEW.tenant_id AND r.document_id = NEW.id) THEN
                RAISE EXCEPTION 'a rework posting is marked with the origin of its order' USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_check_rework_posting() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER check_rework_posting AFTER INSERT OR UPDATE ON inventory_documents DEFERRABLE INITIALLY DEFERRED
              FOR EACH ROW WHEN (NEW.doc_type = 'REWORK_POSTING') EXECUTE FUNCTION eora_check_rework_posting();

            -- stock in quality that a document put there and that was decided, repaired or moved since: what is left on the
            -- line of the same origin no longer covers it, even when the line holds other goods of the lot
            CREATE OR REPLACE FUNCTION eora_quality_stock_moved_on(p_document uuid) RETURNS boolean LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT EXISTS (
                SELECT 1 FROM (
                  SELECT m.location_id, m.item_id, m.lot_id, m.stock_status, sum(m.qty_signed) AS qty,
                         bool_or(m.movement_code = 'RETURN_FROM_CUSTOMER') OR EXISTS (SELECT 1 FROM public.customer_return_dispositions r WHERE r.tenant_id = m.tenant_id AND r.document_id = p_document) AS is_returned,
                         EXISTS (SELECT 1 FROM public.repaired_stock_documents r WHERE r.tenant_id = m.tenant_id AND r.document_id = p_document) AS is_repaired
                    FROM public.inventory_movements m JOIN public.locations l ON l.tenant_id = m.tenant_id AND l.id = m.location_id AND l.location_type IN ('QC_AREA', 'NG_AREA')
                   WHERE m.tenant_id = (SELECT c.tenant FROM ctx_api.context() c) AND m.document_id = p_document
                     AND m.stock_status IN ('PENDING_QC', 'HOLD', 'REWORK', 'REJECTED')
                   GROUP BY m.tenant_id, m.location_id, m.item_id, m.lot_id, m.stock_status HAVING sum(m.qty_signed) > 0) s
                  CROSS JOIN LATERAL public.eora_stock_pools(s.location_id, s.item_id, s.lot_id, s.stock_status) p
                 WHERE s.qty > CASE WHEN s.is_returned THEN p.returned
                                    WHEN s.is_repaired AND s.stock_status <> 'REWORK' THEN p.repaired
                                    ELSE p.balance - p.returned - p.repaired END)
            $fn$;
            REVOKE ALL ON FUNCTION eora_quality_stock_moved_on(uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_quality_stock_moved_on(uuid) TO eora_app;

            CREATE OR REPLACE FUNCTION eora_guard_quality_reversal() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              -- the reversal's own legs are not written yet
              IF public.eora_quality_stock_moved_on(NEW.reverses_document_id) THEN
                RAISE EXCEPTION 'the stock in quality this document moved was decided, repaired or moved since' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_quality_reversal() FROM PUBLIC;
            CREATE TRIGGER guard_quality_reversal BEFORE UPDATE ON inventory_documents
              FOR EACH ROW WHEN (NEW.doc_type = 'REVERSAL' AND NEW.status = 'POSTED' AND OLD.status <> 'POSTED') EXECUTE FUNCTION eora_guard_quality_reversal();
            SQL);

        $this->patch(false);
    }

    public function down(): void
    {
        // a repair already posted, or stock marked by it, cannot be described by the schema before it
        // the migration owner sees no rows under FORCE ROW LEVEL SECURITY: lift it for this check only (DDL is transactional)
        DB::unprepared('ALTER TABLE rework_orders NO FORCE ROW LEVEL SECURITY');
        $made = DB::selectOne('select 1 as made from rework_orders limit 1') !== null;
        DB::unprepared('ALTER TABLE rework_orders FORCE ROW LEVEL SECURITY');
        if ($made) {
            throw new RuntimeException('Rework orders exist; this migration cannot be rolled back without losing their history.');
        }
        $this->patch(true);
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS guard_quality_reversal ON inventory_documents;
            DROP TRIGGER IF EXISTS check_rework_posting ON inventory_documents;
            DROP TRIGGER IF EXISTS check_stock_origin ON inventory_documents;
            DROP INDEX IF EXISTS inventory_documents_rework_idx;
            DROP FUNCTION IF EXISTS eora_check_stock_origin();
            DROP TRIGGER IF EXISTS guard_rework ON inventory_documents;
            DROP FUNCTION IF EXISTS eora_guard_quality_reversal();
            DROP FUNCTION IF EXISTS eora_quality_stock_moved_on(uuid);
            DROP FUNCTION IF EXISTS eora_check_rework_posting();
            DROP FUNCTION IF EXISTS eora_guard_rework_document();
            DROP TABLE IF EXISTS rework_orders;
            DROP FUNCTION IF EXISTS eora_guard_rework_order();
            DROP FUNCTION IF EXISTS eora_rework_free(uuid, uuid, uuid, boolean);
            DROP FUNCTION IF EXISTS eora_rework_posted(uuid);
            DROP FUNCTION IF EXISTS eora_repair_posters(uuid, uuid, uuid);
            DROP FUNCTION IF EXISTS eora_stock_pools(uuid, uuid, uuid, text, uuid);
            DROP TABLE IF EXISTS repaired_stock_documents;
            DROP FUNCTION IF EXISTS eora_guard_repaired_stock_document();
            SQL);
        foreach (self::PERMISSIONS as [$code]) {
            DB::delete('delete from role_template_permissions where permission_code = ?', [$code]);
            $this->deleteUnused('delete from permissions where code = ?', $code);
        }
        // tenant roles made from the template stay (their members keep access); only an unused template is removed
        DB::delete("delete from role_template_permissions where template_code = 'RPR'");
        $this->deleteUnused('delete from role_templates where code = ?', 'RPR');
    }

    /** Deletes a catalogue row unless a tenant role still names it (as migration 002300). */
    private function deleteUnused(string $sql, string $code): void
    {
        try {
            DB::transaction(fn () => DB::delete($sql, [$code]));
        } catch (QueryException $e) {
            if ($e->getCode() !== '23503') {
                throw $e;
            }
        }
    }

    private function patch(bool $back): void
    {
        foreach ($back ? array_reverse(self::PATCHES) : self::PATCHES as [$function, $from, $to]) {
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
