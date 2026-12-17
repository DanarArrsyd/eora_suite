<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Single-operator mode for the Supervisor (A19, doc 55, D-167).
 *
 * - `single_operator_mode_changes`: the per-tenant switch as an append-only history; the latest row is the state, none
 *   means off. Only a holder of the built-in role SUP at tenant scope switches it, in their own name, with a reason
 *   (`eora_guard_single_operator_mode`); the API adds the step-up code, the audit event and the notifications (S-1).
 * - One rule for every second-person check except SoD-06 (S-8): `eora_self_approval_ok()` is true while the switch is on
 *   and the signed actor holds role SUP (code and template SUP, never a tenant-made role, S-4) at tenant scope.
 *   `eora_note_self_approval(subject, id)` is called only where the decider is the author: it records the
 *   self-approval in `self_approvals` and lets the check through, or returns false and the check refuses as before.
 *   `eora_self_exempt(user)` is the side-effect-free form for checks evaluated per row (SoD-01).
 * - The checks are patched in place (asserted exactly once each, restored by down()): inventory requests (adjustment, reversal, opening balance, return to sender, WO close
 *   exception), period close and reopen, material returns, MPS approval and its supersede, QC release out of policy and
 *   SoD-01, reconciliation cases, replacement cancellations, the unplanned-output review and the work order release.
 *   Each patched condition evaluates the author comparison first (CASE), so a self-approval is recorded only when the
 *   decider is the author; any other refusal in the same statement rolls the record back with the transaction.
 * - Master data approval (`lifecycle_api`, D-128 (2)) calls the same function from `database/bootstrap/50_lifecycle.sql`;
 *   this migration grants its definer what the function reads and writes.
 * - The three CHECK constraints that repeated "decider ≠ author" lose that part; their guard triggers keep it, with the
 *   exception above. SoD-06 (`eora_guard_role_assignment`) is untouched.
 */
