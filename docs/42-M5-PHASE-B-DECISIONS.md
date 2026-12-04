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
