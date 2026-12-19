# Handoff
Updated: 2026-12-18 by Claude Code (Opus 5.5)
## Goal
M7 Siap Pilot (doc 44): Phase A order now A19 → A18 → A20 → A16 → A17 → A15 PR-2 → A8 (doc 55 §3). Running backlog: doc 51.
## Done
- A19 single-operator mode DONE: #162 backend, #163 UI (main `efa31c8`). Decisions D-160..D-168 (docs 49–55).
- Master data for production prepared outside the repo: `docs/import-prod/` (never commit, Kenco data).
- Dev workers crash-looped whenever Docker Desktop started (postgres/redis have no restart policy, the workers had one): fixed on `fix/dev-worker-restart` (`47e42e82`); the rendered server config is unchanged. Committed, not pushed.
## In progress
- A16 PR-1 merged #166 (main `967593a`). A16 PR-2 on `feat/a16-pr2-finished-pairs`: finished pairs (R-3) with MPS one planned order per pair (R-6), MRP, Daily Recovery, Generate SPK, output without a work order, Control Tower supply of the second part, MPS/routing/Daily Recovery screens. Migration `2026_12_19_007700_add_finished_pairs`. Details and limits: doc 53 §4a. Full suite 691 green, independent review without P1/P2 left; committed, not pushed.
## Next step
1. Owner "Push + PR" for A16 PR-2, then "cek ci dan merge".
2. A16 PR-3: import pair columns + `<ID PART>-<TAHAP>` items (R-5, R-10), "per cycle" labels (routing, MRP, MPS, WO), SPK two outputs per line (R-8), guides, UAT. Then A17 → A15 PR-2 → A8.
## Decisions
- Every second-person check except SoD-06 goes through `eora_self_approval_ok()` (built-in role SUP at tenant scope + switch on); test S-8 fails if a new check bypasses it (A17 must use it).
- Each item: decision sheet → owner approval → branch → serial full suite + pint + phpstan → independent review until no P1/P2 → "Push + PR" → "cek ci dan merge" (merge commit, never --auto).
## Open issues / risks
- After deploying A19 the db-bootstrap service must run (it does on `docker compose up -d --build --wait`) so `lifecycle_api` gets the new rule.
- Owner: fix `docs/import-prod/02 Customers.xlsx` codes; confirm plant P1; import on/before 2026-12-21 or regenerate; update office PC (at `a3f9544`).
- `eora_m2s2` db-migrate failure of 2026-12-15 (`006200`, "text to patch is not there exactly once") is closed: `006200` needs the guard text that `005200` has since `867411e0`, so a database migrated before that commit cannot take it. That dev database was recreated on 2026-12-16. The office PC already has `006200`, and no older migration changed since `a3f9544`.
## Commands
- dev: see docs/runbook and apps/api/README.md  test: `~/.cache/eora-validation/t.sh <log> <paths>` (serial, never --parallel)  web: `npx -y pnpm@12.10.1 typecheck|lint|test`
- migrate test DB: `dc.sh run --rm -e DB_DATABASE=eora_test --entrypoint php db-migrate artisan migrate --database=pgsql_owner --force`; bootstrap: `dc.sh run --rm -T --no-deps -v $A/database:/app/database db-bootstrap`
