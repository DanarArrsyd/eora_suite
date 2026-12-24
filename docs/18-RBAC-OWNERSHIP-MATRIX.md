# 18 — RBAC Matrix and Data Ownership

Roles are **default templates** a tenant may copy and adjust (doc 05); permissions are the enforced unit. Every grant is evaluated with scope `tenant + company + plant + (warehouse | work_center)`. **D-060 (2026-10-11):** the templates in §1 are the default role templates; no quantity thresholds in early V1 — every sensitive action (reversal, adjustment, QC release beyond policy, version approvals) requires an independent second approver; thresholds become tenant configuration later; no vendor-support impersonation in V1.

Legend: **V** view · **C** create/edit draft · **S** submit · **P** post/execute · **A** approve (maker ≠ checker) · **R** request reversal/correction · **X** export · — none. Scope column = default data scope of the template.

## 1. Role templates
| Code | Role | Default scope |
|---|---|---|
| PSA | Platform Super Admin (vendor) | platform only; no tenant data |
| CSA | Company Super Admin | tenant/company |
| MAD | Module Admin | tenant, assigned modules |
| PPC | PPIC Planner | plant |
| MAT | Materials PIC (RM warehouse) | plant + assigned warehouses |
| PRL | Production Leader | plant + assigned work centers |
| OPR | Production Operator | assigned work centers, own runs |
| QCI | Quality Inspector | plant |
| QCS | Quality Supervisor | plant |
| RPR | Repair (D-165, A17) | plant |
| FGW | FG Warehouse | plant + FG warehouses |
| DLV | Delivery | plant |
| INV | Inventory Controller | plant |
| APR | Approver (add-on role) | as assigned |
| AUD | Auditor/Viewer | tenant read-only |
| SUP | Supervisor (D-126) | tenant; every permission of the catalogue, also those added later |

## 2. Permission matrix (core vertical slice)
| Permission (resource.action) | CSA | PPC | MAT | PRL | OPR | QCI | QCS | FGW | DLV | INV | AUD |
|---|---|---|---|---|---|---|---|---|---|---|---|
| demand.po | V | VCS P(revise) | V | — | — | — | — | V | V | — | V |
| planning.wo | V | VCSP | V | V | V(own WC) | V | V | V | V | V | V |
| planning.wo.approve *(D-109: release of a manual WO by a second person)* | A | — | — | — | — | — | — | — | — | — | — |
| planning.control_tower | V | V X | V | V | — | V | V | V | V | V | V |
| materials.issue | V | V | VCSP | V (accept custody P) | — | — | — | — | — | V | V |
| materials.return | V | V | VP (receive) | VCS | VC | — | — | — | — | V | V |
| materials.return_to_sender *(A10, D-152)* | V | V | VC | — | — | V | V | — | — | V A | V |
| production.spk (SPK per Line, D-138; ¹ Generate SPK D-139 also needs `planning.wo.create` + `planning.wo.submit`, and releases the WOs it creates without a second person) | VP (release) | VCP (create, release, close, generate¹) | — | V | — | — | — | — | — | — | V |
| production.run | V | V | V | VCSP | VCS (own) | V | V | — | — | V | V |
| production.posting (consume/output/scrap) | V | V | V | VCSP | VCS | V | V | — | — | V | V |
| production.unplanned.report (D-162) | V | V | — | VCP | VCP (own WC) | V | V | — | — | V | V |
| production.unplanned.review (D-162, never own report) | V | VP | — | VP | — | — | — | — | — | — | V |
| production.lot_split (remnant) | V | V | V (accept) | VCSP | VC | — | — | — | — | V | V |
| quality.inspection | V | V | — | V | — | VCSP | VCSP | V | — | V | V |
| quality.disposition.release | V | V | — | — | — | P (≤ threshold) | P A | V | — | V | V |
| warehouse.fg_receipt | V | V | — | — | — | V | V | VCSP | V | V | V |
| delivery.allocate/pick/ship | V | V | — | — | — | — | — | VP (pick) | VCSP | V | V |
| materials.receipt *(M3-D1, D-096)* | V | V | VCSP | — | — | — | — | — | — | V | V |
| materials.incoming_release *(M3-D1, D-062)* | — | — | V | — | — | VP | VP | — | — | V | V |
| materials.transfer *(M3-D1, D-048)* | — | — | VCSP | — | — | — | — | VCSP | — | VCSP | V |
| inventory.stock *(M3-D1; export via exchange.export)* | V | V | V | V | V | V | V | V | V | V | V |
| inventory.stock_count | V | V | VC (count) | VC (count WC) | — | — | — | VC (count) | — | VCSPA | V |
| inventory.adjustment | R A | — | R | R | — | — | — | R | — | VCS R | V |
| inventory.opening *(D-143)* | V A | — | — | — | — | — | — | — | — | VC | V |
| inventory.reversal | R A | R | R | R | — | R | R | R | R | R A | V |
| inventory.period.close | A | — | — | — | — | — | — | — | — | VP | V |
| inventory.period.reopen | R A (D-102: A by another CSA) | — | — | — | — | — | — | — | — | — | V |
| recon.case | V A | V | V | VC (evidence) | — | V | V | — | — | VCS A | V |

