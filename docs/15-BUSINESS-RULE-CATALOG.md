# 15 — Business Rule Catalog

Each rule: ID, statement, owner module, enforcement point, source decision, acceptance test. **Enforcement** codes: `DB` constraint/RLS · `SVC` domain service validation under transaction · `POL` authorization policy · `UI` guidance only (never sole enforcement). Status: all rules below are DECIDED unless marked *(OPEN)*.

## Tenancy & security (TEN)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-TEN-01 | Every tenant-owned row carries `tenant_id`; FKs between tenant rows are composite with `tenant_id`. | Core | DB | D-009 | T-ISO-02 |
| BR-TEN-02 | Tenant context comes from session membership, never from client input. | Core | SVC/POL | DD-07 | T-ISO-01 |
| BR-TEN-03 | DB tenant context set transaction-locally; unset context returns no rows. | Core | DB | D-009 | T-ISO-03 |
| BR-TEN-04 | Jobs, files, cache keys, channels, exports, notifications carry and check `tenant_id`. | Core | SVC | D-009 | T-ISO-04/05, #12 |
| BR-TEN-05 | Platform admin has no default access to tenant operational data; support access requires tenant-approved, time-boxed, audited grant: in V1 a temporary membership granted by a tenant administrator; no vendor impersonation *(D-060)*. | Core | POL | doc 05 | — |

## Ledger & stock (INV)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-INV-01 | Only Inventory posting service writes `inventory_movements` and `stock_balances`. | Inventory | SVC + DB grants | D-003 | arch test |
| BR-INV-02 | Posted movements are append-only; corrections by reversal document. | Inventory | DB grants + SVC | D-007 | #11 |
| BR-INV-03 | Non-transformation documents conserve quantity per item/lot/UOM (Σ legs = 0 incl. virtual locations). | Inventory | SVC + property test | DD-02 | conservation test |
| BR-INV-04 | No physical balance may become negative, any status/location. | Inventory | SVC under row lock + DB `CHECK (qty >= 0)` on balances | D-015 | #10 |
| BR-INV-05 | Balance rows locked in deterministic key order; postings retry on deadlock/serialization (bounded). | Inventory | SVC | ADR-0002 | concurrency test |
| BR-INV-06 | Every posting command carries an idempotency key unique per tenant; replay returns original result. | Inventory | DB unique + SVC | doc 04 | #15 |
| BR-INV-07 | Stock status catalogue fixed (DD-01); status change is a movement. | Inventory | DB enum/check | D-014 | — |
| BR-INV-08 | Reservation/allocation never changes on-hand; Available = UNRESTRICTED on-hand − active allocations. | Inventory | SVC | D-014 | allocation test |
| BR-INV-09 | Only `UNRESTRICTED` stock can be allocated, issued or shipped. | Inventory | SVC | D-014 | #6, #7 |
| BR-INV-10 | Quantities `NUMERIC(20,6)`; discrete items enforce integer scale; UOM and conversion version mandatory. | Inventory | DB | doc 04 | unit tests |
| BR-INV-12 | Opening balance (D-143): stock at go-live enters by an `OPENING_BALANCE` request only — many lines, `OPENING_IN` from the plant's `V_OPENING` into an RM location (raw, consumable, semi-finished) or an FG warehouse location (finished), UNRESTRICTED (BLOCKED when the item needs its incoming release); a lot-controlled line gets a new lot (origin `OPENING`, optional old lot number/date, owner Company or an active customer) at approval. Inventory control asks, a second person approves; nothing moves before. Refused once the item has any other posting at the plant (cut-over; a reversed opening balance does not count) — then only Adjustment. | Inventory | SVC + DB (`check_opening_balance`, `guard_opening_balance`) | D-143, doc 41 | `OpeningBalanceApiTest`, `OpeningBalanceImportTest` |
| BR-INV-11 | Projection equals Σ ledger; nightly reconciliation alerts on difference. | Inventory | job (`eora:inventory:verify-balances`, nightly 02:30, D-103) | ADR-0002 | `LedgerListTest` rebuild + mismatch tests |

## Periods (PER)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-PER-01 | `effective_date` must be in an OPEN period for the plant. | Inventory | SVC | D-015 | #17 |
| BR-PER-02 | Closed-period correction posts in current open period with `correction_of_document_id`, original date, reason, evidence, maker-checker. In M3 a reversal of a document in a CLOSED month (D-102). | Inventory + Core approval | SVC + POL | D-015, D-102 | #17, `PeriodApiTest` |
| BR-PER-03 | Period reopen requires Company Super Admin request + independent approver; logged as exceptional event. Approver = another holder of `inventory.period_reopen.approve` (CSA template, D-102). | Core | POL | D-015, D-102 | reopen test (`PeriodApiTest`) |
| BR-PER-04 | Postings record `transaction_ts` (UTC), `production_date`, `shift_id` and `shift_date` derived from the plant calendar (tenant default → plant override) and the production-day cut-off; production date is never assumed equal to the calendar date (D-044, doc 04 §Time model). | Production/Inventory | SVC | DD-08, D-044 | shift cutoff test, #62 |

