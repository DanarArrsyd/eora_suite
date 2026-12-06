# 42 — M5 Phase B: open rules before code (decision sheet)

Status: **APPROVED, 2026-12-04 (D-144)** — owner: "Approve, pakai usulan"; B-1..B-8 as proposed. Scope of Phase B is already approved (doc 34 §1 steps 7–11, D-120, M5-D7..D9); this sheet only asks the business rules the approved documents leave open ("tanya dulu bila ada aturan bisnis yang belum diputuskan", doc 34 §3). No code before the answers.

## 1. What already exists (audit 2026-12-04, main `3f92d3a`)

| Piece | State |
|---|---|
| Production posting (M4, D-111) | Measured consumption per input lot (`WEIGHED_REMAINING`, `COUNTED_REMAINING`, `WEIGHED_CONSUMED`), output Good / NG rework / NG reject, weighed scrap with reason. DB check already allows `MEASURED_LENGTH` and `UNMEASURED_BY_DIFFERENCE`; the API does not accept by-difference yet. |
| Engineering data | Conversion profiles `COIL_V1` / `SHEET_V1` (T), routing `standard_yield` (SY), item net weight `net_weight_kg` (NW), all versioned. |
| WO close (D-063) | Blocked while material remains at production; close exception with second-person approval. |
| Missing | By-difference posting + case, T per posting, over-report guard, GYV / PvS / UMV results, reconciliation cases, WO card, Control Tower real data for CT-9, FG A/B/C, material shortage, WO status, exceptions (M5-D8). |

Already decided, not asked again: formulas and finality (doc 02, ADR-0003, ADR-0005), strict default tolerance with measurement floor (D-061, D-075, BR-REC-03), case cannot close without FINAL or approved exception (BR-REC-04), reversal reopens (BR-REC-05), reconciliation at WO close + manual (M5-D7), PRL/PPC explain, INV or CSA approve the resolution (M5-D9), CT screens (M5-D8), terms never "loss" / "theft" (BR-REC-02, D-024).

## 2. Questions (proposal in bold)

| # | Question | Proposal | Why |
|---|---|---|---|
| B-1 | By-difference consumption: what quantity? | **No number typed: the posting consumes everything the WO still has of that lot at the work center; a reason is required.** Posting is PROVISIONAL and opens case `UNMEASURED_CONSUMPTION`. | That is what "by difference" means (ADR-0003 §2); a typed number would be an unmeasured guess dressed as a measurement. |
| B-2 | Over-report guard BR-OUT-07 ("supervisor confirmation" when reported pcs > T): how? | **The poster enters a reason; the posting goes through, is marked Over-reported and opens case `OVER_REPORT` for INV/CSA.** No second login on the shop floor. | A blocking two-person confirmation stops the line when the supervisor is away; the case keeps the second person. Default guard 0 % (BR-OUT-07). Changes the BR wording → owner decision. |
| B-3 | Tolerance in M5 | **Tenant default + per item (abs AND %, separately for GYV and UMV), on the Planning Parameters screen; no per-operation level yet.** | Strict default (GYV ≥ 1 pc opens a case) would open a case on nearly every WO; kmi needs per-part values. Per-operation → M7. |
| B-4 | Scale resolution (UMV measurement floor) | **One tenant setting, default 0.1 kg; per-scale master → M7.** | ADR-0005 needs a resolution; there is no scale master yet. |
| B-5 | UMV needs scrap weighed or "zero scrap" confirmed | **Checkbox "No scrap" on the posting (PRL).** | ADR-0005 finality row for UMV. |
| B-6 | "NG classification confirmed" for FINAL | **FINAL once the WO is closed and none of its output is still Pending QC.** | Uses data that exists; no extra confirmation step. |
| B-7 | Does an open case block WO close? | **No. Close runs the reconciliation; open cases stay on the closed WO and show on its card.** | WO close is already blocked by remaining material (D-063); a second block would hold closing for paperwork. |
| B-8 | Missing conversion profile / NW / SY | **Indicator NOT_CALCULABLE with the missing inputs listed; never blocks posting or close.** | ADR-0005 ("by design"). kmi still needs its conversion profiles (file 19 sheet 3). |