*Built M5 (D-144/D-145): `recon.case.view` CSA, PPC, MAT, PRL, QCI, QCS, INV, AUD; `recon.case.create` (explain) PRL, PPC; `recon.case.approve` (decide) INV, CSA — never the explainer; `recon.result.create` (reconcile a WO) PPC, INV; `recon.settings.create` CSA. SUP holds all.*

| core.approval (any) | A | — | — | — | — | — | A(QC) | — | — | A | — |
| core.users_roles | VCP | — | — | — | — | — | — | — | — | — | V |
| core.audit | V X | — | — | — | — | — | — | — | — | V | V X |
| exchange.export (per resource) | X | X | X | X | — | X | X | X | X | X | X |
| exchange.import (per template; D-081: post = commit, plus the target master's create permission) | C S P A | C S | C S | — | — | — | — | — | — | C S | — |

APR role adds `A` on configured entities; it never adds `P` on the same document it approves.

### Master data (M2, doc 29 §3 M2-D1, D-072)
| Resource | CSA | PPC | MAT | INV | QCS | PRL, QCI, FGW, DLV, AUD |
|---|---|---|---|---|---|---|
| `master.org` (company, plant, warehouse, location, work center, machine, die) | VC | V | V | V | V | V |
| `master.part` (item, UOM, spec, customer, customer part, supplier) | VC | VC | VC | VC | V | V |
| `master.routing` (process type, routing, BOM, BOM–routing map) | VCSA | VCS | V | V | V | V |
| `master.conversion` (NW, conversion profile) | VCSA | V | V | V | VA | V |
C = create and edit (organisation and part master have no approval lifecycle). `master.*.approve` is sensitive (D-B1-25); maker ≠ checker per version (D-060). TENANT_ADMIN, OPR, MAD and APR get no master permission by default. Export uses `exchange.export` with the view permission. Existing tenants receive later template additions through `eora:tenants:sync`.

### M4 as implemented (D-107..D-118, seeded by migrations 002600..003500)
The role templates below are what `eora:tenants:sync` grants; they supersede the planning rows of §2 and §5 where these differ. Letters as §3.

| Resource | Templates | Used for |
|---|---|---|
| `demand.sales_order` | V: AUD CSA DLV FGW PPC · C S P: DLV *(PPC until D-127)* | Draft/edit (C), confirm and change confirmed (P); no second approver (D-108) |
| `planning.wo` | V: all operational roles · C S P: PPC · A: CSA | Draft, ask release (PPC), release by a second person (CSA, D-109); close (P, D-117) |
| `planning.wo_close_exception` | V: AUD CSA INV PPC · R: PPC · A: CSA INV | Ask with reason (PPC), decided by CSA/INV, never who asked (D-117) |
| `materials.issue` | V: AUD CSA INV MAT PPC PRL · C S: MAT · P: MAT PRL | Issue to a work center (MAT, D-110) |
| `materials.return` | V: AUD CSA INV MAT OPR PPC PRL · C: OPR PRL · S: PRL · P: MAT | PRL asks, MAT receives measured qty (D-110) |
| `materials.return_to_sender` | V: AUD CSA INV MAT PPC QCI QCS · C: MAT · A: INV | Defective raw material back to its supplier or owner customer: MAT asks, INV decides, never the requester (A10, doc 45 R-6, D-060) |
| `production.run / production.posting` | V: AUD CSA INV MAT OPR PPC PRL QCI QCS · C S: OPR PRL · P: PRL | Open/close run, post consumption + output + scrap (PRL, D-111). V also lists the released SPK lines on the Production page (A21 PR-5): MAT and OPR work from them without `production.spk.view` |
| `production.rework` | V: AUD CSA INV OPR PPC PRL QCI QCS RPR · C: PRL QCS RPR · P: PRL RPR | Rework orders (C, also cancel) and their results (P); QCS orders but never posts (A17, D-165, doc 54 W-1). RPR also reads parts, organisation, calendar, stock and QC, exports, and may ask a reversal |
| `quality.fg_recall` | V: AUD CSA DLV FGW INV PPC PRL QCI QCS RPR · C: QCI QCS · A: QCS | FG pulled from the warehouse back to repair: an inspector asks, a quality supervisor decides, never who asked; also its reversal (D-169) (A17, D-165, doc 54 W-11) |
| `quality.inspection` | V: AUD CSA FGW INV PPC PRL QCI QCS · C S P: QCI QCS | QC disposition of a Pending QC lot; never by its output reporter (SoD-01, D-113). In a plant that receives released parts at once, the release also posts its FG receipt, without `warehouse.fg_receipt.post` and only for what it released (D-171) |
| `quality.disposition_release` | V: AUD CSA FGW INV PPC · P: QCI QCS · A: QCS | Release out of HOLD/REJECTED, and of customer returns after their repair (D-165): QCI asks, QCS decides (D-113) |
| `warehouse.fg_receipt` | V: AUD CSA DLV FGW INV PPC QCI QCS · C S P: FGW | FG receipt of QC-released goods (D-114) |
| `delivery.shipment` | V: AUD CSA DLV FGW INV PPC · C S: DLV · P: DLV FGW | Allocate/release (C, DLV); pick (P, FGW); ship (P, DLV or FGW) (D-115, D-116); Ship in one act (P, DLV or FGW), which also allocates what it ships (D-171 R-9) |
| `delivery.customer_return` | V: AUD CSA DLV FGW INV PPC QCI QCS · P: DLV FGW | Post a customer return (A10, doc 45 R-4) |
| `delivery.replacement` | C: DLV PPC · A: CSA | Need date and cancellation request (C); cancellation decided by a second person (A, never the requester, R-5, D-060) |
| `traceability.lot_trace` | V: AUD CSA INV | Backward/forward lot trace (D-118) |
| `planning.plan_parameter` *(M5)* | V: AUD CSA INV MAT PPC PRL · C: PPC | Lead times and safety stock per item + plant, changed directly, audited (D-121) |
| `materials.inbound_schedule` *(M5)* | V: AUD CSA INV MAT PPC · C: MAT PPC | Supplier inbound lines: add, edit, cancel with reason (D-087, D-121) |
| `demand.forecast` *(M5)* | V: AUD CSA DLV PPC · C P: DLV *(PPC until D-127)* | Draft forecast versions per customer + plant (C) and activate them (P), no approval (D-122) |
| `demand.sales_order` revise *(M5)* | P: DLV *(PPC until D-127)* | Revise a firm schedule line with a reason (D-122) |
| `planning.mps` *(M5)* | V: AUD CSA MAT PPC PRL · C S: PPC · A: CSA | Calculate, recalculate, adjust a planned order with a reason and cancel a draft (C), submit (S); approve or return with a reason (A), never by anyone who ever calculated, submitted or adjusted it (`mps_contributors`), also in SQL (SoD-07, D-123) |
| `planning.mrp` *(M5)* | V: AUD CSA INV MAT PPC PRL · C: PPC | Run MRP from the plant's approved MPS (C; a read-only snapshot, no approval) and read its planned work orders and material shortages (D-124) |
| `planning.planned_order_release` *(M5)* | P: PPC | Release ticked planned work orders of the latest MRP run of the approved MPS to WO Drafts (D-125); the WO is released by a second person as before (D-109) |

## 3. Separation-of-duties rules (enforced in policy layer)
| SoD-ID | Conflict | Rule |
|---|---|---|
| SoD-01 | Production output reporter vs QC release of same lot; who posted a repair of the lot vs its release (D-165) | different user (BR-QC-03, BR-OUT-06) |
| SoD-02 | Adjustment/reversal maker vs approver | different user, step-up auth (BR-APR-01) |
| SoD-03 | Stock counter vs count variance approver | different user (BR-CNT-03) |
| SoD-04 | Issuer vs custody acceptor (two-step) | different user (BR-ISS-03) |
| SoD-05 | Case owner vs case reviewer/approver | different users (doc 16 §7) |
| SoD-06 | Role administrator granting self elevated rights | blocked; second CSA approval |
| SoD-07 | MPS preparer vs approver | different user (D-123) |

**Single-operator mode (D-167, doc 55, A19):** while a tenant's Supervisor has it on, the holder of the built-in role SUP at tenant scope may be both sides of SoD-01..05 and SoD-07 and of every other second-person check (D-102 (1)(2), D-109, D-113 (3)(4)(5), D-125, D-128 (2), D-143, D-152, D-162); each such decision is recorded as self-approved (`self_approvals`). Every other role keeps the rules above. **SoD-06 never changes.** One database rule (`eora_self_approval_ok`) backs all of them.

Break-glass: time-boxed grant, reason, approver, auto-expiry, full audit (doc 05).

### Implementation (M1 step 5, 2026-10-13; no rule change)
- Catalogue code = `<resource>.<action>` with letters V `view`, C `create`, S `submit`, P `post`, A `approve`, R `request_correction`, X `export`; compound resources written with `_` (`quality.disposition_release`, `delivery.shipment`, `inventory.period_close`, `inventory.period_reopen`, `planning.planned_order_release`); §2 and §5 rows seeded.
- Qualifiers in parentheses ("own WC", "≤ threshold", "pick", "count", "accept", "evidence", "revise", "after confirmation", "QC") grant the letter only; the condition is enforced by that resource's policy in its slice. "V (accept)" on `production.lot_split` for MAT grants V only.
- Templates: §1 codes plus `TENANT_ADMIN` (D-B1-16: `core.users_roles` VCP, `core.audit` V). PSA has no tenant template (platform only). MAD and APR have no matrix column, so they start empty; their content is tenant configuration (D-060, D-068). Warehouse and work-center scopes (MAT, PRL, OPR, FGW) arrive with B2; in B1 an assignment scope is TENANT, COMPANY or PLANT.
- **SUP (D-126, migration 004100):** holds every permission; a trigger on `permissions` gives each new one to the template, and `eora:tenants:sync` brings it to existing tenants (and creates the role in a tenant that does not have it yet). Separation of duties is unchanged: a Supervisor still never approves, releases or decides what they prepared themselves (SoD rules in SQL).
- **D-128 (migration 004300):** master data has one door — only SUP holds `master.part/org/routing/conversion` create/submit and `exchange.import.*`; CSA keeps `master.routing.approve` and `master.conversion.approve` (QCS keeps conversion approve); PPC keeps `planning.plan_parameter.create`. The master rows of §2 and doc 29 predate this.
- **D-127 (migration 004200):** demand entry (`demand.sales_order`, `demand.forecast`, `demand.po` create/submit/post) moved from PPC to DLV; PPC reads. `eora:tenants:sync` removes a permission from template roles once the template gave it up (audited); only `eora_provisioner` may delete `role_permissions` rows. The §2 matrix rows for `demand.*` above predate this move.
- Sidebar (D-126): a signed-in user's menu lists only built screens they may open (`live` + view permission) and, where the item names work permissions (`menu`), only if they hold one of them; `core.audit.view` reads every built screen. Unbuilt or mock screens stay reachable by link but are not listed.
- `sensitive` permissions (D-B1-25 proposed set): `core.users_roles.*`, every `*.approve`, `inventory.adjustment.*`, `inventory.reversal.*`.

## 4. Data ownership matrix (who writes, who reads)
| Entity | Owning module (sole writer) | Writes via | Readers | Cross-module change path |
|---|---|---|---|---|
| Customer PO, releases, forecast, demand consumption | Demand | Demand services | Planning, Delivery, Analytics | event `demand.changed` |
| Work Order, planning snapshots | Planning | Planning services | Production, Materials, Quality, Analytics | `wo.*` events |
| Conversion profiles, SY, NW (engineering data) | Planning (Engineering master) | versioned master data service | Production, Reconciliation | versioning only, no retro edit |
| Material issue/return/custody documents | Materials | Materials services → Inventory posting contract | Production, Inventory, Analytics | `materials.issued` |
| Production runs, measurements, postings (facts) | Production | Production services → Inventory posting contract | Quality, Reconciliation, Analytics | `production.output_posted` |
| Inspection lots, dispositions | Quality | Quality services → Inventory status movement | Warehouse, Planning, Analytics | `qc.disposed` |
| FG receipt, putaway, pick, handling units | Warehouse | Warehouse services → Inventory posting contract | Delivery, Planning | `fg.received` |
| Delivery orders, shipments | Delivery | Delivery services → Inventory posting contract | Demand (outstanding), Analytics | `shipment.posted` |
| Ledger, balances, allocations, periods, counts, adjustments | **Inventory** | `InventoryPostingService` only | all (read) | — |
| Genealogy edges | Inventory (written with posting) | posting service | Traceability | — |
| Variance results, recon cases | Traceability (Reconciliation) | Reconciliation service | Planning, Production, Analytics | `recon.case_opened` |
| Users, roles, approvals, audit, notifications, files, import/export jobs | Core | Core services | all (scoped) | — |
| Read models / dashboards | Analytics | outbox consumers (rebuildable) | all (scoped) | never written by users |
| Sales orders, schedule lines, reallocations, demand exceptions *(added 2026-10-09)* | Demand | Demand services | Planning, Delivery, Analytics | `demand.schedule_changed`, `demand.exception_opened` |
| MPS versions/lines/pegs, planned orders, material requirements | Planning | Planning services | Production, Materials, Analytics | `mps.approved`, `planned_order.released` |
| Business calendars (tenant default, plant override) | Core | calendar service (versioned) | all | `calendar.changed` (rebuild buckets) |
| Substitution approvals | Materials (engineering approval) | Materials services | Production, Planning | `substitution.approved` |
| Downtime events, rework orders | Production | Production services | Planning, Maintenance, Analytics | `production.downtime_recorded` |
| Inspection results, quality holds | Quality | Quality services | Production, Planning | `qc.hold_raised` |
| Delivery confirmations (POD) | Delivery | Delivery services | Demand, Analytics | `delivery.confirmed` |
| Correction requests, idempotency records | Core | Core services | owning module of target | `correction.approved` → owning module executes reversal |

Rule: no module writes another module's tables; cross-module reads use contracts/query definitions; cross-module **read** permission never implies **post** permission (doc 03).

## 5. Phase 3.5 additions (2026-10-09, PROPOSED until backend approval)
| Permission (resource.action) | CSA | PPC | MAT | PRL | QCI | QCS | FGW | DLV | INV | AUD |
|---|---|---|---|---|---|---|---|---|---|---|
| demand.sales_order / schedule | V | VCSP | — | — | — | — | V | V | — | V |

*`demand.sales_order` actions (D-108, M4):* `create` drafts and edits a draft (lines, schedule lines, cancel the draft); `post` confirms and changes a confirmed order (add lines or schedule lines, cancel a firm schedule line); `submit` is not used (no second approver).
| demand.reallocation (D-038) | V | VCS (P after confirmation) | — | — | — | — | — | — | — | V |
| demand.exception | V | VCP (resolve) | — | — | — | — | — | V | — | V |
| planning.mps | V A | VCS (preparer ≠ approver, SoD-07) | V | V | — | — | — | — | — | V |
| planning.planned_order.release | V | VCP | V | V | — | — | — | — | — | V |
| core.calendar | VCP | V | V | V | V | V | V | V | V | V |
SoD-07 *(proposed)*: MPS preparer cannot approve the same MPS version.
Evaluation order for every request: authenticated session → active tenant membership (session) → permission in any role assignment → **scope match** (assignment scope contains the record's company/plant/warehouse/work center) → resource policy (state, SoD, thresholds) → RLS backstop. List endpoints apply the scope as query predicates (QueryDefinition), never as post-filtering.


## Daily Recovery (D-134)
- `planning.recovery.view`: PPC, CSA, AUD templates; plant-scoped read of live planner positions and source details.
- `planning.recovery.create`: PPC template; plant-scoped save of parameters and shift plans.
- Create SPK additionally requires existing `planning.wo.create`; release retains the existing maker/checker process. Tenant sync applies template permissions to existing tenants. Direct SQL guards enforce scoped plan writes and immutable linked history.

## D-135 — Ownership permissions

No new grants or exception permission. Materials receipt/issue, production, QC, FG receipt, delivery and correction use their existing scoped permissions. Receipt owner selection uses the existing customer master read permission. Customer ownership is enforced server-side and in the database; choosing a customer does not expand scope.
