# Handoff
Updated: 2026-12-16 by Claude Code (Opus 5.5)
## Goal
M7 Siap Pilot (doc 44): finish Phase A (A16, A17, A15 PR-2, A14, A7–A9), then Phase B. Running backlog: doc 51.
## Done
- A1–A6, A10–A13 merged; A15 PR-1 output without a work order (#153, migration 007300).
- Decisions D-160..D-165 recorded (docs 49–54); deps fix #154; pgbouncer stale-pid fix #156. main `d221e6f`, no open PRs.
- Master data for production prepared outside the repo: `docs/import-prod/` (00 BACA DULU + 02–14, generator `_alat/gen_import.py`), tested through the real import pipeline locally with 0 errors. Never commit it (Kenco data).
## In progress
- Nothing mid-edit. Owner was asked to choose A16 or A17 next.
## Next step
1. A16 (doc 53, D-164): paired output for COIL, finished paired outputs, MPS for finished pairs, KG per stroke, SPK both sides, import pairing columns and `<ID PART>-<STAGE>` side items. Blocks Routing/BOM import of RH/LH parts.
2. A17 (doc 54, D-165): role RPR, repair area, Rework Order (RWO) + REWORK_POSTING (RWK) Good → PENDING_QC / Reject, marked repaired stock out of WO finality, HOLD → Rework, FG_RECALL.
3. A15 PR-2 (doc 49): report form desktop/PWA, review list, overdue finding in Control Tower, notifications, guides, UAT.
4. A8 UAT after A15–A17; A14 plan; A7/A9 with the owner.
## Decisions
- See D-160..D-165 in docs/13. Each milestone item: decision sheet → owner approval → feature branch → serial full suite + pint + phpstan → independent review until no P1/P2 → "Push + PR" → "cek ci dan merge" (merge commit, never --auto).
## Open issues / risks
- Owner: fix `docs/import-prod/02 Customers.xlsx` codes to AMI/DPM/SJM/SUP; confirm prod plant code (P1 assumed); import on/before 2026-12-21 or regenerate; 36 skipped parts; RH/LH pattern for 18 suggested pairs; update office PC (at `a3f9544`) for #156.
- Local validation stack eora_m2s2 rebuilt 2026-12-16 (works). Owner stack `eora` on the Mac: workers restarting, untouched.
## Commands
- dev: see docs/runbook and apps/api/README.md  test: `~/.cache/eora-validation/t.sh <log> <paths>` (serial, never --parallel)  web: `npx -y pnpm@12.10.1 typecheck|lint|test`