## 3. Plan after approval (doc 34 §1, one PR per step, CI + Codex clean, owner merges)

7. `feat/m5-step7-by-difference` — B-1, case table + `UNMEASURED_CONSUMPTION`.
8. `feat/m5-step8-indicators` — T per posting, BR-OUT-07 (B-2), `variance_results` versions, GYV/PvS/UMV, "No scrap" (B-5). Tolerance (B-3) and scale resolution (B-4) move to step 9, where FINAL values are evaluated against them.
9. `feat/m5-step9-reconciliation` — tolerance (B-3) and scale resolution (B-4), engine at WO close + manual, case workflow (explain → approve, D-024 resolutions), WO card, Traceability → Reconciliation Cases, sheet 25 pcs scenario.
10. `feat/m5-step10-control-tower` — read models + freshness (ADR-0016) for the M5-D8 screens; others keep "Mock data".
11. `feat/m5-close` — `eora:demo:m5`, M5 e2e, `docs/uat/M5-UAT.md`, exit checklist; then M6 (staging online) needs its own milestone approval (O-008 hosting first).

## 4. Step 9 — rules (APPROVED, 2026-12-05, D-145: "Approve, pakai usulan")

Audit (main `16be29f`): WO close with blockers (D-063) and close exceptions exist; cases open as `REQUIRED` (steps 7–8); indicators per posting are PROVISIONAL. Missing: WO-level result and FINAL, tolerance and scale settings, the case workflow, a cases screen, a WO card. No file-attachment service exists yet; moving leftover material to another WO's allocation (D-063 option 2) has no document yet (MAT_TRANSFER is location to location).

| # | Question | Proposal | Why |
|---|---|---|---|
| C-1 | Case workflow in M5 (doc 16 §7 has 6 states) | **Three steps: Required → Explained (PRL/PPC: cause, resolution type, evidence text) → Closed (INV/CSA approve, never the explainer) or back to Required (reject with reason). Reopen = a new case.** The doc 16 states stay the target for M7. | Same maker-checker as M5-D9 with fewer clicks; the full chain needs owners and due dates not decided. |
| C-2 | Evidence | **Text in M5** (measurements, scale id, note, document numbers); file attachments with the attachment service (M7). | No upload service exists; building one is its own scope (security, storage, AV). |
| C-3 | Resolution `ACTUAL_MATERIAL_LOSS_CONFIRMED` | **Names a POSTED stock adjustment (its number) made through the existing two-person adjustment; the case does not post stock itself.** `PHYSICAL_DISCREPANCY_CONFIRMED` → M7 (stock count). | D-024 needs an adjustment; reuse the approved flow instead of a second one. |
| C-4 | Where tolerance and scale live (B-3, B-4) | **Tenant default (GYV abs pcs + %, UMV abs kg + %) and scale resolution on a small *Reconciliation settings* page (Master Data, CSA); per item on Planning Parameters (PPC).** | Matches who maintains each today. |
| C-5 | WO-level result | **At WO close: one result per WO summing its postings (T, pieces, Ckg, scrap); FINAL when no output is Pending QC and no posting consumed by difference (else PROVISIONAL with the reason); breach on FINAL opens `VARIANCE_BREACH`. PPC/INV can recalculate a WO on demand (new version).** | B-6, ADR-0005 finality, M5-D7. |
| C-6 | Unmeasured / over-report cases | **Closed by the same workflow; an unmeasured case closes only as an approved exception ("measurement impossible", BR-REC-04).** | BR-REC-04. |
| C-7 | Leftover material to another WO (D-063 option 2) | **Not in step 9: return or close exception cover close today; WO-to-WO reallocation becomes its own small item after M5.** | Keeps step 9 to reconciliation; no blocker for kmi. |

Implementation (9b): the step after Required is stored as status `EXPLAINED`; permissions `recon.case.create` (explain: PRL, PPC) and `recon.case.approve` (decide: INV, CSA); an over-report case follows BR-REC-04 like a variance case.

