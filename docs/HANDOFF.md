# Handoff
Updated: 2026-12-17 (malam) by Claude Code (Opus 5.5)
## Goal
M7 Siap Pilot (doc 44): Phase A order now A19 → A18 → A20 → A16 → A17 → A15 PR-2 → A8 (doc 55 §3). Running backlog: doc 51.
## Done
- A19 single-operator mode DONE: #162 backend, #163 UI (main `efa31c8`). Decisions D-160..D-168 (docs 49–55).
- Master data for production prepared outside the repo: `docs/import-prod/` (never commit, Kenco data).
## In progress
- A20 merged #165 (main `5824533`). A16 PR-1 on `feat/a16-rh-lh-paired` (committed, not pushed): paired coil input (R-2) — migration `007600_add_paired_coil_input`, WO release, MRP (incl. Daily Recovery Drafts via the paired routing in force), MaterialCapacity; test `PairedCoilTest`; docs 15/17/26/53 §4a. Full suite 681 green; review P2s fixed; finished pairs (R-3) moved to PR-2.
## Next step
1. Owner "Push + PR" for A16 PR-1, then "cek ci dan merge".
2. A16 PR-2: finished pairs (R-3) with MPS one planned order per pair (R-6), MRP, Daily Recovery/Generate SPK supply of the second side, output without WO for both sides.
3. A16 PR-3: import pair columns + `<ID PART>-<TAHAP>` items (R-5, R-10), "per cycle" labels (routing, MRP, MPS, WO), SPK two outputs per line (R-8), guides, UAT. Then A17 → A15 PR-2 → A8.
## Decisions
- Every second-person check except SoD-06 goes through `eora_self_approval_ok()` (built-in role SUP at tenant scope + switch on); test S-8 fails if a new check bypasses it (A17 must use it).
- Each item: decision sheet → owner approval → branch → serial full suite + pint + phpstan → independent review until no P1/P2 → "Push + PR" → "cek ci dan merge" (merge commit, never --auto).
## Open issues / risks
- After deploying A19 the db-bootstrap service must run (it does on `docker compose up -d --build --wait`) so `lifecycle_api` gets the new rule.
- Owner: fix `docs/import-prod/02 Customers.xlsx` codes; confirm plant P1; import on/before 2026-12-21 or regenerate; update office PC (at `a3f9544`).
## Commands
- dev: see docs/runbook and apps/api/README.md  test: `~/.cache/eora-validation/t.sh <log> <paths>` (serial, never --parallel)  web: `npx -y pnpm@12.10.1 typecheck|lint|test`
- migrate test DB: `dc.sh run --rm -e DB_DATABASE=eora_test --entrypoint php db-migrate artisan migrate --database=pgsql_owner --force`; bootstrap: `dc.sh run --rm -T --no-deps -v $A/database:/app/database db-bootstrap`
