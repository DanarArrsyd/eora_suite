-- EORA routing approval (doc 26 §2.4a, D-058 D-B2-06/14/15, D-060, D-072). Run by bootstrap.sh as the bootstrap
-- superuser after 40_outbox.sql. Idempotent. The function is owned by the NOLOGIN eora_lifecycle_definer (member of no
-- role; column grants and tenant policies of its own, migration 001300) and executable by eora_app alone (definer
-- allowlist). It is the only path that makes a routing version APPROVED or SUPERSEDED: the
-- version guard trigger (migration 001300) checks current_user = 'eora_lifecycle_definer', which no login role can
-- become. Tables are created by migrations; plpgsql resolves them at call time.
-- Maker ≠ checker (D-060) has one exception, D-167: while single-operator mode is on, the Supervisor may approve their own
-- work; public.eora_note_self_approval (migration 007400) records it and lets the check through, or refuses as before.
\set ON_ERROR_STOP on
SET client_min_messages = warning;
SET log_statement = 'none';

SET ROLE eora_lifecycle_definer;

-- Approves a SUBMITTED routing version for the signed actor and supersedes the version it replaces, in the caller's
-- transaction. Returns the id of the superseded version (or NULL). Error codes (SQLSTATE):
--   EO010 actor lacks master.routing.approve in a scope covering the routing's plant (or no trusted actor/tenant)
--   EO011 the actor prepared or edited this version (maker ≠ checker, SoD-08)
--   EO012 lifecycle: not SUBMITTED, starts in the past, or does not start after the version it would replace
--   EO013 content no longer valid: no operation, no standard yield, a machine outside its operation's work center,
--         or a tool that is not in the routing's plant or not linked to the item
--   P0002 unknown version (also another tenant's: RLS hides it)
-- Both audit events (routing_version.approved, routing_version.superseded) are written here, in the same transaction,
-- with before/after hashes (sha256 of the row's jsonb text); the audit trigger stamps the trusted actor.
CREATE OR REPLACE FUNCTION lifecycle_api.approve_routing_version(version_id uuid)
RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = '' AS $fn$
DECLARE
  ctx_tenant uuid;
  ctx_actor uuid;
  ver record;
  rt record;
  plant_company uuid;
  today date;
  previous record;
  superseded uuid;
  before_row jsonb;
  after_row jsonb;
BEGIN
  -- 1. trusted actor and tenant: the signed context only, never a setting or a parameter
  SELECT c.tenant, c.actor INTO ctx_tenant, ctx_actor FROM ctx_api.context() c;
  IF ctx_tenant IS NULL OR ctx_actor IS NULL THEN
    RAISE EXCEPTION 'no trusted actor' USING ERRCODE = 'EO010';
  END IF;
  SELECT (pg_catalog.now() AT TIME ZONE t.timezone)::date INTO today
    FROM public.tenants t WHERE t.id = ctx_tenant AND t.status = 'ACTIVE';
  IF today IS NULL THEN
    RAISE EXCEPTION 'tenant not active' USING ERRCODE = 'EO010';
  END IF;

  -- 5a. serialize: lock the routing, then the version (re-read after the lock)
  SELECT rv.routing_id INTO rt FROM public.routing_versions rv WHERE rv.id = version_id;
  IF NOT FOUND THEN
    RAISE EXCEPTION 'unknown routing version' USING ERRCODE = 'P0002';
  END IF;
  SELECT r.id, r.plant_id, r.item_id INTO rt FROM public.routings r WHERE r.id = rt.routing_id FOR UPDATE;
  SELECT rv.* INTO ver FROM public.routing_versions rv WHERE rv.id = version_id FOR UPDATE;

  -- 2 + 3. active membership holding master.routing.approve in a scope covering the routing's plant
  SELECT p.company_id INTO plant_company FROM public.plants p WHERE p.id = rt.plant_id;
  IF NOT EXISTS (
    SELECT 1
      FROM public.role_assignments ra
      JOIN public.memberships m ON m.tenant_id = ra.tenant_id AND m.id = ra.membership_id AND m.status = 'ACTIVE' AND m.user_id = ctx_actor
      JOIN public.role_permissions rp ON rp.tenant_id = ra.tenant_id AND rp.role_id = ra.role_id AND rp.permission_code = 'master.routing.approve'
     WHERE ra.revoked_at IS NULL AND ra.valid_from <= pg_catalog.now() AND (ra.valid_until IS NULL OR ra.valid_until > pg_catalog.now())
       AND (ra.scope_type = 'TENANT'
            OR (ra.scope_type = 'COMPANY' AND ra.company_id = plant_company)
            OR (ra.scope_type = 'PLANT' AND ra.plant_id = rt.plant_id))
  ) THEN
    RAISE EXCEPTION 'not allowed to approve this routing' USING ERRCODE = 'EO010';
  END IF;

  -- 4. maker ≠ checker: neither the preparer nor anyone who edited, submitted, withdrew or reopened the version
  IF (CASE WHEN ver.prepared_by = ctx_actor OR EXISTS (
    SELECT 1 FROM public.routing_version_contributors rc WHERE rc.routing_version_id = ver.id AND rc.actor = ctx_actor
  ) THEN NOT public.eora_note_self_approval('routing_version', ver.id) ELSE false END) THEN
    RAISE EXCEPTION 'an author of the version cannot approve it' USING ERRCODE = 'EO011';
  END IF;

  -- 5b. lifecycle validity (no retroactive effectivity, D-B2-14)
  IF ver.status <> 'SUBMITTED' THEN
    RAISE EXCEPTION 'only a submitted version can be approved' USING ERRCODE = 'EO012';
  END IF;
  IF ver.effective_from < today THEN
    RAISE EXCEPTION 'the version would take effect in the past' USING ERRCODE = 'EO012';
  END IF;

  -- content still valid now (machines and dies may have moved since the draft was saved)
  IF ver.standard_yield IS NULL THEN
    RAISE EXCEPTION 'standard yield missing' USING ERRCODE = 'EO013';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM public.routing_operations o WHERE o.routing_version_id = ver.id) THEN
    RAISE EXCEPTION 'a version needs at least one operation' USING ERRCODE = 'EO013';
  END IF;
  IF EXISTS (
    SELECT 1 FROM public.routing_operation_machines om
      JOIN public.routing_operations o ON o.id = om.operation_id
      JOIN public.machines mc ON mc.id = om.machine_id
     WHERE o.routing_version_id = ver.id AND mc.work_center_id <> o.work_center_id
  ) THEN
    RAISE EXCEPTION 'a machine is no longer in its operation''s work center' USING ERRCODE = 'EO013';
  END IF;
  IF EXISTS (
    SELECT 1 FROM public.routing_operation_tools ot
      JOIN public.routing_operations o ON o.id = ot.operation_id
      JOIN public.dies d ON d.id = ot.die_id
     WHERE o.routing_version_id = ver.id
       AND (d.plant_id <> rt.plant_id
            OR NOT EXISTS (SELECT 1 FROM public.die_items di WHERE di.die_id = d.id AND di.item_id = rt.item_id AND di.status = 'ACTIVE'))
  ) THEN
    RAISE EXCEPTION 'a tool is not in the routing''s plant or not linked to the item' USING ERRCODE = 'EO013';
  END IF;

  -- 5c + 6. supersede the approved version this one replaces, then approve (the exclusion constraint guards the result)
  FOR previous IN
    SELECT rv.id, rv.effective_from FROM public.routing_versions rv
     WHERE rv.routing_id = rt.id AND rv.status = 'APPROVED' AND rv.id <> ver.id
       AND (rv.effective_to IS NULL OR rv.effective_to >= ver.effective_from)
     FOR UPDATE
  LOOP
    IF previous.effective_from >= ver.effective_from THEN
      RAISE EXCEPTION 'the new version must start after the version it replaces' USING ERRCODE = 'EO012';
    END IF;
    SELECT pg_catalog.to_jsonb(rv) INTO before_row FROM public.routing_versions rv WHERE rv.id = previous.id;
    UPDATE public.routing_versions
       SET status = 'SUPERSEDED', effective_to = ver.effective_from - 1, superseded_by_version_id = ver.id, superseded_at = pg_catalog.now()
     WHERE id = previous.id;
    SELECT pg_catalog.to_jsonb(rv) INTO after_row FROM public.routing_versions rv WHERE rv.id = previous.id;
    INSERT INTO public.audit_events (tenant_id, action, entity_type, entity_id, plant_id, before_hash, after_hash, detail, correlation_id)
    VALUES (ctx_tenant, 'routing_version.superseded', 'routing_version', previous.id, rt.plant_id,
            pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(before_row::text, 'UTF8')), 'hex'),
            pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(after_row::text, 'UTF8')), 'hex'),
            pg_catalog.jsonb_build_object('supersededBy', ver.id),
            (SELECT c FROM pg_catalog.current_setting('app.correlation_id', true) c WHERE c ~ '^[A-Za-z0-9_-]{8,64}$'));
    superseded := previous.id;
  END LOOP;

  SELECT pg_catalog.to_jsonb(rv) INTO before_row FROM public.routing_versions rv WHERE rv.id = ver.id;
  UPDATE public.routing_versions SET status = 'APPROVED', approved_by = ctx_actor, approved_at = pg_catalog.now() WHERE id = ver.id;
  SELECT pg_catalog.to_jsonb(rv) INTO after_row FROM public.routing_versions rv WHERE rv.id = ver.id;
  INSERT INTO public.audit_events (tenant_id, action, entity_type, entity_id, plant_id, before_hash, after_hash, detail, correlation_id)
  VALUES (ctx_tenant, 'routing_version.approved', 'routing_version', ver.id, rt.plant_id,
          pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(before_row::text, 'UTF8')), 'hex'),
          pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(after_row::text, 'UTF8')), 'hex'),
          CASE WHEN superseded IS NULL THEN '{}'::jsonb ELSE pg_catalog.jsonb_build_object('supersedes', superseded) END,
            (SELECT c FROM pg_catalog.current_setting('app.correlation_id', true) c WHERE c ~ '^[A-Za-z0-9_-]{8,64}$'));

  RETURN superseded;
