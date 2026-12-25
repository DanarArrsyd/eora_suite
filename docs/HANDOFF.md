# Handoff
Updated: 2026-12-25 by Claude Code (Opus 5.6)
## Goal
M7 Siap Pilot (doc 44): Phase A: A14 (stage 1) to A19 are done in code; left are A8, A20, A7 and A9. Running backlog: doc 51.
## Done
- A19 single-operator mode DONE: #162 backend, #163 UI (main `efa31c8`). Decisions D-160..D-171 (docs 49–57).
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
- A14 PR-5 (FG, delivery, demand, role guides) merged #179 (main `05c5c101`). A14 stage 1 complete.
- openspout 5.16.1 for the 2026-12-23 memory exhaustion advisory merged #182; the owner's spreadsheets are no longer tracked, merged #181.
- A21 PR-1 (Part Stock, part number and material spec in the master lists and pickers) merged #180 (main `c0f5f1a2`), no migration.
- A21 PR-2 (daily menus first, other pages under Advanced) merged #183 (main `27ed7a14`), frontend and docs only.
- A21 PR-3 (Kanban table, paste from Excel, migration `008300`) merged #184 (main `97b14602`).
- A21 PR-4 (Ship / Kirim in one act, migration `008400`) merged #185 (main `ce2f490a`).
- A21 PR-5 (Production and Incoming Material) merged #186 (main `8230615a`); PR-6 (QC OK to FG at once, migration `008500`) merged #187 (main `160407ca`).
- D-172 (one open run per SPK line, migration `008600`; no lot proposed when company material is at the line of a customer that supplies its own; CI `backend` limit 45 minutes) merged #188 (main `e8604767`).
- UAT A21 results and the screen fixes T-1, T-2 (process column) and T-4 merged #189 (main `70254fbb`); CI `docker` limit 45 minutes.
## In progress
- Nothing in progress; no open PRs, main `d86bd8a1`. A22 PR-1 (stock per process, backend only, migration `008700`, behind `EORA_PROCESS_STAGES`, off) merged #190. Next free migration `008800`. Branch `docs/handoff-after-a22-pr1` holds this refresh (local commit, not pushed): start the next work from it.
- The GitHub repository is public by the owner's choice (2026-12-23): no real customer, part or price data in commits, tests or PR texts. Old versions of the spreadsheets are still in the Git history.
## Next step
- A22 PR-2: the plan is written, `docs/superpowers/plans/2026-12-25-a22-pr2-process-planning.md` (7 tasks, migration `008800`), no code yet. It waits for the owner's approval and one answer: whole sheets for parts with one process. Scope: PR-2 (SPK progress per process, Generate SPK and MRP with leftovers, whole sheets) and PR-3 (screens, list "Selisih hitung" with its date, guides, UAT, switch on). The switch stays off until PR-2 and PR-3 are in: SPK progress still counts only the finished part. Generate SPK also still plans a process that is not counted, and its run is refused (PR-2). With the switch on, older tests that report the first of two processes as finished goods fail by design: adapt their fixture in PR-3. For PR-3: the work order detail must list its processes, so a run without an SPK line can choose one. Until then the main-flow UAT uses a part with one process.
0. A8 UAT started 2026-12-24 on the office PC. The owner says `REPAIR-01` exists and the QC switch is on (which tenant and the update output are not confirmed). Results go in the Hasil column of `docs/uat/M7-UAT.md` (223 rows; A21 = 164–221 first). Session 1 (164–174) was read on the office server on 2026-12-24 by Claude in the built-in browser, the owner signed in as SUP: 164, 170, 171, 173 and 174 (emulated phone) passed; 165–167 cannot be judged there. The server has only the trial tenant `kenco` (D-168): 1 approved BOM of 167, no approved routing, 1 stock line, all 200 finished parts without inspection. `eora:demo:seed` refuses production, so there is no demo tenant there. The owner chose the Mac: 165–221 were run on 2026-12-24 on `eora_m2s2`, tenant `demo-stamping`, web config `web-m2s2-3000`; results and findings T-1 to T-4 are in the UAT file. T-1, the process name of T-2 and T-4 are fixed (#189, web only, no migration). Still for the owner: T-2 (what the operations of one work order report: today every line's output is finished parts) and T-3. Not covered: 167, parts of 166, 186, 203 and 207, and real phones.
1. The office PC was updated by the owner on 2026-12-23 to `main` with #180 and #182 (the owner's word; the check results were not sent). `api-web` was unhealthy after the build and had to be recreated (runbook M6, Masalah umum). Still to confirm with the owner: `eora:tenants:sync` was run, location `REPAIR-01` (type NG area, warehouse `RM-WH`) exists, the repair team has role RPR.
2. After the office PC has PR-6, the owner switches it on: Master Data, Plants, *Parts released by QC* = Go straight into FG stock (off by default; the plant needs an active FG location).
   The office PC needs an update for #183 to #190 (backup, `git pull`, `docker compose up -d --build --wait`, which also runs migrations `008300` to `008700`), then UAT 170–221. A page moves to Advanced by dropping `daily` from its item in `packages/features/src/navigation/config.ts` once its replacement ships. Before any production import: `Inspection required` is blank (= NO) for all 200 finished parts in `docs/import-prod/03 Items.xlsx`, so their output would skip QC.
   A8: UAT of the main flow with the owner, on the demo tenant. Then UAT M7 §A14 (steps 134–163), §A15, §A16 and §A17: the new screens were tested with mocked data only.
3. A20 clean tenant (runbook §13): owner chose code `kmi`, name "PT Kenco Manufactur Indonesia" (2026-12-23) and wants to be told BEFORE the tenant is created; A7 restore and power test, A9 real devices. A14 stage 2 (office screens, their API messages, SPK Line, Calendars, Reconciliation Cases) needs its own approved plan.
4. Owner data: real cases for the reasons of doc 49 U-6; fill `POLA RH/LH`, `ID PASANGAN`, `PCS PER SISI PER CYCLE` in DB MASTER, then regenerate `docs/import-prod` (its effective date 2026-12-21 has passed).
## Decisions
- Every second-person check except SoD-06 goes through `eora_self_approval_ok()` (built-in role SUP at tenant scope + switch on); test S-8 fails if a new check bypasses it (A17 must use it).
- A17: one lot in quality may mix production, repaired and returned goods; a document takes one origin only, checked in PHP (`StockOrigins`) and in the database.
- Postings from the web use `useAttempt` + `LostAnswer` (`apps/web/components/`): an answer that never came freezes the form and Try again sends the same request with the same key. Use them for every new posting form.
- Each item: decision sheet → owner approval → branch → serial full suite + pint + phpstan → independent review until no P1/P2 → "Push + PR" → "cek ci dan merge" (merge commit, never --auto).
## Open issues / risks
- CI limits: `backend` (#188) and `docker` (#189, cut off at 30 minutes) have 45 minutes; the full suite takes 20 to 30 on hosted runners.
- After deploying A19 the db-bootstrap service must run (it does on `docker compose up -d --build --wait`) so `lifecycle_api` gets the new rule.
- Owner: fix `docs/import-prod/02 Customers.xlsx` codes; confirm plant P1.
- `eora_m2s2` db-migrate failure of 2026-12-15 (`006200`, "text to patch is not there exactly once") is closed: `006200` needs the guard text that `005200` has since `867411e0`, so a database migrated before that commit cannot take it. That dev database was recreated on 2026-12-16. The office PC already has `006200`, and no older migration changed since `a3f9544`.
## Commands
- A14 messages: a new user-facing API text gets a key in `apps/api/resources/messages/en.json` and `packages/features/src/messages/id.ts` in the same PR (doc 24, doc 30)
- A14 texts: a new area is `text/{en,id,index}.ts`; add its files to `TRANSLATED` in `apps/web/components/translation.test.ts`. Shared field names, reasons, document, item and location types: `apps/web/components/text/fields.{en,id}.ts`, spread by each area. Resource configs are functions of the texts (`rmReceipts(tx)`) shown by `<TextScreen texts config>`; never read `text()` at import time. English sentences the API stores (close blockers, reconciliation reasons) are translated in `ppic/server-reasons.ts`, `quality/disposition-reasons.ts` and `components/text/moved-goods.ts`. Codemod with sample maps: `~/.cache/eora-validation/a14/` (outside the repo)
- slow tests or `cleanup_orphan_identities` timeouts in `eora_test` come from leftover orphan identities: index `auth.invitations(user_id)` and `auth.delivery_queue(user_id)` for the run, drop them after
- after `dc.sh up`, run the bootstrap line below: the service starts an old image and puts old `lifecycle_api` functions in `eora_test` (SingleOperatorModeTest fails)
- dev: see docs/runbook and apps/api/README.md  test: `~/.cache/eora-validation/t.sh <log> <paths>` (serial, never --parallel); beside it `shard.sh 1|2 <log> <paths>` runs on its own copy `eora_test_test_N` (recreate the copy after a migration)  web: `npx -y pnpm@12.10.1 typecheck|lint|test`
- migrate test DB: `dc.sh run --rm -e DB_DATABASE=eora_test --entrypoint php db-migrate artisan migrate --database=pgsql_owner --force`; bootstrap: `dc.sh run --rm -T --no-deps -v $A/database:/app/database db-bootstrap`
