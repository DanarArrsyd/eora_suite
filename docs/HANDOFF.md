# Handoff
Updated: 2026-12-23 by Claude Code (Opus 5.6)
## Goal
M7 Siap Pilot (doc 44): Phase A: A15–A19 are done; A14 stage 1 is under way (doc 56, 5 PRs); then A8, A20, A7 and A9. Running backlog: doc 51.
## Done
- A19 single-operator mode DONE: #162 backend, #163 UI (main `efa31c8`). Decisions D-160..D-168 (docs 49–55).
- Master data for production prepared outside the repo: `docs/import-prod/` (never commit, Kenco data).
- Dev workers crash-looped whenever Docker Desktop started (postgres/redis have no restart policy, the workers had one): fixed on `fix/dev-worker-restart` (`47e42e82`); the rendered server config is unchanged. Merged #168.
- A16 code complete: PR-1 coil pairs #166, PR-2 finished pairs #167, PR-3 import, labels and SPK with two outputs #169 (main `88f6d995`).
- SPK print and page with RH and LH as rows of their own: merged #170 (main `76e9b772`).
- A17 PR-1 (rework orders, role RPR, repair posting, HOLD to Rework) merged #171 (main `225795dd`), with `league/commonmark` 2.11.1.
- A17 PR-2 (`FG_RECALL`, "in repair" in planning) merged #172 (main `5bfaa8eb`).
- A17 PR-3 (repair screens, recall reversal by QCS D-169, guides, UAT §A17) merged #173 (main `f763f89f`). A17 complete.
- A15 PR-2 (Unplanned Output screen, review, notifications, "Review overdue" in the Control Tower, guides, UAT §A15) merged #174 (main `446ea7ea`). A15 complete.
- A14 PR-1 (languages: account choice, sign-in, shell, shared components) merged #175 (main `984bcb65`).
- A14 PR-2 (API problems, field errors and bell messages by key) merged #176 (main `5b0673bd`).
- A14 PR-3 (materials, stock, reversals, Work Orders, MRP) merged #177 (main `23e76682`).
- A14 PR-4 (production, rework, QC) merged #178 (main `46e8309b`).
## In progress
- A14 PR-5, the last of stage 1 (FG receipt, allocation and pick, shipments, customer returns and findings, sales orders, forecast, role guides with both labels): on `feat/a14-delivery-demand-screens`, committed, not pushed. Web and docs only: no API change, no migration. Independent review: no P1, no P2, 6 P3, all fixed. Unit and browser suites green, tsc and eslint clean.
## Next step
1. Owner says "Push + PR": push, open PR-5, post the review summary as a comment, then "cek ci dan merge".
   That completes A14 stage 1. Stage 2 (office screens, their API messages, SPK Line, Calendars, Reconciliation Cases) needs its own plan.
2. A8: UAT of the main flow with the owner. Then A20, A7 and A9 (doc 44).
3. Owner: update the office PC, then `eora:tenants:sync`, create a location `REPAIR-01` (type NG area) and give the repair team role RPR; UAT M7 §A15, §A16 and §A17 (the new screens were tested with mocked data only); real cases for the reasons of doc 49 U-6; fill `POLA RH/LH`, `ID PASANGAN`, `PCS PER SISI PER CYCLE` in DB MASTER, then regenerate `docs/import-prod`.
## Decisions
- Every second-person check except SoD-06 goes through `eora_self_approval_ok()` (built-in role SUP at tenant scope + switch on); test S-8 fails if a new check bypasses it (A17 must use it).
- A17: one lot in quality may mix production, repaired and returned goods; a document takes one origin only, checked in PHP (`StockOrigins`) and in the database.
- Each item: decision sheet → owner approval → branch → serial full suite + pint + phpstan → independent review until no P1/P2 → "Push + PR" → "cek ci dan merge" (merge commit, never --auto).
## Open issues / risks
- After deploying A19 the db-bootstrap service must run (it does on `docker compose up -d --build --wait`) so `lifecycle_api` gets the new rule.
- Owner: fix `docs/import-prod/02 Customers.xlsx` codes; confirm plant P1; import on/before 2026-12-21 or regenerate; update office PC (at `a3f9544`).
- `eora_m2s2` db-migrate failure of 2026-12-15 (`006200`, "text to patch is not there exactly once") is closed: `006200` needs the guard text that `005200` has since `867411e0`, so a database migrated before that commit cannot take it. That dev database was recreated on 2026-12-16. The office PC already has `006200`, and no older migration changed since `a3f9544`.
## Commands
- A14 messages: a new user-facing API text gets a key in `apps/api/resources/messages/en.json` and `packages/features/src/messages/id.ts` in the same PR (doc 24, doc 30)
- A14 texts: a new area is `text/{en,id,index}.ts`; add its files to `TRANSLATED` in `apps/web/components/translation.test.ts`. Shared field names, reasons, document, item and location types: `apps/web/components/text/fields.{en,id}.ts`, spread by each area. Resource configs are functions of the texts (`rmReceipts(tx)`) shown by `<TextScreen texts config>`; never read `text()` at import time. English sentences the API stores (close blockers, reconciliation reasons) are translated in `ppic/server-reasons.ts`, `quality/disposition-reasons.ts` and `components/text/moved-goods.ts`. Codemod with sample maps: `~/.cache/eora-validation/a14/` (outside the repo)
- slow tests or `cleanup_orphan_identities` timeouts in `eora_test` come from leftover orphan identities: index `auth.invitations(user_id)` and `auth.delivery_queue(user_id)` for the run, drop them after
- after `dc.sh up`, run the bootstrap line below: the service starts an old image and puts old `lifecycle_api` functions in `eora_test` (SingleOperatorModeTest fails)
- dev: see docs/runbook and apps/api/README.md  test: `~/.cache/eora-validation/t.sh <log> <paths>` (serial, never --parallel); beside it `shard.sh 1|2 <log> <paths>` runs on its own copy `eora_test_test_N` (recreate the copy after a migration)  web: `npx -y pnpm@12.10.1 typecheck|lint|test`
- migrate test DB: `dc.sh run --rm -e DB_DATABASE=eora_test --entrypoint php db-migrate artisan migrate --database=pgsql_owner --force`; bootstrap: `dc.sh run --rm -T --no-deps -v $A/database:/app/database db-bootstrap`
