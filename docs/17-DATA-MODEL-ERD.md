# 17 — Conceptual ERD and Logical Data Model

Logical model only — **not a migration**. Physical types, indexes and partitioning are finalized at Foundation after approval. All tenant-owned tables follow ADR-0001: `id` (UUIDv7/ULID) PK, `tenant_id NOT NULL`, `UNIQUE (tenant_id, id)`, composite FKs `(tenant_id, x_id)`, RLS enabled and forced, audit columns `created_at, created_by, updated_at, updated_by, version`.

## 1. Conceptual ERD (domains)
```mermaid
erDiagram
  TENANT ||--o{ COMPANY : owns
  COMPANY ||--o{ PLANT : operates
  PLANT ||--o{ WAREHOUSE : has
  WAREHOUSE ||--o{ LOCATION : has
  PLANT ||--o{ WORK_CENTER : has
  WORK_CENTER ||--|| LOCATION : "MAT_AT_PROD location"
  TENANT ||--o{ MEMBERSHIP : grants
  USER ||--o{ MEMBERSHIP : holds
  MEMBERSHIP ||--o{ ROLE_ASSIGNMENT : scoped
  CUSTOMER ||--o{ CUSTOMER_PO : issues
  CUSTOMER_PO ||--o{ CUSTOMER_PO_LINE : contains
  CUSTOMER_PO_LINE ||--|| SO_LINE : "mapped to (D-034)"
  SALES_ORDER ||--o{ SO_LINE : contains
  SO_LINE ||--o{ DELIVERY_SCHEDULE_LINE : "scheduled / called off by"
  FORECAST ||--o{ DEMAND_CONSUMPTION : "consumed by"
  DELIVERY_SCHEDULE_LINE ||--o{ DEMAND_CONSUMPTION : consumes
  ITEM ||--o{ BOM_VERSION : has
  ITEM ||--o{ ROUTING_VERSION : has
  ITEM ||--o{ CONVERSION_PROFILE : has
  WORK_ORDER }o--|| ITEM : produces
  WORK_ORDER ||--o{ WO_DEMAND_LINK : fulfils
  WORK_ORDER ||--o{ PRODUCTION_RUN : "executed by"
  ITEM ||--o{ LOT : "tracked as"
  LOT ||--o{ LOT : "split into (remnant)"
  INVENTORY_DOCUMENT ||--|{ INVENTORY_MOVEMENT : "has legs"
  INVENTORY_MOVEMENT }o--|| LOT : moves
  INVENTORY_MOVEMENT }o--|| LOCATION : at
  STOCK_BALANCE }o--|| LOT : projects
  STOCK_ALLOCATION }o--|| STOCK_BALANCE : reserves
  PRODUCTION_RUN ||--o{ INVENTORY_DOCUMENT : "posts (issue/posting/return)"
  INVENTORY_DOCUMENT ||--o{ GENEALOGY_EDGE : creates
  GENEALOGY_EDGE }o--|| LOT : from
  GENEALOGY_EDGE }o--|| LOT : to
  INSPECTION_LOT }o--|| LOT : inspects
  INSPECTION_LOT ||--o{ QC_DISPOSITION : has
  SHIPMENT ||--|{ SHIPMENT_LINE : contains
  SHIPMENT_LINE }o--|| DELIVERY_SCHEDULE_LINE : fulfils
  RECON_SCOPE ||--o{ VARIANCE_RESULT : calculates
  VARIANCE_RESULT ||--o| RECON_CASE : triggers
  RECON_CASE ||--o{ APPROVAL_REQUEST : needs
  INVENTORY_DOCUMENT ||--o{ OUTBOX_EVENT : emits
  OUTBOX_EVENT ||--o{ INBOX_NOTIFICATION : "fans out to"
```

## 2. Logical tables by domain

### Core / tenancy / security
| Table | Key columns | Notes |
|---|---|---|
| `tenants` | id, code, status, plan, timezone (default Asia/Jakarta), data_region, default_locale (`en`/`id`, D-170; set by `eora:tenant:language`) | **not** RLS-scoped; platform table |
| `companies` | tenant_id, id, legal_name | |
| `plants` | tenant_id, id, company_id, code, timezone, shift_calendar_id | |
| `warehouses`, `locations` | tenant_id, id, plant_id, `location_type` (ADR-0002 §3), work_center_id nullable | virtual locations seeded per plant — **implemented M2 step 1 (migration `000900`)**: `warehouses.warehouse_type` RAW_MATERIAL/FINISHED_GOODS/GENERAL, status; locations of a warehouse share its plant (composite FK); `V_*` = code, no warehouse, always active, created by an AFTER INSERT trigger on `plants`; codes immutable |
| `work_centers`, `machines`, `dies` | tenant_id, id, plant_id, die stroke counters | **implemented M2 step 1b (migration `001000`)**: `work_centers.work_center_type` (tenant code), `available_hours_per_shift` (NULL = not configured, D-046 warning-only); one `MAT_AT_PROD` location per work center (`locations.work_center_id`, trigger, code `MAP-<wc>`) instead of a `mat_at_prod_location_id` column; machines in one work center of the same plant (composite FK), `stroke_counter`; dies DIE/JIG/FIXTURE, `UNIQUE (tenant_id, code)`, cavities, `stroke_life`, `current_strokes`, status ACTIVE/INACTIVE/MAINTENANCE |
| `users` | id, display_name, locale + locale_set_at (empty = follows the tenant's default, D-170), email_display | global profile only; login identity (normalized email, account status) and credentials live in `auth.identities`, reachable only through reviewed definer functions — never by the business runtime role (doc 25 §2.1–§2.2, proposed) |
| `memberships` | tenant_id, id, user_id, status | user ↔ tenant |
| `roles`, `permissions`, `role_permissions` | tenant_id (roles), permission key | permission catalogue global; + `role_templates`, `role_template_permissions` (global, read-only) — M1 step 5 |
| `role_assignments` | tenant_id, membership_id, role_id, scope_type (`TENANT/COMPANY/PLANT` in B1; `warehouse/work_center` with B2), typed scope columns `company_id`, `plant_id` (D-B1-02, composite FKs), valid_from, valid_until, granted_by, grant_reason, revoked_at, revoked_by, revoke_reason | data scope (doc 18); revocation keeps the row |
| `approval_policies`, `approval_requests`, `approval_steps` | tenant_id, entity_type, action, threshold, approver_role, sod_rule | |
| `audit_events` | tenant_id, id, occurred_at, actor, action, entity_type, entity_id, plant_id, before_hash, after_hash, detail (jsonb, ids/codes only, ≤ 4 KB), correlation_id, ip_hash, user_agent_hash | append-only; actor/time stamped by the database from the signed context (M1 step 7a) |
| `inventory_periods` | tenant_id, plant_id, period, status | **implemented M3 step 1 (migration `002200`)**: period = first day of the month, OPEN/CLOSING/CLOSED, close request + close actors, reopen reason; `UNIQUE (tenant_id, plant_id, period)` (M3-D8) |
| `shift_calendars`, `shifts` | tenant_id, start/end local time, crosses_midnight | `production_date` rule |
| `shift_weekday_times` | tenant_id, shift_id, iso_weekday 1–7, starts_at, ends_at, break_minutes, generated crosses_midnight | **D-142, migration `2026_11_27_005500`**: a shift's times per weekday (C-1) with break (C-2); a shift with rows runs only on those weekdays, without rows every day on its own times; `UNIQUE (tenant_id, shift_id, iso_weekday)`, break < length; insert/delete only before the version starts (or in the version's own transaction); versions not yet started may be deleted (cascade), exceptions changed only for today onward |

