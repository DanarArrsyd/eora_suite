# 04 — Data Architecture, ERD Requirements & Ledger

> **Update 2026-10-08:** tenancy model decided (D-009, ADR-0001: shared PostgreSQL, `tenant_id`, composite FKs, RLS defense-in-depth with transaction-local tenant context). Ledger, stock status catalogue, locations and periods decided (ADR-0002). Logical model and ERD: `17-DATA-MODEL-ERD.md`.

## Entities (logical; physical schema to be designed)
`tenants, companies, plants, departments, warehouses, locations, users, memberships, roles, permission_grants, approval_requests, audit_events`; `customers, customer_po_headers/lines, sales_order_headers/lines, po_so_links, delivery_schedule_lines (D-034), forecasts, demand_consumptions`; `items, item_categories, uoms, uom_conversions, material_specs, bom_versions/lines, routing_versions/operations, machines, dies, shifts`; `work_orders, production_runs, material_lots, material_reservations, material_issue_lines, consumption_events, material_returns, remnant_records, scrap_events, output_lots`; `inspection_lots/results/dispositions`; `inventory_movements, stock_balance_projections, stock_counts, adjustments, period_closes`; `handling_units, putaways, pick_lists, packing_records, shipments/lines`; `genealogy_edges, reconciliation_cases, outbox_events, inbox_notifications, push_subscriptions, import_jobs, export_jobs, documents`.

## Keys and invariants
- Tenant-aware unique constraints, foreign keys and indexed scope columns. Tenant boundary in all queries, jobs, exports and object-storage paths. Evaluate PostgreSQL RLS as defense in depth but do not rely on it as the only tenant control.
- Quantities as exact decimal/numeric with defined precision; never binary floating point for stock. Units and conversion version required. Integer counts where physically discrete; measured kg/length exact decimal.
- Movement ledger append-only for posted movements; reverse with compensating movement, never edit posted history. Atomic stock balance projection update in same transaction; reconcile projection periodically to ledger.
- Status/ownership/location are distinct dimensions; transfers preserve quantity conservation; issue to Production is a location/custody transfer, not automatic consumption.
- Optimistic versions for documents; locks for stock-critical postings; idempotency keys and unique posting references; outbox inserted in same DB transaction.
- Every genealogy link references actual input/output lot and WO/run/operation; multi-lot and multi-WO allocations supported.
- Date/time: store UTC instants, display tenant timezone; define shift production date and cutoff separately. No silent retrospective posting to closed periods.

## Data products and query models
Operational ledger and OLTP records authoritative. Derived stock projections, daily aggregates and dashboards are rebuildable. Read replicas/reporting store only if measurements justify. Report `as_of`, timezone, freshness, and filter scope.