## Demand (DEM)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-DEM-01 | Customer PO and supplier PO are distinct entities and numbering series. | Demand | DB | doc 00 | — |
| BR-DEM-02 | PO revisions are versioned; released WOs referencing superseded lines raise PPIC notification, never silently change. | Demand/Planning | SVC + outbox | doc 01 | revision test |
| BR-DEM-03 | Net demand never double counts: forecast quantity is consumed by firm demand (BR-DEM-08) in the same bucket; kanban/delivery release is a Delivery Schedule Line of an SO line (BR-DEM-06), not additional demand. Bucket = **weekly** for MPS netting with daily requirement dates kept (D-041, BR-DEM-13). | Demand | SVC | D-004, D-041 | #8, #30, #31, #47 |
| BR-DEM-04 | Delivered quantity reduces outstanding only via posted shipment lines (formula BR-DEM-10). | Delivery | SVC | doc 01 | #18, #32 |
| BR-DEM-05 | **Demand identity (D-034):** each Sales Order line has exactly one primary demand identity (`demand_id`). A Customer PO line is a source document mapped to **exactly one** SO line (unique mapping) and is never netted on its own. | Demand | SVC + DB unique mapping | D-030, D-034 | #28 |
| BR-DEM-06 | **Schedule lines (D-034):** an SO line has one or more Delivery Schedule Lines / Customer Releases (`schedule_type` CUSTOMER_SCHEDULE \| KANBAN_RELEASE \| MANUAL). Each carries: source document type + number + line reference, requirement date, requirement quantity + UOM (= SO line UOM), revision number, allocation reference(s), fulfilment reference(s), status (doc 16 §12). Uniqueness: (`so_line`, `source_document`, `source_line_ref`, `revision`) — a re-imported schedule is idempotent, never a second demand. | Demand | SVC + DB unique | D-034 | #29, #37 |
| BR-DEM-07 | **Firm demand quantity:** **firm outstanding** of an item in a bucket = Σ **outstanding** quantity (BR-DEM-10) of schedule lines in status `FIRM` or `PARTIALLY_FULFILLED` whose requirement date falls in the bucket. `DRAFT`, `SUPERSEDED`, `CANCELLED` and `FULFILLED` lines count zero. Customer PO lines, SO line ordered quantity and planning requirement records are never added on top. Blanket quantity without a confirmed release is **Unscheduled Blanket Balance** (BR-DEM-14) and is not firm demand in any bucket (D-039). | Demand/Planning | SVC | D-034, D-039 | #28, #31, #43 |
| BR-DEM-08 | **Forecast consumption (D-040):** firm demand consumes forecast only **within the same bucket** and only when **customer + part + plant** match and the forecast line carries a valid reference (forecast version, customer); never by part number alone. `firm_required = Σ required qty` of matched schedule lines not `DRAFT`/`SUPERSEDED`/`CANCELLED` (fulfilled lines included, so delivery never re-opens forecast; a revised SUPERSEDED line counts what it delivered, D-122); `net_forecast = max(0, forecast − firm_required)`; **outstanding demand for planning** = `firm_outstanding (BR-DEM-07) + net_forecast`. Firm demand has priority. Consumption is recorded in `demand_consumptions` (forecast line ↔ schedule line, qty) and recomputed on every demand change. When a match cannot be established (e.g. forecast without customer, part used by several customers) the forecast stays **unconsumed** and a `FORECAST_MATCH_UNCERTAIN` demand exception is raised for PPIC; no forward/backward window in R1 (advanced algorithms → R2). | Demand | SVC | D-034, D-040 | #30, #34, #45, #46 |
| BR-DEM-09 | **Matching:** an allocation or a shipment line always references **one** schedule line (fulfilment reference). Allocation reserves FG (DD-03) but is **not** fulfilment; only a posted shipment line fulfils (BR-DEM-04). A shipment for an SO line without a matching active schedule line is rejected or routed to an exception with reason. | Demand/Delivery | SVC | D-034, DD-03 | #32, #33 |
| BR-DEM-10 | **Outstanding:** `delivered = Σ posted shipment qty − Σ posted shipment reversals` per schedule line; `outstanding = max(0, required − delivered)`; `over_delivered = max(0, delivered − required)`. SO line outstanding = Σ schedule-line outstanding (+ unscheduled, shown separately). Allocated quantity never changes outstanding. Status `PARTIALLY_FULFILLED` when 0 < delivered < required; `FULFILLED` when delivered ≥ required. Over-delivery can only arise within tenant over-shipment tolerance (BR-FG-03) or after a downward revision (BR-DEM-11); it is shown, never netted as negative demand. | Demand/Delivery | SVC | D-034, BR-DEM-04 | #32, #34, #35 |
| BR-DEM-11 | **Revision (D-038):** a Customer PO / SO / schedule revision creates new schedule lines with `revision + 1`; replaced lines become `SUPERSEDED` (kept, read-only) and their **outstanding** counts zero. Posted shipments keep their original schedule-line reference and revision; delivered quantity is **never moved or rewritten** automatically. Only outstanding quantity may be re-allocated to new lines, through an explicit `schedule_reallocations` mapping (from line, to line, qty, reason, actor, timestamp) that is validated (Σ re-allocated ≤ outstanding of the source; same SO line; same UOM) and audited. If the revision cannot be mapped unambiguously (e.g. split or merged dates, changed part) the system requires user confirmation or opens a `REVISION_MAPPING_AMBIGUOUS` demand exception; total outstanding changes only through a valid transaction or approved revision. A revision that sets required below delivered keeps delivered, sets outstanding 0 and flags over-delivery. Shipment corrections use the reversal workflow (BR-DEM-10). Released WOs, allocations or MPS lines pegged to superseded lines raise a PPIC notification (BR-DEM-02). | Demand/Planning | SVC + outbox + audit | D-034, D-038, BR-DEM-02 | #36, #40, #41, #42 |
| BR-DEM-12 | **Planning requirement records are derived:** MPS requirement records per item/date/bucket peg to `demand_id` + schedule line (or forecast line for net forecast) and are recomputed per MPS version; they are never a demand source, never re-imported as demand and unique per (`mps_version`, `item`, `bucket`, `pegged_line`). | Planning | SVC + DB unique | D-034, D-031 | #38, #39 |
| BR-DEM-13 | **Buckets and calendar (D-041):** requirement dates are stored as actual dates (plant calendar, Asia/Jakarta). MPS netting aggregates into **weekly** buckets whose start is taken from the plant business-calendar configuration (**decided D-044:** ISO week Monday 00:00 → Sunday 24:00, Asia/Jakarta; tenant default → plant override); a schedule line belongs to exactly one bucket. Delivery schedules and daily delivery monitoring remain daily; a weekly total never replaces the daily due view, and a daily shortfall inside a covered week is still reported as risk. Monthly = optional dashboard aggregation. | Demand/Planning | SVC + config | D-041 | #47, #48 |
| BR-DEM-14 | **Blanket SO quantities (D-039):** per blanket SO line — `blanket_qty` (authorized, revisioned); `released_qty = Σ required qty of confirmed releases` (status FIRM / PARTIALLY_FULFILLED / FULFILLED); `delivered_qty = Σ delivered` (BR-DEM-10); `remaining_scheduled_qty = Σ outstanding of confirmed releases`; `unscheduled_blanket_balance = blanket_qty − released_qty`. Guard: `released_qty ≤ blanket_qty` unless an approved order revision raises `blanket_qty`; a release that would exceed it is rejected. Delivered quantity is never shown as remaining demand. | Demand | SVC + DB check | D-039 | #43, #44 |
| BR-DEM-15 | **Sales Order line quantity (D-108, D-122):** an SO line's quantity is the sum of its schedule lines that are not `CANCELLED`/`SUPERSEDED`, plus what each `SUPERSEDED` (revised) line delivered; no ordered quantity is typed beside it. The item comes from an active customer part mapping of the order's customer (finished items only); the line's unit is the item's base unit and every schedule line uses it. | Demand | SVC + DB FK | D-108 | SalesOrderApiTest |
| BR-DEM-16 | **Firm schedule lines are history (D-108):** a `FIRM` (or later) schedule line never changes its date, quantity, unit or source reference; a change is a cancel with a reason (only `FIRM` without allocation or delivery) and a new line. Lines and schedule lines are deleted only while their order is `DRAFT`. | Demand | DB trigger + grants | D-108 | SalesOrderApiTest |
| BR-DEM-17 | **Sales Order lifecycle (D-108):** `DRAFT → CONFIRMED` (by `demand.sales_order.post`, no second approver; at least one line; every requirement date today or later at the plant; every mapping still active) or `DRAFT → CANCELLED` with a reason; a cancelled order keeps its number and frees its customer PO lines. Confirming turns every schedule line `FIRM`. | Demand | SVC + DB trigger | D-108 | SalesOrderApiTest |

