# Handoff
Updated: 2026-12-17 (malam) by Claude Code (Opus 5.5)
## Goal
M7 Siap Pilot (doc 44): Phase A order now A19 → A18 → A20 → A16 → A17 → A15 PR-2 → A8 (doc 55 §3). Running backlog: doc 51.
## Done
- A19 single-operator mode DONE: #162 backend, #163 UI (main `efa31c8`). Decisions D-160..D-168 (docs 49–55).
- Master data for production prepared outside the repo: `docs/import-prod/` (never commit, Kenco data).
## In progress
- A18 PR-1 merged #164 (main `825ee0c`). A20 on `feat/a20-clean-tenant` (committed, not pushed): `eora:tenant:rename` (+ `--list`, audited `tenant.renamed`), migration 007500 (provisioner UPDATE(name) only), runbook `M6-SERVER-WINDOWS.md` §13, doc 55 §9. Full suite 677 + perf gate rerun green; review: no P1, P2 runbook fixed.
## Next step
1. Owner "Push + PR" for A20, then "cek ci dan merge".
2. Owner runs runbook §13 on the office PC (after fixing `docs/import-prod/02 Customers.xlsx` codes).
3. Next items: A16 → A17 → A15 PR-2 → A8; A18 follow-up targets (approvals inbox, imports, planned orders, inventory requests).
## Decisions
- Every second-person check except SoD-06 goes through `eora_self_approval_ok()` (built-in role SUP at tenant scope + switch on); test S-8 fails if a new check bypasses it (A17 must use it).
- Each item: decision sheet → owner approval → branch → serial full suite + pint + phpstan → independent review until no P1/P2 → "Push + PR" → "cek ci dan merge" (merge commit, never --auto).
## Open issues / risks
- After deploying A19 the db-bootstrap service must run (it does on `docker compose up -d --build --wait`) so `lifecycle_api` gets the new rule.
- Owner: fix `docs/import-prod/02 Customers.xlsx` codes; confirm plant P1; import on/before 2026-12-21 or regenerate; update office PC (at `a3f9544`).
## Commands
- dev: see docs/runbook and apps/api/README.md  test: `~/.cache/eora-validation/t.sh <log> <paths>` (serial, never --parallel)  web: `npx -y pnpm@12.10.1 typecheck|lint|test`
- migrate test DB: `dc.sh run --rm -e DB_DATABASE=eora_test --entrypoint php db-migrate artisan migrate --database=pgsql_owner --force`; bootstrap: `dc.sh run --rm -T --no-deps -v $A/database:/app/database db-bootstrap`