## Time model (D-044, ADR-0012)
| Concept | Definition | Storage |
|---|---|---|
| Transaction Timestamp | instant the posting is committed (`posted_at`) or the event happened (`occurred_at`) | `timestamptz` (UTC) |
| Plant Timezone | IANA zone of the plant; inherits tenant default (`Asia/Jakarta`) unless overridden | `plants.timezone` |
| Calendar Date | local date of the transaction timestamp in the plant timezone | derived, stored on documents as `calendar_date` for reporting |
| Production Day Cut-off | local time at which a production day starts (e.g. 07:00); configured on the business calendar | `business_calendars.production_day_starts_at` |
| Production Date | date of the production day the event belongs to: local time ≥ cut-off → same calendar date; < cut-off → previous date | `date`, stored on every posting (DD-08) |
| Shift / Shift Date | shift resolved from the shift calendar; shift date = production date of the shift start (a shift 23:00–07:00 starting Mon belongs entirely to Mon's production date) | `shift_id`, `shift_date` |
| Week Start / Week End | ISO 8601: Monday 00:00 → Sunday 24:00 of the **production date** (planning) or **due date** (demand) in plant timezone | derived; bucket key `YYYY-Www` |
| Requirement / Due Date | customer date, daily granularity, plant calendar | `date` |
Rules: never infer production date from `posted_at` alone; backdated postings carry their own production date and are checked against the open period (BR-PER-01); calendars are versioned (`effective_from`) so historical buckets do not move when a plant changes its cut-off. Example: plant cut-off 07:00, shift S3 23:00–07:00 → a posting at Tue 02:30 WIB has calendar date Tue, production date **Mon**, shift S3, ISO week of Mon.

## Inventory ledger posting specification (Phase 3.5; ADR-0002, ADR-0014)
All postings go through `InventoryPostingService` in one DB transaction: validate command → resolve calendar (production date, shift) → check period OPEN → lock affected `stock_balances` rows **in deterministic key order** (`SELECT … FOR UPDATE`, ordered by balance key) → validate `qty + delta ≥ 0` and allocations → insert `inventory_documents` + `inventory_movements` legs (+ `genealogy_edges`) → update projections → insert `outbox_events` + `audit_events` → commit. Idempotency key unique per tenant (replay returns the stored result; same key with a different payload → `409 IDEMPOTENCY_KEY_REUSED`). Bounded retry on `40001`/`40P01`. No external I/O inside the transaction; `SET LOCAL statement_timeout` and `lock_timeout` guard runaway locks.

| # | Transaction (doc type) | Preconditions | Source (location / status) | Destination (location / status) | Ledger legs | Balance effect | Approval | Failure handling | Reversal |
|---|---|---|---|---|---|---|---|---|---|
| 1 | Material Receipt (`RM_RECEIPT`) | supplier ref, item lot-controlled → lot created, measured qty, spec | `V_SUPPLIER` | `RM_WAREHOUSE` / `UNRESTRICTED` or `BLOCKED` (incoming release: minimal manual release, D-062) | −q V_SUPPLIER, +q RM | on-hand +q | none (incoming release separate) | duplicate key → replay; invalid spec → 422 | reversal doc returns to V_SUPPLIER; blocked if stock already issued (then return-to-supplier flow) |
| 2 | Material Reservation (allocation, **not a ledger document**) | lot UNRESTRICTED, Σ active allocations + q ≤ on-hand | — | — | none (`stock_allocations` row) | available −q, on-hand unchanged (BR-INV-08) | none | over-allocation → 409 `INSUFFICIENT_AVAILABLE` under lock | release allocation (status change, audited) |
| 3 | Material Issue (`MAT_ISSUE`) | WO released, lot UNRESTRICTED + approved spec/substitution, allocation optional | `RM_WAREHOUSE` / UNRESTRICTED | `MAT_AT_PROD(wc)` (or `CUSTODY_TRANSIT` if two-step) / UNRESTRICTED | −q RM, +q MAT_AT_PROD | transfer; **no consumption** (BR-ISS-01) | none | negative stock → 409; closed period → 409 `PERIOD_CLOSED` | reversal while material still at production (qty available) |
| 4 | Material Transfer (`MAT_TRANSFER`, D-048) | same item/lot/status; location or warehouse transfer within a plant posts in one step; **authorized plant transfer** posts two steps with transfer status (`IN_TRANSIT` at a plant-transit location, then `RECEIVED`) | any physical / s (plant A) | any physical / s (same or plant B) | −q from, +q to (plant transfer: −q A → +q TRANSIT; receipt −q TRANSIT → +q B) | conservation, never double or negative stock | plant transfer requires permission + approval per policy | as #3; partial receipt opens discrepancy | reversal per step |
| 5 | Actual Material Consumption (consume leg of `PRODUCTION_POSTING`) | run open, measurement method + evidence (ADR-0003); by-difference → PROVISIONAL + case | `MAT_AT_PROD(wc)` / UNRESTRICTED | `V_CONSUMED` | −C at wc, +C V_CONSUMED | material on-hand −C | none; by-difference opens case | C > available → 409 (BR-CON-03) | reversal of the whole posting (indicators → PROVISIONAL, BR-REC-05) |
| 6 | Material Return (`MAT_RETURN`) | measured quantity (weighed/counted) | `MAT_AT_PROD(wc)` | `RM_WAREHOUSE` / UNRESTRICTED | −q wc, +q RM; pieces of a process counted to the end (D-173): what was not found also −d wc, +d `V_ADJUSTMENT` (`COUNT_DIFFERENCE`) | transfer | none | as #3 | reversal |
| 7 | Remnant Creation (`LOT_SPLIT`) | measured qty (dimensions optional, child numbered `<parent>-NN`, D-099); parent lot at location | parent lot / location | child lot / same location | −q parent, +q child; genealogy edge | location total unchanged (DD-04) | none | as #3 | reversal (child unused) |
| 8 | Production Output (produce legs of `PRODUCTION_POSTING`) | same document as #5; output lot created | `V_PRODUCED` | Good → `QC_AREA`/PENDING_QC (no required inspection: finished item → `QC_AREA`/QC_RELEASED, no disposition, then FG Receipt as usual — D-107; Semi-Finished → next process/UNRESTRICTED, BR-OUT-02); NR → `NG_AREA`/REWORK; NJ → `NG_AREA`/REJECTED; scrap kg → `SCRAP_YARD` | −x V_PRODUCED, +x per category; genealogy input lot → output lots | output on-hand per category | over-report guard (BR-OUT-07) → supervisor confirmation | missing scrap weight keeps UMV not FINAL | reversal of whole posting |
| 9 | Quality Disposition (`QC_DISPOSITION`) | inspection lot, inspector ≠ output reporter (SoD-01) | `QC_AREA` / PENDING_QC (or HOLD) | `QC_AREA` / QC_RELEASED; `QC_AREA` / HOLD; `NG_AREA` / REWORK or REJECTED | status/location movement per partial qty | status change only | QCI ≤ threshold, else QCS (doc 18) | qty > pending → 409 | reversal doc with reason (approval) |
| 10 | FG Receipt (`FG_RECEIPT`) | QC_RELEASED qty, bin | `QC_AREA` / QC_RELEASED | `FG_WAREHOUSE(bin)` / UNRESTRICTED | −q QC_AREA, +q FG | FG on-hand +q (Firm Available, D-043) | none | as #3 | reversal while FG unallocated |
| 11 | Delivery Posting (`PICK` + `SHIPMENT`) | allocation to schedule line (BR-DEM-09), UNRESTRICTED FG | `FG_WAREHOUSE` → `STAGING` (pick) → | `V_CUSTOMER` (dispatch) | pick: −q FG, +q STAGING; shipment: −q STAGING, +q V_CUSTOMER; allocation consumed | FG on-hand −q at dispatch; schedule-line delivered +q | over-shipment beyond tolerance blocked (BR-FG-03) | as #3 | shipment reversal with approval (doc 14 #35/#42); POD is a document status, not a movement. Ship (D-171) posts both documents and the allocation in one transaction |
| 11a | Customer Return (`CUSTOMER_RETURN`, `CRT-…`, A10, D-152) | a posted shipment of the customer; per lot at most shipped − returned (doc 45 §3.1) | `V_CUSTOMER` → | `QC_AREA` (HOLD) | −q V_CUSTOMER, +q QC_AREA HOLD; lot and owner unchanged; legs name no schedule line | FG on-hand unchanged (held at QC); schedule-line delivered unchanged (R-2); one replacement obligation opens | return beyond what is left refused | DLV or FGW, posted directly (R-4) | reversal with approval while nothing of its obligation was replaced; the shipment only after its returns (§3.4a) |
| 11b | Return to Sender (`RETURN_TO_SENDER`, `RTS-…`, A10, D-152) | one stock line of raw material, reason code; destination from the lot: owner customer, else supplier of its receipt (doc 45 §3.5) | `RM_WAREHOUSE` (UNRESTRICTED / BLOCKED) → | `V_SUPPLIER` | −q RM_WAREHOUSE, +q V_SUPPLIER; status, lot and owner unchanged | on-hand −q | MAT asks, INV approves, never the requester (R-6) | insufficient stock at approval → 409 | reversal with approval; a replacement is a new receipt |
| 11c | Material re-allocation (`MAT_REALLOCATE`, `RAL-…`, A15, D-162) | one or more stock lines at one Material at Production location, from a running work order to the unplanned work order of an unplanned output report (doc 49 U-4) | `MAT_AT_PROD` (UNRESTRICTED, WO = source) → | `MAT_AT_PROD` (UNRESTRICTED, WO = unplanned) | `RETURN_FROM_PROD` −q source WO, `ISSUE_TO_PROD` +q unplanned WO; balance unchanged | none (location balance unchanged; issued quantity moves between WOs) | the reporter of the unplanned WO, in the report's transaction only | more than the source WO has there → 409 | reversal with approval, after the production posting that consumed it is reversed |
| 12 | Stock Adjustment (`STOCK_ADJUSTMENT`) | approved count result or approved correction; reason code; never from unexplained variance alone (D-024) | location / status | `V_ADJUSTMENT` (or reverse) | ±q vs V_ADJUSTMENT | on-hand ± q | maker ≠ approver, step-up (SoD-02) | insufficient stock for negative adjustment → 409 | reversal with approval |
| 13 | Transaction Reversal (`REVERSAL`) | original POSTED, not already reversed, period rules (closed → correction in open period, BR-PER-02) | mirror of original | mirror of original | original legs negated, `reverses_document_id` | restores previous balances if stock still present | per type (doc 18) | reversal would make a balance negative → 409 `REVERSAL_BLOCKED_BY_DOWNSTREAM` (reverse downstream first) | not reversible again; repost corrected document |
| 14 | WO Close Exception (`WO_CLOSE_EXCEPTION`, D-117) | WO open (Released … Production complete), reason; asked by PPC (`planning.wo_close_exception.request_correction`), no other request of that WO waiting | `MAT_AT_PROD(wc)` / UNRESTRICTED, the WO's net per location/item/lot | plant `SCRAP_YARD` / UNRESTRICTED, no longer the WO's | `WO_CLOSE_SCRAP`: −q MAP (wo_id), +q scrap yard; nets to zero, one WO | WO at production → 0; scrap yard +q | **second person** CSA/INV (`approve`, never who asked, D-060) | stock and checks at approval; retried key replays; key used for another request → 409 | reversal via row 13 refused once the WO is closed or cancelled (nothing returns to production for it) |
Invariants per posting: conservation for non-transformation documents (BR-INV-03); one consume leg per input lot per posting (BR-OUT-01); every leg carries plant, location, item, lot, status, ownership, UOM, run/WO refs; projections equal Σ ledger (BR-INV-11).

## Movement codes (D-084)
Every ledger leg (`inventory_movements.movement_code`, NOT NULL, CHECK against this system catalogue) says what the leg
is, independent of the document type. A reversal leg repeats the original code with the opposite quantity and
`reverses_movement_id` (row 13). `WO_CLOSE_SCRAP` (row 14, D-117) moves what a WO leaves at production to the scrap yard. Tenants cannot add codes; adjustment reason codes stay tenant-configurable.
| Code | Leg meaning | Matrix row / document type | Typical source → destination |
|---|---|---|---|
| `RCPT_SUPPLIER` | goods received from a supplier | 1 `RM_RECEIPT` | `V_SUPPLIER` → RM warehouse (UNRESTRICTED / BLOCKED) |
| `INCOMING_RELEASE` | blocked receipt released for use (D-062) | 1 follow-up status change | RM / BLOCKED → RM / UNRESTRICTED |
| `ISSUE_TO_PROD` | material issued to Material at Production (no consumption) | 3 `MAT_ISSUE` | RM → `MAT_AT_PROD(wc)` or `CUSTODY_TRANSIT` |
| `CUSTODY_ACCEPT` | production accepts issued material (two-step custody) | `CUSTODY_ACCEPT` | `CUSTODY_TRANSIT` → `MAT_AT_PROD(wc)` |
| `TRANSFER_LOC` | same item/lot/status moved within a plant | 4 `MAT_TRANSFER` | location → location |
| `TRANSFER_PLANT_OUT` / `TRANSFER_PLANT_IN` | authorized plant transfer, two steps | 4 `MAT_TRANSFER` | plant A → transit; transit → plant B |
| `CONSUME` | actual measured consumption | 5 consume leg of `PRODUCTION_POSTING` | `MAT_AT_PROD(wc)` → `V_CONSUMED` |
| `RETURN_FROM_PROD` | measured return to the RM warehouse | 6 `MAT_RETURN` | `MAT_AT_PROD(wc)` → RM |
| `COUNT_DIFFERENCE` | pieces of a process the data had at the line and the count of a return did not find (D-173) | 6 `MAT_RETURN` | `MAT_AT_PROD(wc)` → `V_ADJUSTMENT` |
| `LOT_SPLIT_OUT` / `LOT_SPLIT_IN` | remnant split: parent out, child in (same location) | 7 `LOT_SPLIT` | parent lot → child lot |
| `OUTPUT_GOOD` | good output | 8 produce leg | `V_PRODUCED` → `QC_AREA` / PENDING_QC (no required inspection: finished → `QC_AREA` / QC_RELEASED, D-107; Semi-Finished → selected materials location / UNRESTRICTED (D-131); a process that is not the last → `MAT_AT_PROD` of the next process / UNRESTRICTED, same work order (D-173)) |
| `OUTPUT_NG_REWORK` | NG reworkable | 8 produce leg | `V_PRODUCED` → `NG_AREA` / REWORK |
| `OUTPUT_NG_REJECT` | NG rejected | 8 produce leg | `V_PRODUCED` → `NG_AREA` / REJECTED |
| `OUTPUT_SCRAP` | weighed process scrap | 8 produce leg | `V_PRODUCED` → `SCRAP_YARD` |
| `OUTPUT_OTHER` | other documented output (e.g. lab sample) | 8 produce leg | `V_PRODUCED` → per document |
| `QC_RELEASE` / `QC_HOLD` / `QC_REWORK` / `QC_REJECT` | quality disposition of a partial quantity | 9 `QC_DISPOSITION` | `QC_AREA` / PENDING_QC → status per disposition |
| `REWORK_OUT` / `REWORK_IN` | repair result of a rework order (A17, D-165) | 9a `REWORK_POSTING` (`RWK-…`) | `NG_AREA` / REWORK → good: `QC_AREA` / PENDING_QC, or for pieces of a process `MAT_AT_PROD` of the process that uses them, a materials rack once their work order is closed (D-173); rejected: `NG_AREA` / REJECTED with a reason |
| `FG_RECALL` | FG found damaged, pulled back to repair by request and approval (A17, D-165) | 10a `FG_RECALL` (`FRC-…`) | FG bin / UNRESTRICTED (not allocated) → `NG_AREA` / REWORK |
| `FG_RECEIPT` | QC-released quantity received into the FG warehouse | 10 `FG_RECEIPT` | `QC_AREA` / QC_RELEASED → FG bin / UNRESTRICTED |
| `PICK` | picked for a delivery | 11 `PICK` | FG → `STAGING` |
| `SHIP` | dispatched to the customer | 11 `SHIPMENT` | `STAGING` → `V_CUSTOMER` |
| `SHIP_REPLACEMENT` | goods replacing a customer return dispatched (A10 PR-2); the leg names the replacement obligation, no schedule line | 11 `SHIPMENT` | `STAGING` → `V_CUSTOMER` |
| `RETURN_FROM_CUSTOMER` | goods back from the customer, held for QC (A10) | 11a `CUSTOMER_RETURN` | `V_CUSTOMER` → `QC_AREA` (HOLD) |
| `RETURN_TO_SENDER` | raw material back to its supplier or owner customer (A10) | 11b `RETURN_TO_SENDER` | RM warehouse (UNRESTRICTED / BLOCKED) → `V_SUPPLIER` |
| `MAT_REALLOCATE` | material at a work center moved from a running WO to an unplanned WO (A15) | 11c `RETURN_FROM_PROD`, `ISSUE_TO_PROD` | `MAT_AT_PROD` → same `MAT_AT_PROD`, work order changes |
| `ADJ_PLUS` / `ADJ_MINUS` | approved stock adjustment (reason code required) | 12 `STOCK_ADJUSTMENT` | `V_ADJUSTMENT` ↔ location |
| `SCRAP_DISPOSAL` | scrap or rejected stock leaves the plant | `SCRAP_DISPOSITION` | `SCRAP_YARD` / REJECTED → `V_ADJUSTMENT` |

The codes are fixed before the M3 ledger migration; matrix rows 2 (allocation) and 13 (reversal) add no code of their
own. A new code is a decision row (doc 13) plus a migration that extends the CHECK.

## Open physical design questions
Item vs material lot granularity; serial tracking; coil/remnant ID lineage; intermediate material item naming; customer-owned/consignment stock; QC physical ownership and storage; yield version effective dates; stock count freeze vs snapshot; retention and data residency. Resolve via ADR before migrations.
