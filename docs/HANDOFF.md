# Handoff
Updated: 2026-12-29 by Claude Code (Opus 5.6)
## Goal
M7 Siap Pilot (doc 44): get the pilot ready on the office PC. All Phase A code the pilot needs is on `main`; what is left is the update, UAT, tests on real devices, and the clean tenant with real data. Full backlog: doc 51.
## Done
- Main is `c8b0d7fa` (#195 merged 2026-12-29, its CI 4/4 green), no open PRs. Next free migration `008900`. Branch `docs/handoff-after-195` holds this refresh (local, not pushed): start the next branch from it.
- #195: V-6 (D-175), V-7, V-8 of the UAT on the office PC, more room in table rows (D-176), security updates of five PHP packages. No migration.
- Phase A done in code: A1 to A6, A10 to A13, A14 stage 1, A15 to A19, A21 (#180, #183 to #187), D-172 (#188), UAT fixes (#189).
- **A22, parts with several processes (doc 58, D-173, D-174), complete:** #190 (migration `008700`), #191 (`008800`), #192 and #193 (no migration). `EORA_PROCESS_STAGES` is `true` by default, passed on by `compose.yaml`; `false` in `.env` is the way back for new work orders.
- UAT on the Mac, 2026-12-26 (tenant `demo-uat7`, fictitious): §A14 to §A17, 167, 169, 186, 203, 234, 239, 252, 253, 255 done; results in `docs/uat/M7-UAT.md`. Still open there: reading the terms with the roles (140, 150, 156, 163), real phones, 256.
## In progress
- Nothing.
## Next step
1. **Office PC updated to `c8b0d7fa` (#195) on 2026-12-30**, all containers healthy; `api-web` had to be made again once more (*Masalah umum*). UAT steps 261 to 266 passed there on 2026-12-31 (V-6 to V-8 closed). Left from it in `kenco`: `WO-P1-2026-0009` closed, 8 `BRK-A100` pending QC, 2 in NG. The draft SPKs and work orders 0006 to 0008 of 29 December are the owner's own trial. Next there: UAT of sign-in in two steps, returns and the roles.
2. **Before any new work order there:** check approved routings with several processes. Every process with *Reports quantity* = Yes now needs its own result, a final inspection step too (runbook, section on A22). On 2026-12-24 the tenant had no approved routing.
3. **UAT on the office PC: main flow (A8) and the core of §A22 passed on 2026-12-28** (tenant `kenco`, fictitious data of `docs/uat/office`, through the UI, one Supervisor account). Results, what was not tried, and finding **V-6** (second process can start and post without its extra material, e.g. nut) are at the end of `docs/uat/M7-UAT.md`. V-6 (refused now, D-175) and V-7 (closed work order showed *Draft* in the list) are fixed with #195; steps 261 to 266. Left in the tenant: 80 `BRK-C300` pending QC, 60 `BRK-B200` in FG, 20 `BRK-C300-BLANK` in SF-A01, work orders of `BRK-A100` and `BRK-B200` still open. Single-operator mode has been on there since 2026-12-17, switched on by the owner.
4. **V-5: the owner approved doc 59 as proposed on 2026-12-29** (option A, H-1 to H-5; flows may change later), then asked to stop before any code. Start only on the owner's word: D-177 in doc 13, a BR row, code on the empty branch `feat/v5-unplanned-multi-line`, before A20. Plan: refuse in `UnplannedOutputController::report` after the replay check, pairs exempt; keep the "all processes finished" statement in the note of the run, so no migration.
5. §A22 passed on the office PC in its core: a small PR may remove the switch `EORA_PROCESS_STAGES`, on the owner's word.
6. A7: restore on another machine, power cut test, external disk. A9: screen readers, real phone and tablet, zoom (O-021).
7. A20 clean tenant (runbook §13): code `kmi`, name "PT Kenco Manufactur Indonesia". **Tell the owner BEFORE it is created.**
## Waiting for the owner
- Data for `docs/import-prod` (local, never committed): customer codes in file 02, plant P1, `POLA RH/LH`, `ID PASANGAN`, `PCS PER SISI PER CYCLE`, one repeated step key. *Inspection required* is blank for all 200 finished parts in file 03: their output would skip QC. Then the files are made again with step keys, count points and a new effective date.
- Finding T-3: a kanban lowered to what was shipped goes down again when that shipment is reversed. Keep or change?
- A14 stage 2 (Indonesian on the office screens: SPK Line, Routing, Daily Recovery, Calendars, Reconciliation Cases): no plan yet.
- Phase B, no code: decision sheet for B1 Material Monitoring and B2 origin of NG not written; B3 Stock & Availability approved (doc 52), the owner checks its example §4 with real data first. M8 is not approved.
- To confirm on the office PC: someone has role RPR.
## Decisions
- The GitHub repository is public by the owner's choice (2026-12-23): no real customer, part or price data in commits, tests or PR texts. Old spreadsheets are still in the Git history. Never push the old local branch `feat/a21-part-stock`.
- Way of working: decision sheet, owner approval, branch, full suites, two independent reviews until no P1/P2, then "Push + PR", then "cek ci dan merge" (merge commit of the reviewed commit, never --auto).
- Every second-person check except SoD-06 goes through `eora_self_approval_ok()`; test S-8 fails if a new check bypasses it.
- New posting forms use `useAttempt` + `LostAnswer` (`apps/web/components/`): try again sends the same request with the same key.
- An answer of the API changed, also in a review fix: export OpenAPI and regenerate the client in the same commit.
## Open issues / risks
- CI takes 25 to 40 minutes; `backend` and `docker` are cut off at 45.
- List filters in a URL are `f.<key>=`; browser tests with mocked data do not notice a wrong one.
- Demo tenants on the Mac: `demo-stamping` (UAT A21) and `demo-proses` (A22, with the two-process and the sheet part), both fictitious, on the stack `eora_m2s2`.
## Commands
- everything: `~/.cache/eora-validation/full-suite.sh` (switch on) and `full-suite-off.sh` (off), 25 min each, in the background; do not edit `apps/api` meanwhile. Browser suite: `npx next build`, then `npx playwright test` in `apps/web` (411 tests, 5 min), never beside the backend suite. UAT on the demo tenant: api with `~/.cache/eora-validation/uat-demo.override.yaml`, web by the launch config `web-m2s2-qa` (:3300) after a build with `EORA_API_ORIGIN=http://127.0.0.1:58032 EORA_NEXT_DIST_DIR=.next-qa`, then the scripts in `~/.cache/eora-validation/uat/` (`lib.mjs`: one signed-in context per role, API and pages); messages in the bell need `dc.sh run -d --name eora_uat_relay outbox-relay`
- A14 messages: a new user-facing API text gets a key in `apps/api/resources/messages/en.json` and `packages/features/src/messages/id.ts` in the same PR (doc 24, doc 30)
- A14 texts: a new area is `text/{en,id,index}.ts`; add its files to `TRANSLATED` in `apps/web/components/translation.test.ts`. Shared field names, reasons, document, item and location types: `apps/web/components/text/fields.{en,id}.ts`, spread by each area. Resource configs are functions of the texts (`rmReceipts(tx)`) shown by `<TextScreen texts config>`; never read `text()` at import time. English sentences the API stores (close blockers, reconciliation reasons) are translated in `ppic/server-reasons.ts`, `quality/disposition-reasons.ts` and `components/text/moved-goods.ts`. Codemod with sample maps: `~/.cache/eora-validation/a14/` (outside the repo)
- slow tests or `cleanup_orphan_identities` timeouts in `eora_test` come from leftover orphan identities: index `auth.invitations(user_id)` and `auth.delivery_queue(user_id)` for the run, drop them after
- after `dc.sh up`, run the bootstrap line below: the service starts an old image and puts old `lifecycle_api` functions in `eora_test` (SingleOperatorModeTest fails)
- dev: see docs/runbook and apps/api/README.md  test: `~/.cache/eora-validation/t.sh <log> <paths>` (serial, never --parallel); beside it `shard.sh 1|2 <log> <paths>` runs on its own copy `eora_test_test_N` (recreate the copy after a migration)  web: `npx -y pnpm@12.10.1 typecheck|lint|test`
- migrate test DB: `dc.sh run --rm -e DB_DATABASE=eora_test --entrypoint php db-migrate artisan migrate --database=pgsql_owner --force`; bootstrap: `dc.sh run --rm -T --no-deps -v $A/database:/app/database db-bootstrap`
