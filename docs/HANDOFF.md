# Handoff
Updated: 2026-12-17 by Claude Code (Opus 5.5)
## Goal
M7 Siap Pilot (doc 44): Phase A order now A19 → A18 → A20 → A16 → A17 → A15 PR-2 → A8 (doc 55 §3). Running backlog: doc 51.
## Done
- A1–A6, A10–A13 merged; A15 PR-1 (#153). Decisions D-160..D-168 recorded (docs 49–55, #160). Deps #154, #159, #161; pgbouncer #156. main `dcc9cd0`.
- Master data for production prepared outside the repo: `docs/import-prod/` (never commit, Kenco data).
## In progress
- A19 PR-1 backend on `feat/a19-operator-mode`: migration 007400 (`single_operator_mode_changes`, `self_approvals`, `eora_self_approval_ok`/`eora_note_self_approval`/`eora_self_exempt`, patches of 9 guard functions, 3 CHECKs relaxed), `database/bootstrap/50_lifecycle.sql` (5 master-data approvals), `SelfApproval` + PHP pre-checks, `OperatorModeController` (`GET/PUT /api/v1/core/single-operator-mode`), Approvals deciders, Notifier, OpenAPI regenerated, test `tests/Feature/Access/SingleOperatorModeTest.php`. Docs 18, 51, 55 §7 updated.
## Next step
1. Finish A19 PR-1: serial full suite green, independent review (no P1/P2), then owner "Push + PR".
2. A19 PR-2: switch screen in Administration (reason + step-up, S-7 reminder), "Ajukan & setujui", self-approvals list (S-6), Supervisor guide + UAT script.
3. A18 bulk actions, A20 clean tenant (doc 55).
## Decisions
- Every second-person check except SoD-06 goes through `eora_self_approval_ok()` (built-in role SUP at tenant scope + switch on); test S-8 fails if a new check bypasses it (A17 must use it).
- Each item: decision sheet → owner approval → branch → serial full suite + pint + phpstan → independent review until no P1/P2 → "Push + PR" → "cek ci dan merge" (merge commit, never --auto).
## Open issues / risks
- After deploying A19 the db-bootstrap service must run (it does on `docker compose up -d --build --wait`) so `lifecycle_api` gets the new rule.
- Owner: fix `docs/import-prod/02 Customers.xlsx` codes; confirm plant P1; import on/before 2026-12-21 or regenerate; update office PC (at `a3f9544`).
## Commands
- dev: see docs/runbook and apps/api/README.md  test: `~/.cache/eora-validation/t.sh <log> <paths>` (serial, never --parallel)  web: `npx -y pnpm@12.10.1 typecheck|lint|test`
- migrate test DB: `dc.sh run --rm -e DB_DATABASE=eora_test --entrypoint php db-migrate artisan migrate --database=pgsql_owner --force`; bootstrap: `dc.sh run --rm -T --no-deps -v $A/database:/app/database db-bootstrap`