Proposed split: **9a** tolerance + scale + WO result + FINAL + `VARIANCE_BREACH` (API, WO card); **9b** case workflow + Traceability → Reconciliation Cases screen + sheet 25 pcs scenario. One PR each.

## 5. Step 10 — Control Tower real data (APPROVED, 2026-12-05, D-146: "Approve, pakai usulan")

Audit (main `48d32aa`): the Control Tower web screens (CT-0 … CT-10) run on typed mock sources (`apps/web/modules/ppic/mock`) with a "Mock data" label; their contracts are `apps/web/modules/ppic/contracts.ts`. The live data behind the M5-D8 screens exists: schedule lines + forecast lines (weekly netting, D-040/D-041), `stock_balances` by stock status, released work orders with `work_order_materials.required_qty` and `due_date`, production postings, `variance_results`, `recon_cases`. No `ct.*` QueryDefinition and no read-model (projection) table exists yet. Permission `planning.control_tower.view` exists (PPC VX, other roles V).

| # | Question | Proposal (bold) | Why |
|---|---|---|---|
| D-1 | Read models (ADR-0016 §1) | **M5: live QueryDefinitions on the ledger tables, no projection tables. `meta.freshness {source: "live", lagSeconds: 0, stale: false}`; the badge shows "Live · as of". Projections + outbox consumers + rebuild command come when the doc 20 performance gate needs them (staging, M6+).** | One plant, demo volume: live queries meet the p95 targets and cannot drift from the ledger. A projector needs lag monitoring that does not exist yet. ADR-0016 stays the target; this changes its timing → owner decision. |
| D-2 | Which screens go live (M5-D8) | **CT-9 Weekly demand (`ct.weekly-demand`), CT-7 FG availability (`ct.fg-availability`), CT-8 Delivery risk with supply classes A/B/C (`ct.delivery-risk`), CT-10 WO progress incl. material-short flag (`ct.wo-progress`), and CT-0 Overview (4 KPIs, exception queue, due-vs-supply chart, flow strip).** All other CT screens keep their "Mock data" label. | The R1 DoD screens; the overview only aggregates the same live sources. |
| D-3 | Class B "planned output" (CT-8, D-043) | **Released / In-progress WOs only: remaining = WO qty − good posted, dated on the WO due date, counted for a schedule line only when due date ≤ the line's due date. Draft WOs and MRP planned orders are not supply.** | Matches "planned output of released WOs before due date" (doc 19 CT-8); planned orders are not a commitment. |
| D-4 | Material shortage rule (CT-10 flag, CT-0 KPI and exception) | **Per released WO and component: still needed = required qty − net issued to the WO; available = UNRESTRICTED stock of that material in the plant, given to WOs in due-date order (earlier WO first). Short when still needed > what is left for it. In the material UOM, never estimated pieces.** | There is no RM allocation document yet; due-date order stops two WOs from counting the same coil. |
| D-5 | Exception queue (CT-0) | **Delivery at risk (CT-8), material shortage (D-4), Pending QC older than 24 h, open reconciliation cases (Required / Explained); ranked by due date then quantity. Conversion-not-calculable and material-idle stay out until their screens are live.** | Only exceptions whose source is live; no mock rows mixed into real ones. |
| D-6 | Access | **`planning.control_tower.view` + plant scope for every `ct.*` resource; a widget whose module view permission the user lacks (demand, inventory, planning, recon) shows a locked state, not zero (doc 19 §2). Export XLSX on the live lists with the same query scope.** | Doc 19 §2 and CT-A6. |

Implementation (step 10, no migration): query resources `ct.weekly_demand`, `ct.delivery_risk`, `ct.fg_availability`, `ct.wo_progress` (shared SQL `CtSql`, the same as MPS for supply classes) and `GET /planning/control-tower/overview`; the overview counts the same rows the cards drill to. The CT-9 page shows the weekly panel live; its schedule-line list and blanket panel stay sample data until their own step.