## Supply classification (SUP) — D-043
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-SUP-01 | **Firm Available Supply** = FG_WAREHOUSE / `UNRESTRICTED`, QC passed, not blocked, minus allocations to other demand. Only class A may back a confirmed delivery promise. | Inventory/Planning | SVC | D-043 | #50, #63 |
| BR-SUP-02 | **Projected Supply** (QC released not received, remaining output of released WOs, confirmed production supply) carries expected availability date, existing allocation, source document, quantity, status and confidence class (`CONFIRMED` document-backed / `SCHEDULED` plan-backed); it is never shown or summed as physical available stock. | Planning | SVC | D-043 | #55, #64 |
| BR-SUP-03 | **Before Check / Pending QC** is provisional production-planning supply from D-134 (2026-11-18), shown separately from FG and QC Accepted. It never becomes shippable or a delivery promise until final QC and FG receipt. QC NG reduces provisional supply; old MPS snapshots retain their original calculation. No expected-acceptance percentage is invented. | Quality/Planning | SVC | D-043, D-014 | #54, CT-A2 |

## Planning / WO (PLN)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-PLN-01 | WO release snapshots BOM, routing, conversion profile (`CP`), standard yield (`SY`) and net weight (`NW`) versions. | Planning | SVC | doc 01, ADR-0005 | snapshot test |
| BR-PLN-02 | RM → estimated pcs is a planning estimate, never a ledger movement; shown with `ConversionBadge` status. | Planning | SVC/UI | doc 02 | #5 |
| BR-PLN-04 *(APPROVED, D-046; supersedes PROPOSED wording)* | MPS is versioned per plant and horizon (daily/weekly buckets); only an **approved** MPS version can release WOs; revisions create a new version with approval history. | Planning | SVC + POL | D-031 | MPS version test; versions implemented M5 step 3 (D-123, `MpsController`); planned orders released only from the latest MRP run of the approved MPS (D-125) |
| BR-PLN-05 *(APPROVED, D-046 G-MPS-1/2/3/4)* | Net production requirement per item/plant computed **time-phased** over weekly buckets: `PAB(start) = FG on-hand UNRESTRICTED − allocations to demand outside scope − safety stock`; `PAB(b) = PAB(b−1) + projected supply dated in b (QC released not received, remaining output of released WOs, approved planned orders) − outstanding demand for planning (BR-DEM-07/08)`; `NR(b) = max(0, −PAB(b))`. From D-134, Pending QC is netted as distinct provisional supply for production planning; never for shipping promises. Safety stock per item + plant; when no policy exists the value is 0 **and the status `NOT CONFIGURED` is shown** (D-046). Lot-for-lot; a receipt dated after a customer due date never satisfies that due date; planned order covers the earliest uncovered daily due date offset by production lead time. Never posts inventory. Details, examples and tests: doc 23 §4–§7. | Planning | SVC | D-031, D-043, D-044 | doc 23 #51–#58; implemented M5 step 3 (D-123, `MpsEngine`, `MpsController`) |
| BR-PLN-06 *(APPROVED with conditions, D-046 G-MPS-5/8)* | Basic MRP explodes planned orders through the **approved, effective BOM version** into gross material requirements (BOM line: material, quantity per finished pc, material UOM, conversion profile, scrap/yield allowance applied exactly once, effective date, engineering approval) in material UOM with UOM precision/rounding, and compares per plant with available material (unrestricted − allocations), never with estimated pcs; no new conversion formula without business validation. | Planning | SVC | D-031, doc 02 | MRP test; implemented M5 step 4 (D-124, `MrpPlanner`): multi-level by low-level code, gross qty per piece once (#68), base-unit conversion |
| BR-PLN-07 *(APPROVED, D-046 G-MPS-7)* | Planned production orders are planning records; converting to a WO is an explicit release action with snapshot (BR-PLN-01). Basic capacity check (machine availability, shift calendar, operation capacity standard, basic resource capacity, dies availability where relevant) shows clear conflicts as warnings, never optimises. | Planning | SVC | D-031 | release test; capacity warning implemented M5 step 3 (D-123, `MpsCapacity`); D-142 (doc 40 C-3): available hours per shift = min(that day's shift work hours from the shift calendar's weekday times − break, work center hours per shift); no shift calendar in force = Not configured, a working day the calendar gives no shift = 0 h; Generate SPK refuses a day without shifts; D-130 uses setup + planned good PCS ÷ good PCS per running hour on rate-based operations and the original cycle calculation on cycle-based operations; release of planned work orders to WO Drafts M5 step 4–5 (D-125), WO release snapshot as BR-PLN-01 |
| BR-PLN-08 *(APPROVED, D-046 G-MPS-6/8)* | Manual WO outside MPS requires reason code, responsible user, permission, approval per policy, audit and a planning-exception reference; it follows material, capacity and inventory rules unless an official exception is approved. Netting is per plant; no automatic cross-plant supply; inter-plant moves only via authorized `MAT_TRANSFER` (D-048). M4 (D-109): the planning-exception reasons are `URGENT_ORDER`, `NO_MPS_YET`, `SAMPLE_TRIAL`, `NG_REPLACEMENT`, `OTHER` (note); approval = release by a second person with `planning.wo.approve`, never the requester. | Planning | SVC + POL + DB trigger | D-046, D-048, D-109 | doc 23 #61, #66 |
| BR-PLN-03 | WO close requires: no open runs, no Material at Production allocated to the WO (returned, transferred, or approved exception), reconciliation indicators FINAL or case opened. Remaining Material at Production must be returned, transferred to another WO allocation, or closed with an approved exception (independent approver, reason code, audit) *(D-063)*. | Planning | SVC | D-063 | close test |

## Material issue, custody, return (ISS)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-ISS-01 | Issue is a transfer `RM_WAREHOUSE → MAT_AT_PROD(work center)`; consumption remains zero until posted. | Materials → Inventory | SVC | D-013 | #1 |
| BR-ISS-02 | Material at Production is keyed by work center + lot; WO linkage is an allocation, not a location. *(M4, D-110: every ledger leg at Material at Production names its WO; a WO never takes more of a lot from a work center than it has there — DB.)* | Inventory | DB/SVC | D-013, D-110 | multi-WO test |
| BR-ISS-03 | When tenant enables two-step custody, issue lands in `CUSTODY_TRANSIT`; Production acceptance moves it to `MAT_AT_PROD`; partial acceptance creates a discrepancy case. | Materials/Production | SVC | D-013 | custody test |
| BR-ISS-04 | Only lots with status `UNRESTRICTED` and approved spec can be issued; substitution requires approved substitution record (scope: item, customer, WO). | Materials | SVC + POL | doc 01 | #9 |
| BR-ISS-05 | Return `MAT_AT_PROD → RM_WAREHOUSE` requires measured quantity (weight/count). *(M4, D-110: asked by production, received by materials with the measured quantity — asked and received both kept — or refused with a reason.)* | Materials | SVC + DB | D-010, D-110 | return test |
| BR-ISS-06 | RM receipt for items requiring incoming release posts as `BLOCKED` until released manually; full incoming inspection is out of V1 *(D-062)*. | Materials/Quality | SVC | D-062 | — |

## Consumption (CON)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-CON-01 | Every consumption line has `measurement_method` and evidence (ADR-0003). | Production | SVC | D-010 | — |
| BR-CON-02 | `UNMEASURED_BY_DIFFERENCE` consumption is PROVISIONAL, opens a case, and blocks FINAL indicators. *(D-144 B-1, M5 step 7: no quantity typed — the posting consumes everything the WO has of that lot at the work center; a reason is required; the case `UNMEASURED_CONSUMPTION` is opened in the same transaction and the database refuses the posting without it.)* | Production/Traceability | SVC | D-010 | by-difference test |
| BR-CON-03 | Consumption cannot exceed available quantity of that lot at that work center. | Inventory | SVC | D-015 | over-consume test |
| BR-CON-04 | Shared lot across WOs: consumed quantity allocated once per run; theoretical outputs of alternative parts never summed. | Production | SVC | doc 02 | multi-WO coil test |
| BR-CON-05 | No default backflush: components are never consumed automatically from BOM × output quantity; every consumption is an explicit posting with measured quantity (or PROVISIONAL by-difference, BR-CON-02). | Production | SVC | D-091 | no-backflush test |

## Output (OUT)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-OUT-01 | Input material deducted once (consume leg); outputs are produce legs; no category adds back or re-deducts input. | Production/Inventory | SVC | D-011 | #19 |
| BR-OUT-02 | Good Output → `QC_AREA/PENDING_QC` when inspection required; else a finished item → `QC_AREA/QC_RELEASED` (no disposition, then FG Receipt, BR-FG-01) and a lot-controlled Semi-Finished item → `UNRESTRICTED` at the selected materials location, ready for issue to the next WO. | Production | SVC + DB | D-014, D-107, D-131 | #6; SemiFinishedFlowTest |
| BR-OUT-03 | NG Reworkable → `NG_AREA/REWORK`; NG Rejected → `NG_AREA/REJECTED`; both in pcs of the produced item. | Production | SVC | D-011 | #20 |
| BR-OUT-04 | Process Scrap posted in measured kg to scrap item per material grade with reason code. | Production | SVC | D-011 | #21 |
| BR-OUT-05 | Reusable Remnant = lot split to child lot with measured qty and dimensions; conserves quantity. | Production/Materials | SVC | DD-04 | #22 |
| BR-OUT-06 | Rework Order consumes `REWORK` pcs and produces Good (→ PENDING_QC) and/or Rejected; genealogy preserved. | Production/Quality | SVC | D-011 | rework test |
| BR-OUT-07 | Over-reporting guard: if reported pcs exceed `T` by more than tenant guard (default 0%), posting requires supervisor confirmation. *(M5 with theoretical output T and the variance indicators — D-111.)* *(Built M5 step 8, D-144 B-2: guard 0 %; the poster gives a reason (`overReportReason`), the posting goes through marked over-reported and opens case `OVER_REPORT`.)* | Production | SVC | doc 02, D-111 | over-report test |
| BR-OUT-08 | At most one regular Production Posting per (run, production date, shift): unique key `(tenant_id, run_id, production_date, shift_id)` for regular postings; corrections and reversals are exempt and reference the original posting. | Production | DB + SVC | D-058 (D-B2-12) | duplicate-posting test |
| BR-OUT-09 | Paired blanking posts measured sheet consumption once, then Good/NG for each of the two items from the WO routing snapshot. Each output item has its own lot and genealogy to the same input lots. | Production / Inventory | SVC + DB | D-132 | PairedBlankingTest |

## Quality & FG (QC / FG)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-QC-01 | Uninspected quantity cannot be released; partial disposition splits the inspection lot. | Quality | SVC | doc 01 | #6 |
| BR-QC-02 | QC disposition outcomes: `PENDING_QC → QC_RELEASED / HOLD / REWORK / REJECTED`; `HOLD → PENDING_QC / REJECTED`. Releasing Semi-Finished output sends the approved lot to the selected materials location as `UNRESTRICTED` (D-131). | Quality | SVC | D-014 | state tests |
| BR-QC-03 | The person who reported production output cannot release QC for the same lot (SoD). | Core/Quality | POL | doc 05 | SoD test |
| BR-QC-04 | A tenant may configure a separate quarantine location under Quality custody for `REJECTED` and `HOLD` quantities; the move is an inventory transfer (status unchanged). Without that configuration D-014/DD-01 applies (QC Area, Production custody until disposition). | Quality/Inventory | SVC | D-064 | quarantine test |
| BR-FG-01 | FG Receipt is a separate transaction `QC_AREA/QC_RELEASED → FG_WAREHOUSE/UNRESTRICTED`; QC accept alone never changes FG stock. | Warehouse/Inventory | SVC | D-014 | #7 |
| BR-FG-02 | Only `UNRESTRICTED` FG minus allocations is available for picking/shipment. | Warehouse | SVC | D-014 | delivery concurrency |
| BR-FG-03 | Shipment posts `FG/STAGING → V_CUSTOMER` against Delivery Schedule Lines of SO lines (BR-DEM-09, D-034); partial shipments allowed; over-shipment blocked unless tenant tolerance. | Delivery | SVC | doc 01 | #18 |

## Reconciliation & variance (REC)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-REC-01 | Three indicators GYV, PvS, UMV calculated per ADR-0005 with status NOT_CALCULABLE/PROVISIONAL/FINAL. *(M5 step 8: per production posting in `variance_results`, append-only versions with inputs snapshot; CP version in force at the production date, SY of the WO's routing version, NW snapshotted by the WO else in force; UMV needs weighed scrap in KG or "No scrap" (D-144 B-5); FINAL with the WO close in step 9.)* | Traceability (Reconciliation) | SVC | D-012 | #2–#5, #23 |
| BR-REC-02 | Three distinct terms (D-024): **Unexplained Material Variance** (calculated indicator, never called loss); **Actual Material Loss** (only when an investigation proves physical loss — evidence, approval, stock adjustment, case resolution `ACTUAL_MATERIAL_LOSS_CONFIRMED`); **Physical Stock Discrepancy** (counted minus book from an approved stock count, resolution `PHYSICAL_DISCREPANCY_CONFIRMED`). Menus and general indicators use "Material Variance". | All UI/reports | UI + report templates review | doc 02, D-024 | copy review |
| BR-REC-03 | Tolerance breach (abs AND %) on FINAL indicator opens case; without configuration the strict default applies: any unexplained FINAL variance beyond the measurement floor opens a case — UMV when `|v| > scale_resolution × number_of_weighings`; pcs indicators (GYV, PvS) when `|v| ≥ 1 pc` (inclusive: any non-zero piece variance) *(D-061, D-075)*. Tolerance test covers UMV exactly at the floor (no case) and GYV ±1 pc (case). *(Built M5 step 9a, D-145 C-4/C-5: evaluated on the WO result at close / on demand; tolerance per item + plant (Planning Parameters), else tenant default (Reconciliation Settings), else strict; UMV floor = scale resolution × weighings (consumption weighed + scrap legs); one open `VARIANCE_BREACH` case per WO.)* | Traceability | SVC | ADR-0005 | tolerance test |
| BR-REC-04 | Case cannot be closed without FINAL indicator or approved exception; resolution by cause code, optional adjustment with maker-checker. *(Built M5 step 9b, D-145 C-1/C-3/C-6: Required → Explained (PRL/PPC, resolution type + explanation + evidence text) → Closed by INV/CSA, never the explainer, or back to Required with a reason; a variance / over-report case closes on a FINAL WO result or as APPROVED_EXCEPTION; unmeasured consumption only as APPROVED_EXCEPTION; ACTUAL_MATERIAL_LOSS_CONFIRMED names a POSTED stock adjustment of the plant.)* | Traceability/Inventory | SVC + POL | doc 02 | case test |
| BR-REC-05 | Reversal of an included document reopens indicators to PROVISIONAL with versioned history. | Traceability | SVC | ADR-0005 | reversal test |

## Stock count (CNT)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-CNT-01 | Count uses snapshot at cut-off per location; movements after snapshot tracked as deltas *(freeze vs snapshot OPEN O-006)*. | Inventory | SVC | O-006 | count cutoff test |
| BR-CNT-02 | Blind count option hides book quantity from counter. | Inventory | UI + API field exclusion | O-014 | — |
| BR-CNT-03 | Counter cannot approve own count variance; adjustment posts via ledger with reason/evidence. | Inventory/Core | POL | doc 05 | SoD test |

## Approval, audit, notification, exchange (APR / AUD / NTF / XCH)
| ID | Rule | Owner | Enforce | Source | Test |
|---|---|---|---|---|---|
| BR-APR-01 | Maker ≠ checker for adjustments, reversals, period reopen, substitutions, count variances above threshold. | Core | POL | D-007 | SoD tests |
| BR-APR-02 | Approval from push/notification opens review screen; never one-tap execution; step-up auth for high-risk. | Core | UI + POL | doc 07 | #14 |
| BR-AUD-01 | Every posting, approval, permission change, export, import, login/tenant switch emits immutable audit event. | Core | SVC | doc 05 | audit test |
| BR-NTF-01 | Notifications from outbox; one logical inbox item per recipient per event; permission re-checked on open. | Core | SVC | doc 07 | #14 |
| BR-XCH-01 | Export uses the same QueryDefinition and scope as grid. | Core | SVC | ADR-0008 | #13 |
| BR-XCH-02 | Import posts through domain services with idempotency; never direct ledger writes. | Core | SVC | doc 08 | #15 |

## Daily Recovery (D-134, effective 2026-11-18)

| Rule | Behaviour | Evidence |
|---|---|---|
| BR-PLN-REC-01 | DAILY_RECOVERY_V1 net = max(0, outstanding firm requirement + buffer - eligible FG - Before Check - QC Accepted awaiting receipt - remaining timely WO). Shared stocks are allocated once before filters. Posted Good is excluded from remaining WO. | DailyRecoveryTest; doc 36 |
| BR-PLN-REC-02 | Positive net is rounded to whole editable batch after an editable minimum (default 500 PCS); zero net proposes zero. Missing batch/BOM is explicit. Shift I-III overrides require an audited reason. | RecoveryCalculationTest |
| BR-PLN-REC-03 | Saved source fingerprint and If-Match protect SPK creation. A plan links at most one existing-lifecycle Draft WO; retries return the same WO. Further same-day planning creates a new immutable-linked revision. No physical posting occurs. | DailyRecoveryTest |

## Material ownership foundation — D-135

| ID | Rule | Authority |
| --- | --- | --- |
| BR-OWN-01 | A customer-owned receipt requires lot control. One immutable owner follows splits, production output, NG, QC, FG receipt, delivery and reversal. Supplier is separate from owner. | D-133, D-135; doc 37 |
| BR-OWN-02 | Customer material may issue only to a WO for the same customer. Allocation/pick/shipment must serve that owner customer. An unassigned WO uses company material only. | D-135 |
| BR-OWN-03 | One production posting, including its Good, NG and scrap outputs, uses one owner. Mixed-owner processing and cross-customer exceptions are unavailable. | D-135 |
| BR-OWN-04 | New RM lots use the owner's configured code and receipt date; finished output with an attributed customer uses that customer's code and production date. Shared daily series are atomic across items. Historical numbers and idempotent replies are preserved. | D-133, D-135 |

~~The foundation has a temporary integration boundary: aggregate automatic planning refuses customer-owned physical stock until owner-aware demand pegging is implemented (doc 37).~~ Replaced by owner-aware planning below (doc 39 slices 1–4); `409 OWNER_PEGGING_REQUIRED` no longer exists.

## Owner-aware planning — D-141, D-156, D-157 (doc 39)

| ID | Rule | Enforcement | Authority | Acceptance |
| --- | --- | --- | --- | --- |
| BR-OWN-05 | Every planning supply carries its owner — the lot owner, an inbound line's owner, a work order's production customer (remaining output), else the company — and every demand its customer. Customer-owned supply covers only that customer's demand; company supply is shared and counted once. MPS, MRP, Daily Recovery and Generate SPK net this way. | SVC | D-141, D-156, D-157 | `MpsOwnerEngineTest`, `MrpOwnerTest`, `OwnerAwareRecoveryTest`, `MaterialOwnershipTest` |
| BR-OWN-06 | A customer's need uses its own supply first (D-1), then company supply; company supply goes to the earliest due date first, then firm before forecast, then customer code (D-2). | SVC | D-141 | `MpsOwnerEngineTest` |
| BR-OWN-07 | A customer *supplies* a material once it owns a lot of it or has an open inbound line of it with that owner (D-4). Company material covers that customer's need of that material only when the customer is marked *Company material may top up* (D-3); otherwise the shortfall is *Customer to supply* and never a company buy. | SVC | D-141, D-157 | `MrpOwnerTest` (acceptance #3), `PlanningParametersTest` (D-4) |
| BR-OWN-08 | Safety stock is held in company stock only (D-5). The MPS stays one row per item with a per-owner breakdown where customer supply exists (D-6). | SVC + UI | D-141, D-156 | `MpsOwnerEngineTest`, `ppic-mps.spec.ts` |
| BR-OWN-09 | A planned order is split per customer only for customers that supply a material of the item's BOM; everything else is one company order. Release sets the order's production customer on the work order; semi-finished children inherit it. One live work order per MPS order part; a whole order and its parts exclude each other. | SVC + DB (unique index, guard trigger) | D-156, D-157, D-135 | `MrpOwnerTest` |
| BR-OWN-10 | An inbound line's owner may change until something is received against it; a receipt against an owned line takes the same owner. | SVC | D-141 (D-4), D-157 | `PlanningParametersTest` |

## Customer returns and replacement — D-152 (doc 45, A10)

| ID | Rule | Enforcement | Authority | Acceptance |
| --- | --- | --- | --- | --- |
| BR-RET-01 | A customer return (`CRT-`) takes goods of one posted shipment and one item back from `V_CUSTOMER` into a QC area as HOLD; per lot (item without lots: per item) at most what that shipment delivered minus earlier posted returns. Lot and owner never change (D-135). Posted by delivery or the FG warehouse (R-4); reason codes R-7, OTHER with a note. | SVC + DB | D-152 R-3, R-4, R-7 | `CustomerReturnTest` |
| BR-RET-02 | A return never changes what a schedule line delivered (R-2): its legs name no schedule line; the kanban stays fulfilled. It opens one replacement obligation (OPEN → PARTIALLY_REPLACED → REPLACED; CANCELLED; VOIDED when the return is reversed). | SVC + DB | D-152 R-2 | `CustomerReturnTest` |
| BR-RET-03 | Cancelling an obligation is asked by delivery / planning and decided by a second person with `delivery.replacement.approve`, never the requester (R-5, D-060); a refused request leaves it open. Only an open obligation changes. | SVC + DB | D-152 R-5 | `CustomerReturnTest` |
| BR-RET-04 | Reversal (§3.4a): a shipment with a posted return is reversed only after the return; a return is reversed only while nothing of its obligation was replaced. | SVC + DB | D-152 | `CustomerReturnTest` |
| BR-RET-05 | Returned goods are decided through the existing hold flow (R-9: reject in policy; release asked by QCI, approved by QCS; no rework from hold). Such QC decisions are marked — also a later release from the NG area of returned goods rejected there — and never reopen or hold the reconciliation of the work orders that made the lot (R-10); `quality.dispositions.fromCustomerReturn` keeps them out of production NG. Returned goods of a lot at a QC/NG stock line are decided first and on their own (a decision up to what is left of them is theirs); goods leaving the line otherwise (e.g. scrapped) count as production stock first, as returned goods only once the line holds less than the returned pool. A return is reversed only before QC decided its goods. | SVC + DB | D-152 R-9, R-10 | `CustomerReturnTest` |