### Master data
`items (type: RAW, SEMI_FINISHED, FINISHED, SCRAP, CONSUMABLE; base_uom; lot_controlled; inspection_required)`, `uoms`, `uom_conversions (item-specific, versioned)`, `material_specs (grade, thickness_mm, width_mm, density_g_cm3, nominal)`, `bom_versions/lines`, `routing_versions/operations (standard_yield SY, version, effective_from)`, `item_weights (NW, version)`, `conversion_profiles (item_id, input_form SHEET|COIL, inputs JSONB validated by formula_code schema, status DRAFT|VALIDATED|RETIRED, version, effective_from, validated_by)`, `customers`, `customer_items (customer part ↔ item)`.
**Implemented M2 step 2a (migration `001100`):** `uoms` per tenant (class, decimals fixed; starter KG 3 dp, PCS 0, SHEET 0 per tenant), `items` (M2-D4 code, base unit fixed, `incoming_release_required` D-062, drawing no/rev, status ACTIVE/INACTIVE/OBSOLETE, prefix + trigram indexes), `material_specs` (one per item), `uom_conversions` (item-specific, one factor per unordered unit pair per day, inclusive ranges + `btree_gist` exclusion, closed once, never back-dated), `die_items` (parts per stroke, status).
**Implemented M2 step 2b (migration `001200`):** `customers`, `suppliers` (separate masters, fixed codes, status), `customer_items` (customer part no → one item on every day: inclusive ranges + exclusion constraint; a new mapping closes the open one; identity and dates fixed after closing; drawing revision and status editable).
**Implemented M2 step 3a (migration `001300`):** `process_types` (tenant catalogue, category TRANSFORMATION/INSPECTION/HANDLING), `routings` (plant + item + code, PRIMARY/ALTERNATE, one active primary per item and plant), `routing_versions` (DRAFT/SUBMITTED/REJECTED/APPROVED/SUPERSEDED, inclusive effective range, standard yield 0 < SY ≤ 1, preparer/approver, exclusion constraint over approved/superseded ranges), `routing_operations` (op_seq unique per version, process type, work center, setup/cycle `numeric`, cycle basis, count point, tooling flag), `routing_operation_machines` (machine in the operation's work center, one preferred), `routing_operation_tools` (die of the routing's plant linked to the item), `routing_operation_inspections`. Content changes only while DRAFT (triggers); approval/supersession only through `lifecycle_api.approve_routing_version`.

**D-130 (migration `004600`).** A routing operation holds either its legacy `std_cycle_seconds` or `std_good_output_per_hour numeric(11,3)`. A good-output rate must be positive and applies to items with base unit PCS. The operation remains part of its immutable approved routing version. The down migration restores the former schema when all operations have a legacy cycle. Once a rate-only operation exists, PostgreSQL refuses the rollback because there is no legacy value to restore.

**D-132 (migration `004800`).** `routing_versions.paired_item_id` and `pairs_per_sheet` define an optional second, lot-controlled semi-finished PCS item on the primary routing. `mrp_orders.paired_routing_version_id` preserves the pair definition in the plan. The released WO uses its approved routing version to identify both outputs and computes sheet quantity exactly. Each posted side has its own lot, with links from both to the same measured input movements. **D-164 (migration `007600`):** `pairs_per_sheet` reads "pieces per side per cycle" — per sheet for SHEET input, per stroke for a coil (one raw material in KG, its BOM line holding the KG of one stroke); WO material = `qty ÷ pieces per side per cycle` sheets, or that many strokes × KG per stroke. **D-164 (migration `007700`):** both outputs are semi-finished or both finished. `mps_planned_orders.paired_mps_item_id` and `paired_routing_version_id` mark an order that makes two parts, `qty` pieces of each in whole cycles; it stands on the item that has the routing and its pegs cover demand of both. `daily_recovery_plans` is unique per work order and item, so the plans of both parts may point to the one work order that makes them, and a plan may point to the released work order Generate SPK made for it.

