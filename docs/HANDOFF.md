# Handoff
Updated: 2026-12-21 by Claude Code (Opus 5.5)
## Goal
M7 Siap Pilot (doc 44): Phase A order now A19 → A18 → A20 → A16 → A17 → A15 PR-2 → A8 (doc 55 §3). Running backlog: doc 51.
## Done
- A19 single-operator mode DONE: #162 backend, #163 UI (main `efa31c8`). Decisions D-160..D-168 (docs 49–55).
- Master data for production prepared outside the repo: `docs/import-prod/` (never commit, Kenco data).
- Dev workers crash-looped whenever Docker Desktop started (postgres/redis have no restart policy, the workers had one): fixed on `fix/dev-worker-restart` (`47e42e82`); the rendered server config is unchanged. Merged #168.
- A16 code complete: PR-1 coil pairs #166, PR-2 finished pairs #167, PR-3 import, labels and SPK with two outputs #169 (main `88f6d995`).
## In progress
- SPK PDF on `feat/spk-pdf-rows-per-part` (owner 2026-12-21): RH and LH as two rows with the machine cells shared, one font size for the grid, smaller page margins (doc 38 §16). SPK tests and independent review done; committed, not pushed. The SPK page still says "of each part" and the Excel leaves the second part without a planned quantity: owner to say whether to align them.
## Next step
1. Owner "Push + PR" for the SPK PDF, then "cek ci dan merge" (CI runs the full suite).
2. Owner: UAT M7 §A16; fill `POLA RH/LH`, `ID PASANGAN`, `PCS PER SISI PER CYCLE` in DB MASTER, then regenerate `docs/import-prod` (the local tool reads them).
3. A17 (doc 54) → A15 PR-2 → A8.
## Decisions
- Every second-person check except SoD-06 goes through `eora_self_approval_ok()` (built-in role SUP at tenant scope + switch on); test S-8 fails if a new check bypasses it (A17 must use it).
- Each item: decision sheet → owner approval → branch → serial full suite + pint + phpstan → independent review until no P1/P2 → "Push + PR" → "cek ci dan merge" (merge commit, never --auto).
## Open issues / risks
- After deploying A19 the db-bootstrap service must run (it does on `docker compose up -d --build --wait`) so `lifecycle_api` gets the new rule.
- Owner: fix `docs/import-prod/02 Customers.xlsx` codes; confirm plant P1; import on/before 2026-12-21 or regenerate; update office PC (at `a3f9544`).
- `eora_m2s2` db-migrate failure of 2026-12-15 (`006200`, "text to patch is not there exactly once") is closed: `006200` needs the guard text that `005200` has since `867411e0`, so a database migrated before that commit cannot take it. That dev database was recreated on 2026-12-16. The office PC already has `006200`, and no older migration changed since `a3f9544`.
## Commands
- slow tests or `cleanup_orphan_identities` timeouts in `eora_test` come from leftover orphan identities: index `auth.invitations(user_id)` and `auth.delivery_queue(user_id)` for the run, drop them after
- after `dc.sh up`, run the bootstrap line below: the service starts an old image and puts old `lifecycle_api` functions in `eora_test` (SingleOperatorModeTest fails)
- dev: see docs/runbook and apps/api/README.md  test: `~/.cache/eora-validation/t.sh <log> <paths>` (serial, never --parallel)  web: `npx -y pnpm@12.10.1 typecheck|lint|test`
- migrate test DB: `dc.sh run --rm -e DB_DATABASE=eora_test --entrypoint php db-migrate artisan migrate --database=pgsql_owner --force`; bootstrap: `dc.sh run --rm -T --no-deps -v $A/database:/app/database db-bootstrap`