END
$fn$;

-- Approves a SUBMITTED BOM version for the signed actor and supersedes the version it replaces (doc 26 §2.5, D-078).
-- BOMs are per item and tenant-wide: master.routing.approve in any valid scope suffices (D-078). Same error codes as
-- approve_routing_version; EO013 also for a version without lines or a component chain that reaches the item itself
-- (Option M chains must be acyclic, doc 26 §3 point 8).
CREATE OR REPLACE FUNCTION lifecycle_api.approve_bom_version(version_id uuid)
RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = '' AS $fn$
DECLARE
  ctx_tenant uuid;
  ctx_actor uuid;
  ver record;
  today date;
  previous record;
  superseded uuid;
  before_row jsonb;
  after_row jsonb;
BEGIN
  SELECT c.tenant, c.actor INTO ctx_tenant, ctx_actor FROM ctx_api.context() c;
  IF ctx_tenant IS NULL OR ctx_actor IS NULL THEN
    RAISE EXCEPTION 'no trusted actor' USING ERRCODE = 'EO010';
  END IF;
  SELECT (pg_catalog.now() AT TIME ZONE t.timezone)::date INTO today
    FROM public.tenants t WHERE t.id = ctx_tenant AND t.status = 'ACTIVE';
  IF today IS NULL THEN
    RAISE EXCEPTION 'tenant not active' USING ERRCODE = 'EO010';
  END IF;

  SELECT bv.* INTO ver FROM public.bom_versions bv WHERE bv.id = version_id FOR UPDATE;
  IF NOT FOUND THEN
    RAISE EXCEPTION 'unknown BOM version' USING ERRCODE = 'P0002';
  END IF;

  IF NOT EXISTS (
    SELECT 1
      FROM public.role_assignments ra
      JOIN public.memberships m ON m.tenant_id = ra.tenant_id AND m.id = ra.membership_id AND m.status = 'ACTIVE' AND m.user_id = ctx_actor
      JOIN public.role_permissions rp ON rp.tenant_id = ra.tenant_id AND rp.role_id = ra.role_id AND rp.permission_code = 'master.routing.approve'
     WHERE ra.revoked_at IS NULL AND ra.valid_from <= pg_catalog.now() AND (ra.valid_until IS NULL OR ra.valid_until > pg_catalog.now())
  ) THEN
    RAISE EXCEPTION 'not allowed to approve BOMs' USING ERRCODE = 'EO010';
  END IF;

  IF (CASE WHEN ver.prepared_by = ctx_actor OR EXISTS (
    SELECT 1 FROM public.bom_version_contributors bc WHERE bc.bom_version_id = ver.id AND bc.actor = ctx_actor
  ) THEN NOT public.eora_note_self_approval('bom_version', ver.id) ELSE false END) THEN
    RAISE EXCEPTION 'an author of the version cannot approve it' USING ERRCODE = 'EO011';
  END IF;

  IF ver.status <> 'SUBMITTED' THEN
    RAISE EXCEPTION 'only a submitted version can be approved' USING ERRCODE = 'EO012';
  END IF;
  IF ver.effective_from < today THEN
    RAISE EXCEPTION 'the version would take effect in the past' USING ERRCODE = 'EO012';
  END IF;

  IF NOT EXISTS (SELECT 1 FROM public.bom_lines l WHERE l.bom_version_id = ver.id) THEN
    RAISE EXCEPTION 'a BOM version needs at least one line' USING ERRCODE = 'EO013';
  END IF;
  -- One BOM approval at a time per tenant: the cycle check below reads the approved BOM graph, and two concurrent
  -- approvals (A → B and B → A) must not both pass before seeing each other (READ COMMITTED: statements after the lock
  -- see the other transaction's committed approval).
  PERFORM pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended('eora.bom_graph:' || ctx_tenant::text, 0));

  -- components reachable through the BOMs in force on or after this version's start must never include the item itself;
  -- a superseded version still counts until its effective_to (it is replaced only from the new version's start)
  IF EXISTS (
    WITH RECURSIVE reach(item_id) AS (
      SELECT l.component_item_id FROM public.bom_lines l WHERE l.bom_version_id = ver.id
      UNION
      SELECT l.component_item_id
        FROM reach r
        JOIN public.bom_versions bv ON bv.item_id = r.item_id AND bv.status IN ('APPROVED', 'SUPERSEDED')
                                   AND (bv.effective_to IS NULL OR bv.effective_to >= ver.effective_from)
        JOIN public.bom_lines l ON l.bom_version_id = bv.id
    )
    SELECT 1 FROM reach WHERE reach.item_id = ver.item_id
  ) THEN
    RAISE EXCEPTION 'the components would consume the item itself (a cycle through the BOMs)' USING ERRCODE = 'EO013';
  END IF;

  FOR previous IN
    SELECT bv.id, bv.effective_from FROM public.bom_versions bv
     WHERE bv.item_id = ver.item_id AND bv.status = 'APPROVED' AND bv.id <> ver.id
       AND (bv.effective_to IS NULL OR bv.effective_to >= ver.effective_from)
     FOR UPDATE
  LOOP
    IF previous.effective_from >= ver.effective_from THEN
      RAISE EXCEPTION 'the new version must start after the version it replaces' USING ERRCODE = 'EO012';
    END IF;
    SELECT pg_catalog.to_jsonb(bv) INTO before_row FROM public.bom_versions bv WHERE bv.id = previous.id;
    UPDATE public.bom_versions
       SET status = 'SUPERSEDED', effective_to = ver.effective_from - 1, superseded_by_version_id = ver.id, superseded_at = pg_catalog.now()
     WHERE id = previous.id;
    SELECT pg_catalog.to_jsonb(bv) INTO after_row FROM public.bom_versions bv WHERE bv.id = previous.id;
    INSERT INTO public.audit_events (tenant_id, action, entity_type, entity_id, plant_id, before_hash, after_hash, detail, correlation_id)
    VALUES (ctx_tenant, 'bom_version.superseded', 'bom_version', previous.id, NULL,
            pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(before_row::text, 'UTF8')), 'hex'),
            pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(after_row::text, 'UTF8')), 'hex'),
            pg_catalog.jsonb_build_object('supersededBy', ver.id),
            (SELECT c FROM pg_catalog.current_setting('app.correlation_id', true) c WHERE c ~ '^[A-Za-z0-9_-]{8,64}$'));
    superseded := previous.id;
  END LOOP;

  SELECT pg_catalog.to_jsonb(bv) INTO before_row FROM public.bom_versions bv WHERE bv.id = ver.id;
  UPDATE public.bom_versions SET status = 'APPROVED', approved_by = ctx_actor, approved_at = pg_catalog.now() WHERE id = ver.id;
  SELECT pg_catalog.to_jsonb(bv) INTO after_row FROM public.bom_versions bv WHERE bv.id = ver.id;
  INSERT INTO public.audit_events (tenant_id, action, entity_type, entity_id, plant_id, before_hash, after_hash, detail, correlation_id)
  VALUES (ctx_tenant, 'bom_version.approved', 'bom_version', ver.id, NULL,
          pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(before_row::text, 'UTF8')), 'hex'),
          pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(after_row::text, 'UTF8')), 'hex'),
          CASE WHEN superseded IS NULL THEN '{}'::jsonb ELSE pg_catalog.jsonb_build_object('supersedes', superseded) END,
            (SELECT c FROM pg_catalog.current_setting('app.correlation_id', true) c WHERE c ~ '^[A-Za-z0-9_-]{8,64}$'));

  RETURN superseded;
