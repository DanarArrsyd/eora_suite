# Handoff
Updated: 2027-01-01 by Claude Code (Opus 5.6)
## Goal
M7 Siap Pilot (doc 44): get the pilot ready on the office PC. The code is on `main` except V-5, which is in a PR; what is left is mostly tests, data and the clean tenant. Backlog: doc 51.
## Done
- Main is `c8b0d7fa` (#195 merged 2026-12-29, CI of the PR and of `main` green), no open PRs. Next free migration `008900`.
- M7 Phase A in code: A1 to A6, A10 to A13, A14 stage 1, A15 to A19, A21, A22 (parts with several processes, D-173, D-174; switch `EORA_PROCESS_STAGES`, on by default). Findings V-1 to V-4 (#194) and V-6 to V-8 (#195: D-175 every material of the process is needed for good pieces, D-176 table rows 40 px) are closed.
- **Office PC runs #195 since 2026-12-30**, all containers healthy. UAT there in the trial tenant `kenco` with fictitious data, one Supervisor account: main flow (A8) and core of §A22 on 2026-12-28, steps 261 to 266 on 2026-12-31, all passed. Results: end of `docs/uat/M7-UAT.md`.
## In progress
- **V-5 (D-177, BR-OUT-13, doc 59 option A), PR from `feat/v5-unplanned-multi-line`:** output without a work order is refused for a part whose processes are at several lines (listed in the form, not to be chosen, with the reason); for several processes at one line the reporter ticks that all are finished. The form sends their names (`finishedProcesses`), the server compares them with the routing of the release and keeps them in the note of the run; the report answers `finishedStatement`. No migration. All suites passed on 2027-01-01: backend 866 with the switch on and off, browser 419, web unit; two reviews, no P1/P2 open. CI and merge are left; UAT steps 267 to 270 not run yet.
## Next step
Seven tasks to the pilot. Ask the owner which one; proposed first: 6, as the data decides when the pilot can start.
1. ☑ Office PC to #195.
2. Rest of the UAT there: sign-in in two steps (§A4), returns (§A10), installed app (§A11), limits of each role, leftovers in a next work order, reversal, MPS/MRP. Needs accounts besides the Supervisor. The owner signs in, also for authenticator codes.
3. V-5: check CI of the PR, merge on the owner's word, update the office PC, then UAT steps 267 to 270.
4. A7: restore on another machine, power cut test, external disk.
5. A9: real phone and tablet, screen readers, zoom (O-021).
6. Master data (below), then the files are made again.
7. A20 clean tenant (runbook §13): code `kmi`, name "PT Kenco Manufactur Indonesia". **Tell the owner BEFORE it is created.** Before the first work order there: check routings with several processes; every process with *Reports quantity* = Yes needs its own result.
Small, on the owner's word: remove the switch `EORA_PROCESS_STAGES`; the SPK page still shows *Start run* for a closed work order (the server refuses it); `api-web` turns unhealthy at every update (see risks).
After the pilot, to close M7: decision sheet of Phase B, B1, B2, B3, A14 stage 2. M8 is about 11 candidates (doc 51 §4), not approved.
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
- The owner expects to change some flows later: ask before building on them.
- Office tenant `kenco`: kanban of 29 December has real parts, so **do not press Generate SPK there**; work orders 0006 to 0008 and three draft SPKs of that day are the owner's trial. Post only fictitious UAT parts, and ask first. Single-operator mode is on there since 2026-12-17, by the owner.
- `api-web` at an update: probably marked unhealthy while `api` waits for the database steps (100 s of failed checks), and compose gives up at once. Not proven. Way out: `docker compose up -d --force-recreate api-web && docker compose up -d --wait`.
- Company nuts beside a customer's coil are not asked for in a result, as one result has one owner; the owner keeps D-135 (2026-12-28).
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
