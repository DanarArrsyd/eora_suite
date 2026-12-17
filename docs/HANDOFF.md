# Handoff
Updated: 2026-12-17 (sore) by Claude Code (Opus 5.5)
## Goal
M7 Siap Pilot (doc 44): Phase A order now A19 → A18 → A20 → A16 → A17 → A15 PR-2 → A8 (doc 55 §3). Running backlog: doc 51.
## Done
- A1–A6, A10–A13 merged; A15 PR-1 (#153). Decisions D-160..D-168 recorded (docs 49–55, #160). Deps #154, #159, #161; pgbouncer #156. main `dcc9cd0`.
- Master data for production prepared outside the repo: `docs/import-prod/` (never commit, Kenco data).
## In progress
- A19 PR-1 merged (#162, main `62a5cbd`). A19 PR-2 UI on `feat/a19-operator-mode-ui` (committed, waits "Push + PR"): Administration → Single-Operator Mode and Self-Approvals (`core.self_approvals`, plant-scoped, core.audit.view), Submit and approve in ApprovalPanel, Ask and release on WO, own-request Approve on every request screen while the mode is on, guides + UAT 71–80, e2e `single-operator.spec.ts`.
## Next step
1. Owner "Push + PR" for A19 PR-2, then "cek ci dan merge".
2. A18 bulk actions (doc 55 D-166), then A20 clean tenant (D-168).
## Decisions
- Every second-person check except SoD-06 goes through `eora_self_approval_ok()` (built-in role SUP at tenant scope + switch on); test S-8 fails if a new check bypasses it (A17 must use it).
- Each item: decision sheet → owner approval → branch → serial full suite + pint + phpstan → independent review until no P1/P2 → "Push + PR" → "cek ci dan merge" (merge commit, never --auto).
## Open issues / risks
- After deploying A19 the db-bootstrap service must run (it does on `docker compose up -d --build --wait`) so `lifecycle_api` gets the new rule.
- Owner: fix `docs/import-prod/02 Customers.xlsx` codes; confirm plant P1; import on/before 2026-12-21 or regenerate; update office PC (at `a3f9544`).
## Commands
- dev: see docs/runbook and apps/api/README.md  test: `~/.cache/eora-validation/t.sh <log> <paths>` (serial, never --parallel)  web: `npx -y pnpm@12.10.1 typecheck|lint|test`
- migrate test DB: `dc.sh run --rm -e DB_DATABASE=eora_test --entrypoint php db-migrate artisan migrate --database=pgsql_owner --force`; bootstrap: `dc.sh run --rm -T --no-deps -v $A/database:/app/database db-bootstrap`