END
$fn$;

-- Approves a SUBMITTED BOM–routing map revision and supersedes the approved revision of the same version pair (doc 26
-- §2.5, D-079). Permission in a scope covering the routing's plant; maker ≠ checker over every author; both versions
-- APPROVED; every BOM line of the version mapped exactly once (the UNIQUE on map lines forbids twice).
CREATE OR REPLACE FUNCTION lifecycle_api.approve_bom_routing_map(map_id uuid)
RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = '' AS $fn$
DECLARE
  ctx_tenant uuid;
  ctx_actor uuid;
  mp record;
  plant_company uuid;
  previous record;
  superseded uuid;
  before_row jsonb;
  after_row jsonb;
BEGIN
  SELECT c.tenant, c.actor INTO ctx_tenant, ctx_actor FROM ctx_api.context() c;
  IF ctx_tenant IS NULL OR ctx_actor IS NULL THEN
    RAISE EXCEPTION 'no trusted actor' USING ERRCODE = 'EO010';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM public.tenants t WHERE t.id = ctx_tenant AND t.status = 'ACTIVE') THEN
    RAISE EXCEPTION 'tenant not active' USING ERRCODE = 'EO010';
  END IF;

  SELECT m.* INTO mp FROM public.bom_routing_maps m WHERE m.id = map_id FOR UPDATE;
  IF NOT FOUND THEN
    RAISE EXCEPTION 'unknown map' USING ERRCODE = 'P0002';
  END IF;

  SELECT p.company_id INTO plant_company FROM public.plants p WHERE p.id = mp.plant_id;
  IF NOT EXISTS (
    SELECT 1
      FROM public.role_assignments ra
      JOIN public.memberships m ON m.tenant_id = ra.tenant_id AND m.id = ra.membership_id AND m.status = 'ACTIVE' AND m.user_id = ctx_actor
      JOIN public.role_permissions rp ON rp.tenant_id = ra.tenant_id AND rp.role_id = ra.role_id AND rp.permission_code = 'master.routing.approve'
     WHERE ra.revoked_at IS NULL AND ra.valid_from <= pg_catalog.now() AND (ra.valid_until IS NULL OR ra.valid_until > pg_catalog.now())
       AND (ra.scope_type = 'TENANT'
            OR (ra.scope_type = 'COMPANY' AND ra.company_id = plant_company)
            OR (ra.scope_type = 'PLANT' AND ra.plant_id = mp.plant_id))
  ) THEN
    RAISE EXCEPTION 'not allowed to approve this map' USING ERRCODE = 'EO010';
  END IF;

  IF (CASE WHEN mp.prepared_by = ctx_actor OR EXISTS (
    SELECT 1 FROM public.bom_map_contributors mc WHERE mc.map_id = mp.id AND mc.actor = ctx_actor
  ) THEN NOT public.eora_note_self_approval('bom_routing_map', mp.id) ELSE false END) THEN
    RAISE EXCEPTION 'an author of the map cannot approve it' USING ERRCODE = 'EO011';
  END IF;

  IF mp.status <> 'SUBMITTED' THEN
    RAISE EXCEPTION 'only a submitted map can be approved' USING ERRCODE = 'EO012';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM public.bom_versions b WHERE b.id = mp.bom_version_id AND b.status = 'APPROVED')
     OR NOT EXISTS (SELECT 1 FROM public.routing_versions r WHERE r.id = mp.routing_version_id AND r.status = 'APPROVED') THEN
    RAISE EXCEPTION 'approve the BOM version and the routing version first' USING ERRCODE = 'EO012';
  END IF;

  IF EXISTS (
    SELECT 1 FROM public.bom_lines l
     WHERE l.bom_version_id = mp.bom_version_id
       AND NOT EXISTS (SELECT 1 FROM public.bom_routing_map_lines ml WHERE ml.map_id = mp.id AND ml.bom_line_id = l.id)
  ) THEN
    RAISE EXCEPTION 'every BOM line needs an operation' USING ERRCODE = 'EO013';
  END IF;

  FOR previous IN
    SELECT m.id FROM public.bom_routing_maps m
     WHERE m.bom_version_id = mp.bom_version_id AND m.routing_version_id = mp.routing_version_id AND m.status = 'APPROVED' AND m.id <> mp.id
     FOR UPDATE
  LOOP
    SELECT pg_catalog.to_jsonb(m) INTO before_row FROM public.bom_routing_maps m WHERE m.id = previous.id;
    UPDATE public.bom_routing_maps SET status = 'SUPERSEDED', superseded_by_map_id = mp.id, superseded_at = pg_catalog.now() WHERE id = previous.id;
    SELECT pg_catalog.to_jsonb(m) INTO after_row FROM public.bom_routing_maps m WHERE m.id = previous.id;
    INSERT INTO public.audit_events (tenant_id, action, entity_type, entity_id, plant_id, before_hash, after_hash, detail, correlation_id)
    VALUES (ctx_tenant, 'bom_routing_map.superseded', 'bom_routing_map', previous.id, mp.plant_id,
            pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(before_row::text, 'UTF8')), 'hex'),
            pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(after_row::text, 'UTF8')), 'hex'),
            pg_catalog.jsonb_build_object('supersededBy', mp.id),
            (SELECT c FROM pg_catalog.current_setting('app.correlation_id', true) c WHERE c ~ '^[A-Za-z0-9_-]{8,64}$'));
    superseded := previous.id;
  END LOOP;

  SELECT pg_catalog.to_jsonb(m) INTO before_row FROM public.bom_routing_maps m WHERE m.id = mp.id;
  UPDATE public.bom_routing_maps SET status = 'APPROVED', approved_by = ctx_actor, approved_at = pg_catalog.now() WHERE id = mp.id;
  SELECT pg_catalog.to_jsonb(m) INTO after_row FROM public.bom_routing_maps m WHERE m.id = mp.id;
  INSERT INTO public.audit_events (tenant_id, action, entity_type, entity_id, plant_id, before_hash, after_hash, detail, correlation_id)
  VALUES (ctx_tenant, 'bom_routing_map.approved', 'bom_routing_map', mp.id, mp.plant_id,
          pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(before_row::text, 'UTF8')), 'hex'),
          pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(after_row::text, 'UTF8')), 'hex'),
          CASE WHEN superseded IS NULL THEN '{}'::jsonb ELSE pg_catalog.jsonb_build_object('supersedes', superseded) END,
            (SELECT c FROM pg_catalog.current_setting('app.correlation_id', true) c WHERE c ~ '^[A-Za-z0-9_-]{8,64}$'));

  RETURN superseded;