return new class extends Migration
{
    private const string NOTE = 'public.eora_note_self_approval';

    /** [function, original text, replacement] patched in place (asserted exactly once), restored by down(). */
    private const array PATCHES = [
        // SoD-02/03, D-143, D-152 RTS, WO close exception: inventory requests decided by a second person
        ['eora_guard_inventory_document()',
            'IF NEW.decided_by IS NULL OR NEW.decided_by <> a OR a = OLD.requested_by THEN',
            'IF NEW.decided_by IS NULL OR NEW.decided_by <> a OR (CASE WHEN a = OLD.requested_by THEN NOT '.self::NOTE."('inventory_document', NEW.id) ELSE false END) THEN", ],
        // D-102 (1)(2): period close and reopen
        ['eora_guard_inventory_period()',
            'IF NEW.closed_by IS DISTINCT FROM a OR a = OLD.close_requested_by OR NEW.closed_at IS NULL',
            'IF NEW.closed_by IS DISTINCT FROM a OR (CASE WHEN a = OLD.close_requested_by THEN NOT '.self::NOTE."('inventory_period', NEW.id) ELSE false END) OR NEW.closed_at IS NULL", ],
        ['eora_guard_inventory_period()',
            'OR a = OLD.reopen_requested_by OR NEW.reopened_at IS NULL THEN',
            'OR (CASE WHEN a = OLD.reopen_requested_by THEN NOT '.self::NOTE."('inventory_period', NEW.id) ELSE false END) OR NEW.reopened_at IS NULL THEN", ],
        // SoD-04: a material return is received or refused by materials, not by who asked for it
        ['eora_guard_material_document()',
            "ELSIF NEW.decided_by IS DISTINCT FROM a OR a = OLD.requested_by OR NOT public.eora_actor_may('materials.return.post', NEW.plant_id) THEN",
            'ELSIF NEW.decided_by IS DISTINCT FROM a OR (CASE WHEN a = OLD.requested_by THEN NOT '.self::NOTE."('inventory_document', NEW.id) ELSE false END) OR NOT public.eora_actor_may('materials.return.post', NEW.plant_id) THEN", ],
        // SoD-07: MPS approval, and the supersede it triggers
        ['eora_guard_mps_version()',
            '(NEW.approved_by IS DISTINCT FROM a OR a IN (OLD.calculated_by, OLD.submitted_by)',
            '(NEW.approved_by IS DISTINCT FROM a OR (CASE WHEN a IN (OLD.calculated_by, OLD.submitted_by)', ],
        ['eora_guard_mps_version()',
            'OR EXISTS (SELECT 1 FROM public.mps_planned_orders o WHERE o.tenant_id = NEW.tenant_id AND o.mps_version_id = NEW.id AND o.adjusted_by = a)) THEN',
            'OR EXISTS (SELECT 1 FROM public.mps_planned_orders o WHERE o.tenant_id = NEW.tenant_id AND o.mps_version_id = NEW.id AND o.adjusted_by = a) THEN NOT '.self::NOTE."('mps_version', NEW.id) ELSE false END)) THEN", ],
        ['eora_guard_mps_version()',
            'AND a NOT IN (s.calculated_by, s.submitted_by)',
            'AND (public.eora_self_approval_ok() OR a NOT IN (s.calculated_by, s.submitted_by))', ],
        ['eora_guard_mps_version()',
            'AND NOT EXISTS (SELECT 1 FROM public.mps_contributors k WHERE k.tenant_id = s.tenant_id AND k.mps_version_id = s.id AND k.user_id = a)) THEN',
            'AND (public.eora_self_approval_ok() OR NOT EXISTS (SELECT 1 FROM public.mps_contributors k WHERE k.tenant_id = s.tenant_id AND k.mps_version_id = s.id AND k.user_id = a))) THEN', ],
        // D-113 (3)(4)(5): a QC release out of policy and its reversal
        ['eora_guard_qc_document()',
            "IF NEW.status NOT IN ('POSTED', 'REJECTED') OR NEW.decided_by IS DISTINCT FROM a OR a = OLD.requested_by",
            "IF NEW.status NOT IN ('POSTED', 'REJECTED') OR NEW.decided_by IS DISTINCT FROM a OR (CASE WHEN a = OLD.requested_by THEN NOT ".self::NOTE."('inventory_document', NEW.id) ELSE false END)", ],
        // SoD-01: who reported the output does not decide its quality, unless it is the Supervisor in the mode (noted by the API)
        ['eora_check_qc_disposition()',
            'WHERE od.posted_by IN (NEW.requested_by, NEW.posted_by))',
            'WHERE od.posted_by IN (NEW.requested_by, NEW.posted_by) AND NOT public.eora_self_exempt(od.posted_by))', ],
        ['eora_check_qc_disposition()',
            'AND od.posted_by IN (NEW.requested_by, NEW.posted_by)) THEN',
            'AND od.posted_by IN (NEW.requested_by, NEW.posted_by) AND NOT public.eora_self_exempt(od.posted_by)) THEN', ],
        // SoD-05: a reconciliation case
        ['eora_guard_recon_case_update()',
            "IF NOT public.eora_actor_may('recon.case.approve', NEW.plant_id) OR a = OLD.explained_by THEN",
            "IF NOT public.eora_actor_may('recon.case.approve', NEW.plant_id) OR (CASE WHEN a = OLD.explained_by THEN NOT ".self::NOTE."('recon_case', NEW.id) ELSE false END) THEN", ],
        // D-152 R-5: a replacement cancellation, decided or refused
        ['eora_guard_replacement_obligation()',
            "OR OLD.cancel_requested_by IS NULL OR a = OLD.cancel_requested_by OR NOT public.eora_actor_may('delivery.replacement.approve', NEW.plant_id)",
            'OR OLD.cancel_requested_by IS NULL OR (CASE WHEN a = OLD.cancel_requested_by THEN NOT '.self::NOTE."('replacement_obligation', NEW.id) ELSE false END) OR NOT public.eora_actor_may('delivery.replacement.approve', NEW.plant_id)", ],
        ['eora_guard_replacement_obligation()',
            "IF a = OLD.cancel_requested_by OR NOT public.eora_actor_may('delivery.replacement.approve', NEW.plant_id)",
            'IF (CASE WHEN a = OLD.cancel_requested_by THEN NOT '.self::NOTE."('replacement_obligation', NEW.id) ELSE false END) OR NOT public.eora_actor_may('delivery.replacement.approve', NEW.plant_id)", ],
        // D-162: the review of output reported without a work order
        ['eora_guard_unplanned_report()',
            'IF NEW.reviewed_by IS DISTINCT FROM a OR NEW.reviewed_at IS NULL OR a = OLD.reported_by',
            'IF NEW.reviewed_by IS DISTINCT FROM a OR NEW.reviewed_at IS NULL OR (CASE WHEN a = OLD.reported_by THEN NOT '.self::NOTE."('unplanned_output_report', NEW.id) ELSE false END)", ],
        // D-109, D-125: a work order (manual or from a planned order) released by a second person
        ['eora_guard_work_order()',
            'IF NEW.released_by IS DISTINCT FROM a OR a = OLD.submitted_by THEN',
            'IF NEW.released_by IS DISTINCT FROM a OR (CASE WHEN a = OLD.submitted_by THEN NOT '.self::NOTE."('work_order', NEW.id) ELSE false END) THEN", ],
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE single_operator_mode_changes (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid PRIMARY KEY DEFAULT uuidv7(),
              enabled boolean NOT NULL,
              reason text NOT NULL CHECK (char_length(btrim(reason)) BETWEEN 3 AND 500),
              changed_by uuid NOT NULL,
              changed_at timestamptz NOT NULL DEFAULT pg_catalog.now()
            );
            CREATE INDEX single_operator_mode_changes_latest_idx ON single_operator_mode_changes (tenant_id, changed_at DESC, id DESC);
            ALTER TABLE single_operator_mode_changes ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON single_operator_mode_changes TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            CREATE POLICY lifecycle_definer ON single_operator_mode_changes TO eora_lifecycle_definer
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT ON single_operator_mode_changes TO eora_app;
            GRANT SELECT (tenant_id, id, enabled, changed_at) ON single_operator_mode_changes TO eora_lifecycle_definer;
            CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON single_operator_mode_changes FOR EACH ROW EXECUTE FUNCTION eora_append_only();

            CREATE TABLE self_approvals (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid PRIMARY KEY DEFAULT uuidv7(),
              subject_type text NOT NULL CHECK (subject_type ~ '^[a-z][a-z_]{0,63}$'),
              subject_id uuid NOT NULL,
              actor uuid NOT NULL,
              recorded_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
              UNIQUE (tenant_id, subject_type, subject_id, actor, recorded_at)
            );
            CREATE INDEX self_approvals_subject_idx ON self_approvals (tenant_id, subject_id);
            CREATE INDEX self_approvals_time_idx ON self_approvals (tenant_id, recorded_at DESC);
            ALTER TABLE self_approvals ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON self_approvals TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            CREATE POLICY lifecycle_definer ON self_approvals TO eora_lifecycle_definer
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT ON self_approvals TO eora_app;
            GRANT INSERT (tenant_id, subject_type, subject_id, actor) ON self_approvals TO eora_lifecycle_definer;
            CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON self_approvals FOR EACH ROW EXECUTE FUNCTION eora_append_only();

            -- S-4: the built-in role SUP (code and template), never a tenant-made role with the same permissions
            CREATE POLICY lifecycle_definer ON roles TO eora_lifecycle_definer
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT (tenant_id, id, code, template_code) ON roles TO eora_lifecycle_definer;

            CREATE OR REPLACE FUNCTION eora_single_operator_on() RETURNS boolean LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT coalesce((SELECT s.enabled FROM public.single_operator_mode_changes s
                                WHERE s.tenant_id = (SELECT c.tenant FROM ctx_api.context() c)
                                ORDER BY s.changed_at DESC, s.id DESC LIMIT 1), false)
            $fn$;

            -- S-1, S-4: an active member holding role SUP at tenant scope in the signed tenant
            CREATE OR REPLACE FUNCTION eora_is_supervisor(p_user uuid) RETURNS boolean LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT EXISTS (
                SELECT 1 FROM public.role_assignments ra
                  JOIN public.memberships m ON m.tenant_id = ra.tenant_id AND m.id = ra.membership_id AND m.status = 'ACTIVE' AND m.user_id = p_user
                  JOIN public.roles r ON r.tenant_id = ra.tenant_id AND r.id = ra.role_id AND r.code = 'SUP' AND r.template_code = 'SUP'
                 WHERE ra.tenant_id = (SELECT c.tenant FROM ctx_api.context() c) AND ra.scope_type = 'TENANT'
                   AND ra.revoked_at IS NULL AND ra.valid_from <= pg_catalog.now() AND (ra.valid_until IS NULL OR ra.valid_until > pg_catalog.now()))
            $fn$;

            -- S-2, S-8: the one rule behind every second-person check except SoD-06
            CREATE OR REPLACE FUNCTION eora_self_approval_ok() RETURNS boolean LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT public.eora_single_operator_on() AND public.eora_is_supervisor((SELECT c.actor FROM ctx_api.context() c))
            $fn$;

            -- the side-effect-free form for checks evaluated per row: $1 is the signed actor and may approve their own work
            CREATE OR REPLACE FUNCTION eora_self_exempt(p_user uuid) RETURNS boolean LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT p_user IS NOT DISTINCT FROM (SELECT c.actor FROM ctx_api.context() c) AND public.eora_self_approval_ok()
            $fn$;

            -- S-3: called where the decider is the author; records the self-approval and lets the check through, or refuses
            CREATE OR REPLACE FUNCTION eora_note_self_approval(p_subject text, p_id uuid) RETURNS boolean LANGUAGE plpgsql VOLATILE SET search_path = '' AS $fn$
            BEGIN
              IF NOT public.eora_self_approval_ok() THEN
                RETURN false;
              END IF;
              INSERT INTO public.self_approvals (tenant_id, subject_type, subject_id, actor)
              VALUES ((SELECT c.tenant FROM ctx_api.context() c), p_subject, p_id, (SELECT c.actor FROM ctx_api.context() c))
              ON CONFLICT DO NOTHING;
              RETURN true;
            END
            $fn$;

            CREATE OR REPLACE FUNCTION eora_guard_single_operator_mode() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            DECLARE
              a uuid := (SELECT c.actor FROM ctx_api.context() c);
            BEGIN
              IF a IS NULL THEN
                RAISE EXCEPTION 'no signed actor context' USING ERRCODE = '42501';
              END IF;
              IF NEW.changed_by IS DISTINCT FROM a OR NEW.changed_at IS DISTINCT FROM pg_catalog.now() THEN
                RAISE EXCEPTION 'the switch is changed in the actor''s own name, now' USING ERRCODE = '42501';
              END IF;
              IF NOT public.eora_is_supervisor(a) THEN
                RAISE EXCEPTION 'single-operator mode is switched by a Supervisor of the whole tenant' USING ERRCODE = '42501';
              END IF;
              -- one change at a time per tenant, each a real change
              PERFORM pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended('single_operator_mode:' || NEW.tenant_id::text, 0));
              IF NEW.enabled = public.eora_single_operator_on() THEN
                RAISE EXCEPTION 'single-operator mode is already %', CASE WHEN NEW.enabled THEN 'on' ELSE 'off' END USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER guard_single_operator_mode BEFORE INSERT ON single_operator_mode_changes FOR EACH ROW EXECUTE FUNCTION eora_guard_single_operator_mode();

            CREATE OR REPLACE FUNCTION eora_guard_self_approval() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF NEW.actor IS DISTINCT FROM (SELECT c.actor FROM ctx_api.context() c) OR NEW.recorded_at IS DISTINCT FROM pg_catalog.now()
                 OR NOT public.eora_self_approval_ok() THEN
                RAISE EXCEPTION 'a self-approval is recorded by the Supervisor in single-operator mode, as it happens' USING ERRCODE = '42501';
              END IF;
              RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER guard_self_approval BEFORE INSERT ON self_approvals FOR EACH ROW EXECUTE FUNCTION eora_guard_self_approval();

            REVOKE ALL ON FUNCTION eora_single_operator_on(), eora_is_supervisor(uuid), eora_self_approval_ok(), eora_self_exempt(uuid),
              eora_note_self_approval(text, uuid), eora_guard_single_operator_mode(), eora_guard_self_approval() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION eora_single_operator_on(), eora_is_supervisor(uuid), eora_self_approval_ok(), eora_self_exempt(uuid),
              eora_note_self_approval(text, uuid) TO eora_app, eora_lifecycle_definer;

            -- the decider ≠ author part moves to the guard triggers (with the S-2 exception); the rest of each check stays
            ALTER TABLE mps_versions DROP CONSTRAINT mps_versions_check5;
            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_decided_check;
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_decided_check CHECK (status <> 'CLOSED' OR (decided_by IS NOT NULL AND decided_at IS NOT NULL));
            ALTER TABLE replacement_obligations DROP CONSTRAINT replacement_obligations_check2;
            ALTER TABLE replacement_obligations ADD CONSTRAINT replacement_obligations_check2
              CHECK (status <> 'CANCELLED' OR (cancel_decided_by IS NOT NULL AND cancel_requested_by IS NOT NULL));
            SQL);

        $this->patch(false);
    }

    public function down(): void
    {
        // Rollback plan: rerun db-bootstrap from the previous commit too, or the lifecycle_api approvals (50_lifecycle.sql)
        // call the dropped eora_note_self_approval. Self-approved records would break the restored constraints: added NOT
        // VALID, as the history stays.
        $this->patch(true);
        DB::unprepared(<<<'SQL'
            ALTER TABLE replacement_obligations DROP CONSTRAINT replacement_obligations_check2;
            ALTER TABLE replacement_obligations ADD CONSTRAINT replacement_obligations_check2
              CHECK (status <> 'CANCELLED' OR (cancel_decided_by IS NOT NULL AND cancel_requested_by IS NOT NULL AND cancel_decided_by <> cancel_requested_by)) NOT VALID;
            ALTER TABLE recon_cases DROP CONSTRAINT recon_cases_decided_check;
            ALTER TABLE recon_cases ADD CONSTRAINT recon_cases_decided_check
              CHECK (status <> 'CLOSED' OR (decided_by IS NOT NULL AND decided_at IS NOT NULL AND decided_by <> explained_by)) NOT VALID;
            ALTER TABLE mps_versions ADD CONSTRAINT mps_versions_check5
              CHECK (approved_by IS NULL OR (approved_by <> calculated_by AND approved_by <> submitted_by)) NOT VALID;

            DROP TABLE self_approvals;
            DROP TABLE single_operator_mode_changes;
            DROP FUNCTION eora_guard_self_approval();
            DROP FUNCTION eora_guard_single_operator_mode();
            DROP FUNCTION eora_note_self_approval(text, uuid);
            DROP FUNCTION eora_self_exempt(uuid);
            DROP FUNCTION eora_self_approval_ok();
            DROP FUNCTION eora_is_supervisor(uuid);
            DROP FUNCTION eora_single_operator_on();
            REVOKE SELECT (tenant_id, id, code, template_code) ON roles FROM eora_lifecycle_definer;
            DROP POLICY lifecycle_definer ON roles;
            SQL);
    }

    private function patch(bool $back): void
    {
        $definitions = [];
        $order = $back ? array_reverse(self::PATCHES) : self::PATCHES;
        foreach ($order as [$function, $from, $to]) {
            [$find, $replace] = $back ? [$to, $from] : [$from, $to];
            $definitions[$function] ??= (string) DB::selectOne('select pg_get_functiondef(?::regprocedure) as d', [$function])->d;
            if (substr_count($definitions[$function], $find) !== 1) {
                throw new RuntimeException("Cannot patch {$function}: the expected text is not there exactly once.");
            }
            $definitions[$function] = str_replace($find, $replace, $definitions[$function]);
        }
        foreach ($definitions as $definition) {
            // the definitions come from the database itself (pg_get_functiondef), changed only by the constant texts above
            DB::connection()->getPdo()->exec($definition);
        }
    }
};
