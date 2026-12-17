# Handoff
Updated: 2026-12-17 (malam) by Claude Code (Opus 5.5)
## Goal
M7 Siap Pilot (doc 44): Phase A order now A19 → A18 → A20 → A16 → A17 → A15 PR-2 → A8 (doc 55 §3). Running backlog: doc 51.
## Done
- A19 single-operator mode DONE: #162 backend, #163 UI (main `efa31c8`). Decisions D-160..D-168 (docs 49–55).
- Master data for production prepared outside the repo: `docs/import-prod/` (never commit, Kenco data).
## In progress
- A18 bulk actions PR-1 on `feat/a18-bulk-actions`, committed as WIP (not pushed): `app/Platform/Bulk` (BulkTargets, BulkController: `GET /bulk/{resource}/selection`, `POST /bulk/{resource}/actions/{action}`), web `modules/master/bulk-bar.tsx` + `bulk-config.ts` on BOMs, Routings, Net weights, Work Orders; tests `tests/Feature/Bulk/BulkActionsTest.php` (9 pass), e2e `bulk-actions.spec.ts`; docs 55 §8, guide README "Banyak sekaligus", UAT 81–88. Browser-checked on local stack (sup@import-test).
- An independent review (pr-review-toolkit:code-reviewer) was started but its findings are NOT read yet.
## Next step
1. Run a fresh independent review of `git diff main..feat/a18-bulk-actions`; fix P1/P2.
2. Serial full backend suite (last full run before the ArchTest fix: 675/676; ArchTest fixed since) + related e2e, then owner "Push + PR".
3. Later A18 targets: approvals inbox (mixed kinds), imports, planned orders, inventory requests. Then A20 clean tenant.
## Decisions
- Every second-person check except SoD-06 goes through `eora_self_approval_ok()` (built-in role SUP at tenant scope + switch on); test S-8 fails if a new check bypasses it (A17 must use it).
- Each item: decision sheet → owner approval → branch → serial full suite + pint + phpstan → independent review until no P1/P2 → "Push + PR" → "cek ci dan merge" (merge commit, never --auto).
## Open issues / risks
- After deploying A19 the db-bootstrap service must run (it does on `docker compose up -d --build --wait`) so `lifecycle_api` gets the new rule.
- Owner: fix `docs/import-prod/02 Customers.xlsx` codes; confirm plant P1; import on/before 2026-12-21 or regenerate; update office PC (at `a3f9544`).
## Commands
- dev: see docs/runbook and apps/api/README.md  test: `~/.cache/eora-validation/t.sh <log> <paths>` (serial, never --parallel)  web: `npx -y pnpm@12.10.1 typecheck|lint|test`
- migrate test DB: `dc.sh run --rm -e DB_DATABASE=eora_test --entrypoint php db-migrate artisan migrate --database=pgsql_owner --force`; bootstrap: `dc.sh run --rm -T --no-deps -v $A/database:/app/database db-bootstrap`