END
$fn$;

-- Validates a SUBMITTED net weight (NW) version for the signed actor (doc 29 §1.5, D-080). Conversion data is per item
-- and tenant-wide: master.conversion.approve in any valid scope. The validated version that would overlap it stays
-- VALIDATED and ends the day before this one starts. Same error codes as approve_routing_version (EO013: no weight).
CREATE OR REPLACE FUNCTION lifecycle_api.validate_item_weight(weight_id uuid)
RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = '' AS $fn$
DECLARE
  ctx_tenant uuid;
  ctx_actor uuid;
  ver record;
  today date;
  previous record;
  replaced uuid;
  before_row jsonb;
  after_row jsonb;
BEGIN
  SELECT c.tenant, c.actor INTO ctx_tenant, ctx_actor FROM ctx_api.context() c;
  IF ctx_tenant IS NULL OR ctx_actor IS NULL THEN
    RAISE EXCEPTION 'no trusted actor' USING ERRCODE = 'EO010';
  END IF;
  SELECT (pg_catalog.now() AT TIME ZONE t.timezone)::date INTO today
    FROM public.tenants t WHERE t.id = ctx_tenant AND t.status = 'ACTIVE';
  IF today IS NULL THEN
    RAISE EXCEPTION 'tenant not active' USING ERRCODE = 'EO010';
  END IF;

  SELECT w.* INTO ver FROM public.item_weights w WHERE w.id = weight_id FOR UPDATE;
  IF NOT FOUND THEN
    RAISE EXCEPTION 'unknown net weight version' USING ERRCODE = 'P0002';
  END IF;

  IF NOT EXISTS (
    SELECT 1
      FROM public.role_assignments ra
      JOIN public.memberships m ON m.tenant_id = ra.tenant_id AND m.id = ra.membership_id AND m.status = 'ACTIVE' AND m.user_id = ctx_actor
      JOIN public.role_permissions rp ON rp.tenant_id = ra.tenant_id AND rp.role_id = ra.role_id AND rp.permission_code = 'master.conversion.approve'
     WHERE ra.revoked_at IS NULL AND ra.valid_from <= pg_catalog.now() AND (ra.valid_until IS NULL OR ra.valid_until > pg_catalog.now())
  ) THEN
    RAISE EXCEPTION 'not allowed to validate conversion data' USING ERRCODE = 'EO010';
  END IF;

  IF (CASE WHEN ver.prepared_by = ctx_actor OR EXISTS (
    SELECT 1 FROM public.item_weight_contributors wc WHERE wc.item_weight_id = ver.id AND wc.actor = ctx_actor
  ) THEN NOT public.eora_note_self_approval('item_weight', ver.id) ELSE false END) THEN
    RAISE EXCEPTION 'an author of the version cannot validate it' USING ERRCODE = 'EO011';
  END IF;

  IF ver.status <> 'SUBMITTED' THEN
    RAISE EXCEPTION 'only a submitted version can be validated' USING ERRCODE = 'EO012';
  END IF;
  IF ver.effective_from < today THEN
    RAISE EXCEPTION 'the version would take effect in the past' USING ERRCODE = 'EO012';
  END IF;
  IF ver.net_weight_kg IS NULL THEN
    RAISE EXCEPTION 'net weight missing' USING ERRCODE = 'EO013';
  END IF;

  FOR previous IN
    SELECT w.id, w.effective_from FROM public.item_weights w
     WHERE w.item_id = ver.item_id AND w.status = 'VALIDATED' AND w.id <> ver.id
       AND (w.effective_to IS NULL OR w.effective_to >= ver.effective_from)
     FOR UPDATE
  LOOP
    IF previous.effective_from >= ver.effective_from THEN
      RAISE EXCEPTION 'the new version must start after the version it replaces' USING ERRCODE = 'EO012';
    END IF;
    SELECT pg_catalog.to_jsonb(w) INTO before_row FROM public.item_weights w WHERE w.id = previous.id;
    UPDATE public.item_weights SET effective_to = ver.effective_from - 1, superseded_by_id = ver.id WHERE id = previous.id;
    SELECT pg_catalog.to_jsonb(w) INTO after_row FROM public.item_weights w WHERE w.id = previous.id;
    INSERT INTO public.audit_events (tenant_id, action, entity_type, entity_id, plant_id, before_hash, after_hash, detail, correlation_id)
    VALUES (ctx_tenant, 'item_weight.ended', 'item_weight', previous.id, NULL,
            pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(before_row::text, 'UTF8')), 'hex'),
            pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(after_row::text, 'UTF8')), 'hex'),
            pg_catalog.jsonb_build_object('replacedBy', ver.id),
            (SELECT c FROM pg_catalog.current_setting('app.correlation_id', true) c WHERE c ~ '^[A-Za-z0-9_-]{8,64}$'));
    replaced := previous.id;
  END LOOP;

  SELECT pg_catalog.to_jsonb(w) INTO before_row FROM public.item_weights w WHERE w.id = ver.id;
  UPDATE public.item_weights SET status = 'VALIDATED', validated_by = ctx_actor, validated_at = pg_catalog.now() WHERE id = ver.id;
  SELECT pg_catalog.to_jsonb(w) INTO after_row FROM public.item_weights w WHERE w.id = ver.id;
  INSERT INTO public.audit_events (tenant_id, action, entity_type, entity_id, plant_id, before_hash, after_hash, detail, correlation_id)
  VALUES (ctx_tenant, 'item_weight.validated', 'item_weight', ver.id, NULL,
          pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(before_row::text, 'UTF8')), 'hex'),
          pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(after_row::text, 'UTF8')), 'hex'),
          CASE WHEN replaced IS NULL THEN '{}'::jsonb ELSE pg_catalog.jsonb_build_object('replaces', replaced) END,
            (SELECT c FROM pg_catalog.current_setting('app.correlation_id', true) c WHERE c ~ '^[A-Za-z0-9_-]{8,64}$'));

  RETURN replaced;