**Implemented M2 step 4a (migration `001400`):** `bom_versions` (per item, tenant-wide; same lifecycle and exclusion constraint as routing versions), `bom_lines` (line_no unique per version, component ≠ item, `gross_qty_per numeric(18,6)` in the line's material UOM, `scrap_allowance` 0 ≤ x < 1, `conversion_profile_id` reserved for step 5, `line_purpose`), `bom_routing_maps` (item + plant + BOM version + routing + routing version + revision; composite FKs force one item; one APPROVED per pair), `bom_routing_map_lines` (each BOM line once, FKs inside the pair, cascade from draft edits), `bom_version_contributors`, `bom_map_contributors`. New unique targets: `routings (tenant_id, id, item_id)`, `routing_versions (tenant_id, id, routing_id)`, `routing_operations (tenant_id, id, routing_version_id)`.
**Implemented M2 step 5a (migration `001500`, D-080):** `item_weights` (NW kg/pc per counted FINISHED/SEMI_FINISHED item, versioned: DRAFT/SUBMITTED/REJECTED/VALIDATED/RETIRED, inclusive range, exclusion constraint over VALIDATED/RETIRED ranges, `superseded_by_id` when a successor ends it, `retired_by/at`), `conversion_profiles` (one per (part `item_id`, material `input_item_id`) pair, `input_form` SHEET|COIL from the material's base unit class, ACTIVE/INACTIVE), `conversion_profile_versions` (`formula_code` SHEET_V1|COIL_V1 matching the form, `inputs` jsonb `{key: {value, unit}}` checked by `eora_conversion_inputs_ok` — known keys, fixed units, value rules, complete unless DRAFT; same lifecycle and constraint as `item_weights`), `item_weight_contributors`, `conversion_profile_version_contributors`. `bom_lines.conversion_profile_id` → `conversion_profiles (tenant_id, id, input_item_id)` with the component, plus a trigger that the profile's part is the BOM's item. Validation only through `lifecycle_api.validate_item_weight` / `validate_conversion_profile_version`.
**Implemented M2 step 6a (migration `001600`, ADR-0017, D-081):** `import_jobs` (template + version + file SHA-256 + storage key; RESERVED/VALIDATING/VALIDATED/SUBMITTED/COMMITTING/COMMITTED/REJECTED/FAILED with `failure_code`; `retry_of_job_id`, `root_job_id`; uploader/submitter/committer; row counts; worker lease `locked_by`, `lease_until`, `claim_generation`; partial unique index = one active-or-committed job per (tenant, template, version, file)), `import_rows` (staged row data jsonb, VALID/ERROR/SKIPPED/COMMITTED, errors, created record), `import_source_rows` (ledger, `UNIQUE (tenant_id, root_job_id, row_no)`), `import_job_chunks` (`UNIQUE (job_id, chunk_no)`). Forced RLS on all four; job identity fixed and finished jobs final (trigger). *D-159 (migration `007200`):* failure code `TOO_MANY_ROWS` for a file above `eora.import.max_rows` (default 20,000), decided before anything is staged.

### Demand
`sales_order_headers (customer, status, revision)`, `sales_order_lines (demand_id, item, ordered_qty, uom, status derived, revision)`, `po_so_links (customer_po_line → so_line, UNIQUE per po_line)` — D-030/D-034 (logical only; no migration).
`delivery_schedule_lines (so_line, schedule_type CUSTOMER_SCHEDULE|KANBAN_RELEASE|MANUAL, source_document_type, source_document_no, source_line_ref, requirement_date, required_qty, uom, revision, status, superseded_by)` — UNIQUE (so_line, source_document_no, source_line_ref, revision); replaces the former `demand_releases → po_line` (D-034). Fulfilment via `shipment_lines.schedule_line_id` (immutable after posting, D-038); allocation via `stock_allocations.demand_type = SCHEDULE_LINE`. `schedule_reallocations (from_line, to_line, qty, uom, reason, actor, created_at, revision)` — audited mapping of outstanding only (D-038). `demand_exceptions (type REVISION_MAPPING_AMBIGUOUS|FORECAST_MATCH_UNCERTAIN|BLANKET_EXCEEDED, refs, status, owner)`. Blanket SO line keeps `blanket_qty` with revision history (D-039). `business_calendars (plant, timezone, week_start, shift calendar)` drives buckets (D-041). All logical only; no migration.
`customer_po_headers (revision)`, `customer_po_lines (qty, due_date, status, revision)` — source documents only, never netted. `forecasts (item, bucket_start, qty, version)`, `demand_consumptions (forecast_id ↔ schedule_line_id, qty)` — BR-DEM-08.

### Planning / Production
`mps_versions (plant, horizon, bucket, status DRAFT|SUBMITTED|APPROVED|SUPERSEDED)`, `mps_lines (item, bucket, demand, available, scheduled_supply, net_requirement)`, `mps_requirement_pegs (mps_line → schedule_line | forecast line, qty; UNIQUE per mps_version+item+bucket+pegged line, BR-DEM-12)`, `planned_orders (mps_line, qty, due, status)`, `material_requirements (planned_order, material item, qty material UOM)` — added by D-031 (logical only; no migration).
`work_orders (item, qty, status, snapshot ids: bom_version, routing_version, conversion_profile_version, sy_version, nw_version)`, `wo_demand_links`, `production_runs (wo, work_center, machine, die, shift_id, production_date, operator, status, strokes_start/end)`, `run_measurements (run, lot, method, scale_id, gross, tare, net, counted_qty, evidence_file)`.

### Inventory ledger (authoritative)
| Table | Columns | Constraints |
|---|---|---|
| `lots` | tenant_id, id, item_id, lot_no, parent_lot_id, origin (`RECEIPT/OUTPUT/SPLIT/OPENING`; OPENING = opening balance at go-live, D-143, migration `005600`), actual properties JSONB (mill cert thickness/width/weight), status flags | `UNIQUE (tenant_id, item_id, lot_no)` ; **implemented M3 step 1 (migration `002200`)**: internal `lot_no` + optional `supplier_lot_no` (M3-D3), split lot on its parent's item (composite FK), counters `lot_counters (item, YYMM)`; items without lot control have no lots (M3-D4) |
| `inventory_documents` | tenant_id, id, doc_type (`RM_RECEIPT, MAT_ISSUE, CUSTODY_ACCEPT, MAT_RETURN, LOT_SPLIT, PRODUCTION_POSTING, QC_DISPOSITION, FG_RECEIPT, PICK, SHIPMENT, SCRAP_DISPOSITION, REWORK_POSTING, STOCK_ADJUSTMENT, REVERSAL`), doc_no, status, plant_id, effective_date, production_date, shift_id, posted_at, posted_by, idempotency_key, reverses_document_id, correction_of_document_id, source_ref (type,id) | `UNIQUE (tenant_id, idempotency_key)`, `UNIQUE (tenant_id, doc_type, doc_no)` |

**A17 PR-1 (migration `007900`, D-165):** `rework_orders` (tenant_id, plant_id, rwo_no, item_id, lot_id?, location_id, qty, customer_return, status `OPEN/COMPLETED/CANCELLED`, note, cancel fields) — results are `REWORK_POSTING` documents with `source_type = rework_order`; `repaired_stock_documents` (tenant_id, document_id) marks repair results and later QC decisions, transfers and splits of repaired stock. Both with forced RLS. **PR-2 (migration `008000`):** doc type and movement code `FG_RECALL`; no new table.

**M3 step 1 (migration `002200`, D-096):** the tables above exist with forced RLS and composite tenant FKs. Additions to this list: doc type `INCOMING_RELEASE` (D-062 status change `BLOCKED → UNRESTRICTED`) and `MAT_TRANSFER` (D-048); document statuses `DRAFT, SUBMITTED, REJECTED, POSTED, REVERSED` with request/decision columns for second-person approval (D-060) and `request` jsonb for the requested lines; a posted document changes only `POSTED → REVERSED` (trigger) and is reversed at most once (partial unique index); `stock_balances` has a surrogate id and `UNIQUE NULLS NOT DISTINCT` over the balance key (lot NULL for items without lot control) and refuses virtual locations (trigger); movements keep `entered_qty`, `entered_uom_id`, `uom_conversion_id` when posted in another unit (M3-D5); `document_counters (plant, doc_type, year)` (D-049) and `idempotency_records (key, command, request_hash, response)` (ADR-0014 §4). Runtime grants: movements and genealogy INSERT only; balances UPDATE (qty) only. Checked by the database (triggers, at commit where the whole posting is needed): maker ≠ checker for adjustments, reversals, closed-period corrections and period close/reopen; poster = signed actor; legs only with their posting; conservation per item/lot/unit; every physical leg moves its balance and every balance equals its legs; D-084 code per document type; lot control, base unit, unit decimals and conversion in force; reversal = exact negation; split parent → child with genealogy. `PRODUCTION_POSTING`, `SCRAP_DISPOSITION` and `REWORK_POSTING` are refused until their run/variance checks arrive with production (M4).
| `inventory_movements` | tenant_id, id, document_id, leg_no, movement_code (D-084, system catalogue doc 04), reverses_movement_id, plant_id, location_id, item_id, lot_id, stock_status, ownership, uom_id, qty_signed NUMERIC(20,6), measurement_method, run_id, wo_id | append-only (no UPDATE/DELETE grant); partition by month (when volume justifies) |
| `stock_balances` | tenant_id, plant_id, location_id, item_id, lot_id, stock_status, ownership, uom_id, qty, version | PK = balance key; `CHECK (qty >= 0)`; physical locations only |
| `stock_allocations` | tenant_id, id, balance key, demand_type (`WO`,`SCHEDULE_LINE`,`REPLACEMENT`), demand_id, qty, status | Σ active ≤ on-hand (service-enforced under lock) |
| `genealogy_edges` | tenant_id, id, from_lot_id, to_lot_id, document_id, run_id, qty_from, uom_from, qty_to, uom_to | multi-lot, multi-WO |
| `stock_counts`, `stock_count_lines` | snapshot qty, counted qty, blind flag | |

### Quality / Warehouse / Delivery
`inspection_lots (lot_id, qty, status)`, `inspection_results (inspection_lot_id, characteristic, measured_value, result)`, `qc_dispositions (inspection_lot_id, outcome, qty, defect_code, document_id)`, `quality_holds (lot_id, reason, raised_by, released_by)`, `handling_units (fg lot, qty, label_no)`, `pick_lists/pick_lines`, `packing_records`, `delivery_orders/lines (schedule_line_id)`, `shipments`, `shipment_lines (schedule_line_id, schedule_revision, lot_id, qty, uom, document_id)` — **corrected 2026-10-09**: the former `po_line_id, release_id` columns contradicted D-034; fulfilment references the Delivery Schedule Line and its revision only (D-038), `delivery_confirmations (shipment_id, pod_at, received_qty, signer, evidence_file)` — POD is a document fact, not a ledger movement.

### Production reconciliation
| Table | Columns | Notes |
|---|---|---|
| `recon_scopes` | tenant_id, id, scope_type (`RUN, WO, LOT`), scope_id, status | |
| `variance_results` | tenant_id, id, scope_id, indicator (`GYV, PVS, UMV`), calc_version, status (`NOT_CALCULABLE, PROVISIONAL, FINAL`), value NUMERIC(20,6), value_pct, unit, inputs_snapshot JSONB (C, T unrounded, G, NR, NJ, O, S, D, CP/SY/NW versions), missing_inputs[], tolerance_applied, breach, calculated_at | append new version, never update value in place |
| `recon_cases` | tenant_id, id, case_type (`VARIANCE_BREACH, UNMEASURED_CONSUMPTION, CUSTODY_DISCREPANCY, COUNT_VARIANCE`), scope_id, status (doc 16 §7), owner, due_date, cause_code, resolution_type | **Built M5 step 7 (migration 005700, D-144):** plant_id, case_no `RC-<plant>-<year>-NNNN`, case_type `UNMEASURED_CONSUMPTION` (others added with their steps), status (doc 16 §7 values, opened `REQUIRED`), work_order_id, run_id, document_id (one case per posting and type), summary; tenant RLS; SELECT/INSERT only until step 9 adds the workflow. |
| `recon_case_evidence` | case_id, file_id, measurement refs | |
| `variance_results` | **Built M5 step 8 (migration 005800):** plant_id, scope_type `POSTING`, document_id, work_order_id, run_id, version_no (append-only), formula_code, profile_version_id, inputs (snapshot), t_raw / t, accounted, good, gyv / gyv_pct, e_raw / e, pvs / pvs_pct, ckg, scrap_kg, umv / umv_pct, gyv/pvs/umv_status (NOT_CALCULABLE / PROVISIONAL; FINAL in step 9), missing (per indicator), over_reported + reason | SELECT/INSERT only |
| `recon_cases` workflow | **Built M5 step 9b (migration 006000):** status + `EXPLAINED`; resolution_type, explanation, evidence, adjustment_document_id (POSTED stock adjustment, required for ACTUAL_MATERIAL_LOSS_CONFIRMED), explained_by/at, decided_by/at (≠ explained_by), reject_reason; update guard for the steps | column UPDATE grant |
| `recon_settings` + WO scope | **Built M5 step 9a (migration 005900):** `recon_settings` one row per tenant (gyv_abs_pcs + gyv_pct, umv_abs_kg + umv_pct — pairs or none —, scale_resolution_kg default 0.1); `item_plan_parameters` + gyv/umv tolerance pairs; `variance_results` scope `WORK_ORDER` (document/run null, FINAL allowed, gyv_breach / umv_breach); `recon_cases` type `VARIANCE_BREACH` with variance_result_id, one open per WO | |

### Eventing / exchange
`outbox_events (tenant_id, id, source, event_type, aggregate_type, aggregate_id, payload, occurred_at, status PENDING|CLAIMED|DONE|DEAD, claim_token, claimed_until, attempts, max_attempts, next_attempt_at, last_error_code, dispatched_at, dead_at)` (M1 step 7b), `processed_events (consumer, event_id)`, `inbox_notifications (tenant_id, user_id, event_id, severity, action_required, deep_link, read_at, UNIQUE(user_id,event_id))`, `push_subscriptions`, `import_jobs/import_rows`, `export_jobs`, `documents/files (storage_key tenant-prefixed, sha256)`.

### Read models (rebuildable, Analytics-owned)
`rm_conversion_view (per lot: on-hand, CP status, est pcs range)`, `pending_qc_aging`, `daily_fg_receipt (production_date, shift)`, `daily_delivery_outstanding`, `material_variance_summary`, `flow_strip_snapshot (scope, stage, qty, uom, as_of)`. Each row carries `as_of` and source high-water mark (last ledger movement id).

> **2026-10-09 (D-053, review status):** B1 tenancy/identity refinements are in doc 25 (architecture review); B2 master-data and routing additions — `routings` header, `process_types`, operation machines/tools/inspections, `die_items`, effective ranges, BOM–routing map per version pair, and the B6 `consumption_line_allocations` entity (one consume leg per lot per posting allocated to several WO material lines; BR-OUT-01 unchanged; owner-approved direction) — are in doc 26 (planning only). Both are PROPOSED and not part of the approved logical model until the owner approves them.

### M4 as built (D-107..D-118, migrations 002600..003500)
Physical tables of the thin flow; all tenant-scoped with forced RLS on the signed context and composite tenant FKs (§3).
- `sales_order_headers` → `sales_order_lines` (one demand identity per line, customer part, UOM, plant) → `delivery_schedule_lines` (requirement date, qty, status Draft/Firm/Partially fulfilled/Fulfilled/Cancelled; composite FK `(tenant, so_line, uom, plant)` keeps the line's UOM and plant) — 002600, D-108.
- `work_orders` (manual WO, reason, optional `schedule_line_id` pegging, BOM/routing/net-weight snapshot ids at release, `closed_by`/`closed_at` with CHECK = CLOSED) → `work_order_materials` (required qty per BOM line) — 002700, 003400, D-109, D-117.
- `spk_headers` / `spk_lines` (SPK per Line, D-138, migration 005200): one SPK per plant + work center + production date (one DRAFT and one RELEASED at a time; revisions chain by `previous_id`), lines = released / in-production WO + routing operation of its snapshot on that line + active machine of the line + optional plant shift + planned qty + priority + setup / QC sample minutes. `spk_no` `SPK-{company}-{DDMMYY}-{0001}` from `daily_lot_counters` (namespace `SPK-{company}`) at release. Forced RLS; guards on status moves, writer permission and line rules. Never posts stock.
- `spk_generated_orders` (Generate SPK, D-139, migration 005300): one row per work order Generate SPK made (`plant_id`, `work_order_id` unique, `production_date`, `generated_by` = the signed actor holding `production.spk.create`); a WO with `reason_code = 'SPK'` must have it at commit and never changes reason; the WO guard lets `generated_by` release it alone (exception to D-109). `plants.spk_ot_limit_hours` (0 < h ≤ 24, NULL = no limit) flags proposed overtime per machine and day.
- `production_runs` (one WO at one work center, Open → Closed/Cancelled) — 002900, D-111; one open run per SPK line key — 008600, D-172. Production postings, QC dispositions, FG receipts, picks, shipments and WO close exceptions are `inventory_documents` types with their legs in `inventory_movements` (doc 04 rows 3–14); `genealogy_edges` link input lots to output lots.
- `stock_allocations` (row 2 of doc 04, demand = schedule line) and `inventory_movements.schedule_line_id` (staged and shipped quantities per line) — 003200, D-115.
- `customer_returns` (shipment, customer, item, reason per `CUSTOMER_RETURN` document), `replacement_obligations` (one per return: owed quantity, need date, status, cancellation request and decision) and `customer_return_dispositions` (QC decisions on returned goods, R-10) — 2026_12_12_006600, D-152. Allocations with demand type `REPLACEMENT` and `inventory_movements.replacement_obligation_id` (instead of `schedule_line_id`, never both) serve an obligation — 2026_12_12_006700, D-152. `mps_demands.replacement_obligation_id` (kind `REPLACEMENT`) — 2026_12_12_006800. A return to sender has no table of its own: an `inventory_documents` request (`RETURN_TO_SENDER`) whose source is the supplier or customer it goes to, with its receipt number in `request` — 2026_12_12_006900.
- `unplanned_output_reports` (A15, D-162): one per unplanned work order — plant, `UPO-` number, work center, run, production posting, reason (doc 49 U-6), production date, review due date, reporter, Idempotency-Key and request hash, review status / reviewer / time / note; the reporter writes it with its posting in one request, a reviewer other than the reporter decides it once.
- `shipment_details` (vehicle, driver per shipment document) — 003300, D-116.
- No table for the lot trace (D-118): it reads `lots`, `genealogy_edges`, `inventory_documents` and `inventory_movements`.

### M5 as built (D-120.., migrations 003600..)
- `item_plan_parameters` (one per item + plant: production/purchase lead time in working days, safety stock in base unit, NULL = NOT CONFIGURED, lot policy) — 003600, D-121.
- `supplier_inbound_lines` (`INB-` number, supplier, item, plant, qty, expected date, cancel with reason) and `inbound_receipts` (the posted RM receipt document → the line it was received against; received qty and status are derived from posted receipts) — 003600, D-087, D-121.
- `forecast_versions` (`FC-` number, customer + plant, DRAFT → ACTIVE → SUPERSEDED, one active per customer + plant) and `forecast_lines` (customer part, item, ISO week Monday, qty; consumption derived on read) — 003700, D-122.
- `schedule_reallocations` (superseded schedule line → successor, qty, reason; Σ ≤ the old outstanding) and `delivery_schedule_lines.superseded_by` for revisions — 003700, D-122.
- `mps_versions` (`MPS-` number per plant, 12 ISO weeks from the plan date's Monday, DRAFT → SUBMITTED → APPROVED → SUPERSEDED, SUBMITTED → DRAFT on return, DRAFT → CANCELLED; one open and one approved per plant; `input_fingerprint`; SoD CHECK approver ≠ calculator/submitter) with the rows of a calculation: `mps_items` (on hand, out-of-scope allocation, safety stock or NULL, Pending QC shown, lead time), `mps_demands` (FIRM schedule line / FORECAST line, due and original date), `mps_supplies` (QC_RELEASED / WORK_ORDER, dated), `mps_buckets` (opening, firm, forecast, receipts, planned, closing per week), `mps_planned_orders` (calc vs plan qty/due, start, warnings, adjust reason), `mps_pegs` (planned order → demand, NULL = safety stock), `mps_capacity` (work center × week load, available NULL = not configured), `mps_contributors` (everyone who calculated, submitted or adjusted the version, insert-only by trigger; SoD reads it) — 003800, D-123. Rows change only while their version is a DRAFT (guard), deleted child-first on recalculation. Balances shown on the version page follow the planned orders as adjusted (a negative closing = a shortage the adjustment left).
- `mrp_runs` (`MRP-` number, plant, the approved MPS it came from, plan date, horizon) with insert-only rows written in the run's own transaction: `mrp_items` (MAKE/BUY, low-level code, on hand, committed to released WOs, safety stock, lead time), `mrp_requirements` (parent order × BOM line, due on the parent's start, base unit), `mrp_supplies` (INBOUND line / WORK_ORDER remaining, dated), `mrp_orders` (MAKE planned work orders from the MPS or the explosion, BOM version; BUY shortage lines with need = due and order-by = start), `mrp_pegs` — 003900, D-124.
- `work_orders.mrp_order_id` (the planned order it was released from, reason `PLANNED`; one live WO per planned order and per MPS planned order across runs; item and source fixed) and semi-finished work orders — 004000, D-125.

### A22 PR-1 as built (D-173, migration 008700)
- `item_stages` (part, step key → the semi-finished item its good output becomes; made at the approval of the routing, never changed).
- `work_order_stages` (the counted processes of a released work order: number, routing operation, work center, output item, none for the last; written once by the release). A work order without rows works as before.
- `work_order_materials.stage_id` (which process uses the material) and `production_runs.stage_id` (which process the run makes).
- `count_differences` (one per posting that found it: work order, process, item, quantity; cause, note, who and when filled in later, row version). The quantity equals what the posting shows, checked at commit.

### A22 PR-2 as built (D-173, D-174, migration 008800)
- `work_order_stages.planned_qty`, `from_stock_qty` (what each process has to make, and what of its input comes from a rack; written by the release, checked at commit; empty on older rows) and `work_order_materials.pieces_per_sheet` (whole sheets; the need may be 0).
- `work_order_needs` (view, the reader's own rows): everything a released work order must be issued, material lines and leftovers. Leftovers are those its release planned with and those it put away itself while its next process still has to work on them, so nobody else plans with them. Daily Recovery, the Control Tower and the shop floor read it.
- `mrp_order_stages` (insert-only, a child of the run): plan and leftover per process of a planned order.

## 3. Tenant isolation checklist (per table)
1. `tenant_id NOT NULL`, leading column of every index used by queries.
2. Composite FK to every tenant parent.
3. `ENABLE` + `FORCE ROW LEVEL SECURITY` with `tenant_id = (SELECT c.tenant FROM ctx_api.context() c)` for USING and WITH CHECK — signed tenant context (ADR-0001 Amendment 2, D-055); invalid, unset or reset context → NULL → no rows. The GUC form of Amendment 1 is only the documented rollback body.
4. Application role: no table ownership, no BYPASSRLS; ledger tables without UPDATE/DELETE.
5. Included in automated isolation suite (ADR-0001 T-ISO-01..05).

## 4. Genealogy traversal
Backward trace (shipment → material): `shipment_lines.document_id` → movements(lot) → `genealogy_edges` (to_lot = FG lot) recursively → RM lot → receipt document → supplier ref. Forward trace inverse. Implemented as recursive CTE with depth limit and tenant filter; materialized closure table only if performance tests (doc 20 W-09) require.

## 5. Open physical questions (carry from doc 04)
Serial tracking (V2), semi-finished part numbering (decided D-059: Option M default, `<PART>-<STAGE>`), customer-owned/consignment (O-005), retention and data residency (O-008).

## 6. Phase 3.5 — domain coverage, data dictionary, indexing (2026-10-09)
### 6.1 Conceptual domain map (A–J of the Phase 3.5 brief)
```mermaid
flowchart LR
  A[A Tenancy & access] --> B[B Master data]
  B --> C[C Demand] --> D[D Planning]
  B --> D
  D --> E[E Materials] --> H[(H Inventory ledger)]
  D --> F[F Production] --> H
  F --> G[G Quality] --> H
  H --> I[I FG & Delivery] --> C
  H --> J[J Control: reconciliation, approval, audit, notification]
  F --> J
```
Rule: only **H Inventory** writes ledger/balances/allocations; E, F, G, I submit posting commands (doc 04 §posting specification). C owns demand identity; D owns plans and WOs; J owns cases, approvals, audit, notifications.

### 6.2 Entity catalogue (logical; ✓ = already in §2, + = added in Phase 3.5)
| Domain | Entities |
|---|---|
| A Tenancy | ✓ tenants, companies, plants, warehouses, locations, users, memberships, roles, permissions, role_assignments (plant/warehouse/work-center scope); + `departments (tenant_id, plant_id, code)`; + `business_calendars (tenant_id, plant_id NULL = tenant default, timezone, week_start ISO_MONDAY, production_day_starts_at, effective_from)` and `calendar_exceptions (holiday/non-working days)` (D-044) |
| B Master | ✓ items, uoms, uom_conversions, material_specs, bom_versions/lines, routing_versions/operations, item_weights, conversion_profiles, customers, customer_items, machines, dies, shifts; + `suppliers`, + `bom_lines.gross_qty_per (material UOM, O-026)`, + `routing_operations.std_cycle_seconds`, + `work_center_capacity (O-028)`, + `storage_bins` (FG bins under `locations`) |
| C Demand | ✓ customer_po_headers/lines, sales_order_headers/lines (+ `blanket_qty`, `shipping_plant_id`), po_so_links, delivery_schedule_lines (customer release = schedule_type KANBAN_RELEASE), schedule_reallocations, demand_exceptions, forecasts, demand_consumptions; + `demand_requirements` is **not** a table — requirement records are `mps_requirement_pegs` (derived, BR-DEM-12); fulfilment allocation = `stock_allocations` (H) |
| D Planning | ✓ mps_versions/lines/requirement_pegs, planned_orders, material_requirements, work_orders, wo_demand_links; + `wo_operations (wo, routing_operation, work_center, planned_qty, status)` |
| E Materials | lots (coil identity = lot with form COIL and measured properties; sheet stock = lot with form SHEET), material reservation = `stock_allocations(demand_type WO)`, issue/transfer/return/split = inventory documents, Material at Production = balances at `MAT_AT_PROD` locations (no separate table), consumption = consume legs, remnant = child lot via `LOT_SPLIT`; + `substitution_approvals (item, substitute, scope customer/WO, valid_to, approved_by)` |
| F Production | ✓ production_runs, run_measurements; output categories are produce legs (Good / NG Reworkable / NG Rejected / Process Scrap) — no separate quantity tables; + `downtime_events (run, reason_code, started_at, ended_at)`, + `rework_orders` |
| G Quality | ✓ inspection_lots, qc_dispositions; + inspection_results, quality_holds (Pending QC and QC Release are **statuses** in the ledger, not tables) |
| H Inventory | ✓ inventory_documents, inventory_movements, stock_balances, stock_allocations, genealogy_edges, stock_counts/lines, inventory_periods; stock adjustment = document type; period closing = `inventory_periods` + `period_close_runs (checks, snapshot hash)` |
| I FG & Delivery | FG receipt = `FG_RECEIPT` document; FG lot = lot of FINISHED item; handling_units, pick_lists, packing_records, delivery_orders, shipments, shipment_lines (corrected), delivery_confirmations |
| J Control | ✓ recon_scopes, variance_results, recon_cases, recon_case_evidence, approval_policies/requests/steps, audit_events, outbox_events, processed_events, inbox_notifications; + `correction_requests (target document, type REVERSAL|CLOSED_PERIOD_CORRECTION|MASTER_DATA, reason, status, approval_request_id)`; + `idempotency_records (tenant_id, key, request_hash, response, expires_at)` |
No module keeps its own mutable stock total (D-003): every quantity screen reads `stock_balances` / read models derived from the ledger.

### 6.3 Data dictionary — core tables (types are proposals for Foundation)
| Table.column | Type | Null | Constraint / meaning |
|---|---|---|---|
| *all tenant tables*.id | `uuid` (UUIDv7) | no | PK; `UNIQUE (tenant_id, id)` for composite FKs |
| *all*.tenant_id | `uuid` | no | RLS key; leading column of every index |
| *all*.version | `integer` | no | optimistic concurrency (`If-Match`) on mutable rows |
| inventory_documents.doc_type | `text` + CHECK | no | catalogue ADR-0002 (+ `MAT_TRANSFER`, O-031) |
| inventory_documents.doc_no | `text` | no | `UNIQUE (tenant_id, plant_id, doc_type, doc_no)`; counter per tenant/plant/type/year (O-032) |
| inventory_documents.status | `text` + CHECK | no | DRAFT, POSTED, REVERSED (REVERSED only via reversal document) |
| inventory_documents.idempotency_key | `text` | no | `UNIQUE (tenant_id, idempotency_key)` |
| inventory_documents.posted_at | `timestamptz` | yes | UTC instant (Transaction Timestamp) |
| inventory_documents.production_date / calendar_date / shift_id / shift_date | `date` / `date` / `uuid` / `date` | posting: no | D-044 time model |
| inventory_documents.reverses_document_id, correction_of_document_id | `uuid` | yes | composite FK to same table |
| inventory_movements.qty_signed | `numeric(20,6)` | no | ≠ 0; discrete UOMs integer-valued (CHECK via uom scale) |
| inventory_movements.stock_status | `text` + CHECK | no | DD-01 catalogue |
| inventory_movements.measurement_method | `text` + CHECK | consume legs: no | ADR-0003 |
| stock_balances.(balance key) | composite | no | PK `(tenant_id, plant_id, location_id, item_id, lot_id, stock_status, ownership, uom_id)`; `CHECK (qty >= 0)` |
| stock_allocations.qty / status | `numeric(20,6)` / text | no | ACTIVE, CONSUMED, RELEASED; Σ ACTIVE ≤ on-hand (service, under balance lock) |
| delivery_schedule_lines.required_qty | `numeric(20,6)` | no | > 0; UOM = SO line UOM |
| delivery_schedule_lines.requirement_date | `date` | no | plant calendar, daily (D-041) |
| sales_order_lines.blanket_qty | `numeric(20,6)` | yes | BR-DEM-14; history in `sales_order_line_revisions` |
| mps_lines.(demand, opening_pab, projected_supply, net_requirement) | `numeric(20,6)` | no | pcs; snapshot ids + `as_of` |
| variance_results.value / value_pct | `numeric(20,6)` / `numeric(9,4)` | yes when NOT_CALCULABLE | ADR-0005 rounding at display |
| outbox_events.payload | `jsonb` | no | IDs + minimal data; no PII beyond need |

### 6.4 Relationship analysis (cardinalities that carry rules)
SO line 1—n schedule lines (D-034); Customer PO line 1—1 SO line (unique mapping); schedule line 1—n shipment lines (partial shipments), shipment line n—1 schedule line **revision** (D-038); forecast line n—n schedule lines via demand_consumptions (same bucket, customer + part + plant, D-040); WO n—n demand via wo_demand_links / pegs; lot 1—n child lots (remnant split); lot n—n lots via genealogy_edges (multi-lot, multi-WO); document 1—n legs; balance 1—n allocations; run 1—n variance_results (versioned) 0..1 active case.

### 6.5 Indexing strategy (apply with EXPLAIN evidence; Postgres best-practice review)
- Every FK column indexed with `tenant_id` leading (Postgres does not index FKs automatically).
- Ledger: `inventory_movements (tenant_id, lot_id, id)`, `(tenant_id, document_id)`, `(tenant_id, plant_id, location_id, item_id)`; BRIN on `created_at` once monthly partitioning is enabled (doc 20).
- Balances: PK covers lookups; partial index `stock_balances (tenant_id, plant_id, item_id) WHERE qty > 0` for availability screens.
- Allocations: partial `stock_allocations (tenant_id, demand_type, demand_id) WHERE status = 'ACTIVE'`.
- Demand: `delivery_schedule_lines (tenant_id, plant_id, requirement_date) WHERE status IN ('FIRM','PARTIALLY_FULFILLED')`; `(tenant_id, so_line_id, revision)`.
- Outbox: partial `outbox_events (created_at) WHERE dispatched_at IS NULL` (relay with `FOR UPDATE SKIP LOCKED`).
- Inbox: `inbox_notifications (tenant_id, user_id, read_at, created_at DESC)`; `message_key` + `params` carry a message in translatable form beside the English `title`/`body` (migration 008200, D-170; filled from A14 PR-2).
- Saved list views (D-137): `list_views (tenant_id, id, user_id, list_key, name, state jsonb ≤ 8 KB, audit stamps; UNIQUE(tenant_id, user_id, list_key, name))`, forced RLS on tenant **and** actor; screen settings only, never business data.
- Keyset pagination indexes match each QueryDefinition default sort (e.g. `(tenant_id, plant_id, requirement_date, id)`); OFFSET only for small master data (ADR-0008 §4).
- RLS columns indexed; policy uses `(SELECT c.tenant FROM ctx_api.context() c)` so the verifier runs once per RLS table reference (InitPlan) and an invalid or reset context fails closed (ADR-0001 Amendment 2).

### 6.6 Tenant isolation strategy (summary; normative ADR-0001)
Shared DB, `tenant_id` + composite FKs on **every** tenant table (audit of §2/§6.2: all listed tenant tables comply; platform tables without tenant_id: `tenants`, `users`, `permissions` catalogue); RLS enabled + forced, fail-closed when context unset; transaction-local context (`set_config(..., true)`) compatible with transaction pooling; plant/warehouse scope enforced in the application policy layer (not RLS) to keep policies simple and fast; isolation suite T-ISO-01..05 mandatory in CI.


## Daily Recovery persistence (D-134)
`daily_recovery_plans` is tenant/plant/customer/item/target-date scoped, revisioned, with one unlinked draft per key. It stores minimum/batch/buffer, three shift quantities, reason, DAILY_RECOVERY_V1, source fingerprint/snapshot and optional work_order_id. Forced RLS, tenant composite FKs, audit stamps and a permission/lifecycle guard apply. Linked plans are immutable; subsequent planning makes a new revision. Inventory remains exclusively in the existing ledger.

## D-135 — Material ownership foundation

Migration `2026_11_18_005000` adds immutable `lots.owner_customer_id` / `owner_company_id`, tenant-composite FKs and one-owner checks; `work_orders.production_customer_id`; forced-RLS `daily_lot_counters`; and extends movement/balance ownership to OWN/CUSTOMER. The owner customer is part of stock identity through its immutable lot. Trigger guards cover issue, production conservation, split, allocation and delivery. No historical relabelling. See doc 37 and ADR-0020.