END
$fn$;

-- Validates a SUBMITTED conversion profile version (doc 02 inputs complete for its formula_code, D-080) — same rules as
-- validate_item_weight; EO013 also when the profile is inactive. The inputs CHECK of migration 001500 already holds.
CREATE OR REPLACE FUNCTION lifecycle_api.validate_conversion_profile_version(version_id uuid)
RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = '' AS $fn$
DECLARE
  ctx_tenant uuid;
  ctx_actor uuid;
  ver record;
  today date;
  previous record;
  replaced uuid;
  before_row jsonb;
  after_row jsonb;
BEGIN
  SELECT c.tenant, c.actor INTO ctx_tenant, ctx_actor FROM ctx_api.context() c;
  IF ctx_tenant IS NULL OR ctx_actor IS NULL THEN
    RAISE EXCEPTION 'no trusted actor' USING ERRCODE = 'EO010';
  END IF;
  SELECT (pg_catalog.now() AT TIME ZONE t.timezone)::date INTO today
    FROM public.tenants t WHERE t.id = ctx_tenant AND t.status = 'ACTIVE';
  IF today IS NULL THEN
    RAISE EXCEPTION 'tenant not active' USING ERRCODE = 'EO010';
  END IF;

  SELECT v.* INTO ver FROM public.conversion_profile_versions v WHERE v.id = version_id FOR UPDATE;
  IF NOT FOUND THEN
    RAISE EXCEPTION 'unknown conversion profile version' USING ERRCODE = 'P0002';
  END IF;

  IF NOT EXISTS (
    SELECT 1
      FROM public.role_assignments ra
      JOIN public.memberships m ON m.tenant_id = ra.tenant_id AND m.id = ra.membership_id AND m.status = 'ACTIVE' AND m.user_id = ctx_actor
      JOIN public.role_permissions rp ON rp.tenant_id = ra.tenant_id AND rp.role_id = ra.role_id AND rp.permission_code = 'master.conversion.approve'
     WHERE ra.revoked_at IS NULL AND ra.valid_from <= pg_catalog.now() AND (ra.valid_until IS NULL OR ra.valid_until > pg_catalog.now())
  ) THEN
    RAISE EXCEPTION 'not allowed to validate conversion data' USING ERRCODE = 'EO010';
  END IF;

  IF (CASE WHEN ver.prepared_by = ctx_actor OR EXISTS (
    SELECT 1 FROM public.conversion_profile_version_contributors pc WHERE pc.profile_version_id = ver.id AND pc.actor = ctx_actor
  ) THEN NOT public.eora_note_self_approval('conversion_profile_version', ver.id) ELSE false END) THEN
    RAISE EXCEPTION 'an author of the version cannot validate it' USING ERRCODE = 'EO011';
  END IF;

  IF ver.status <> 'SUBMITTED' THEN
    RAISE EXCEPTION 'only a submitted version can be validated' USING ERRCODE = 'EO012';
  END IF;
  IF ver.effective_from < today THEN
    RAISE EXCEPTION 'the version would take effect in the past' USING ERRCODE = 'EO012';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM public.conversion_profiles p WHERE p.id = ver.profile_id AND p.status = 'ACTIVE') THEN
    RAISE EXCEPTION 'the conversion profile is inactive' USING ERRCODE = 'EO013';
  END IF;

  FOR previous IN
    SELECT v.id, v.effective_from FROM public.conversion_profile_versions v
     WHERE v.profile_id = ver.profile_id AND v.status = 'VALIDATED' AND v.id <> ver.id
       AND (v.effective_to IS NULL OR v.effective_to >= ver.effective_from)
     FOR UPDATE
  LOOP
    IF previous.effective_from >= ver.effective_from THEN
      RAISE EXCEPTION 'the new version must start after the version it replaces' USING ERRCODE = 'EO012';
    END IF;
    SELECT pg_catalog.to_jsonb(v) INTO before_row FROM public.conversion_profile_versions v WHERE v.id = previous.id;
    UPDATE public.conversion_profile_versions SET effective_to = ver.effective_from - 1, superseded_by_id = ver.id WHERE id = previous.id;
    SELECT pg_catalog.to_jsonb(v) INTO after_row FROM public.conversion_profile_versions v WHERE v.id = previous.id;
    INSERT INTO public.audit_events (tenant_id, action, entity_type, entity_id, plant_id, before_hash, after_hash, detail, correlation_id)
    VALUES (ctx_tenant, 'conversion_profile_version.ended', 'conversion_profile_version', previous.id, NULL,
            pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(before_row::text, 'UTF8')), 'hex'),
            pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(after_row::text, 'UTF8')), 'hex'),
            pg_catalog.jsonb_build_object('replacedBy', ver.id),
            (SELECT c FROM pg_catalog.current_setting('app.correlation_id', true) c WHERE c ~ '^[A-Za-z0-9_-]{8,64}$'));
    replaced := previous.id;
  END LOOP;

  SELECT pg_catalog.to_jsonb(v) INTO before_row FROM public.conversion_profile_versions v WHERE v.id = ver.id;
  UPDATE public.conversion_profile_versions SET status = 'VALIDATED', validated_by = ctx_actor, validated_at = pg_catalog.now() WHERE id = ver.id;
  SELECT pg_catalog.to_jsonb(v) INTO after_row FROM public.conversion_profile_versions v WHERE v.id = ver.id;
  INSERT INTO public.audit_events (tenant_id, action, entity_type, entity_id, plant_id, before_hash, after_hash, detail, correlation_id)
  VALUES (ctx_tenant, 'conversion_profile_version.validated', 'conversion_profile_version', ver.id, NULL,
          pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(before_row::text, 'UTF8')), 'hex'),
          pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(after_row::text, 'UTF8')), 'hex'),
          CASE WHEN replaced IS NULL THEN '{}'::jsonb ELSE pg_catalog.jsonb_build_object('replaces', replaced) END,
            (SELECT c FROM pg_catalog.current_setting('app.correlation_id', true) c WHERE c ~ '^[A-Za-z0-9_-]{8,64}$'));

  RETURN replaced;
END
$fn$;

REVOKE ALL ON ALL FUNCTIONS IN SCHEMA lifecycle_api FROM PUBLIC;

RESET ROLE;

-- the signed context (doc 25 §5.5): the definer reads actor and tenant itself
GRANT USAGE ON SCHEMA ctx_api TO eora_lifecycle_definer;
GRANT EXECUTE ON FUNCTION ctx_api.context() TO eora_lifecycle_definer;

GRANT USAGE ON SCHEMA lifecycle_api TO eora_app;
GRANT EXECUTE ON FUNCTION lifecycle_api.approve_routing_version(uuid) TO eora_app;
GRANT EXECUTE ON FUNCTION lifecycle_api.approve_bom_version(uuid) TO eora_app;
GRANT EXECUTE ON FUNCTION lifecycle_api.approve_bom_routing_map(uuid) TO eora_app;
GRANT EXECUTE ON FUNCTION lifecycle_api.validate_item_weight(uuid) TO eora_app;
GRANT EXECUTE ON FUNCTION lifecycle_api.validate_conversion_profile_version(uuid) TO eora_app;
