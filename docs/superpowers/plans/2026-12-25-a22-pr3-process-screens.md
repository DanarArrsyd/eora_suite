# A22 PR-3 and PR-4 Screens per process and switch on — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** a leader blanks 1000, bends 800 and puts 200 away without leaving the Production page; everybody sees leftovers and count differences; then the feature goes on.

**Architecture:** the screens stay the ones of A21 (D-171): no new daily menu. The Production page learns from the API what a line works on (pieces of the process before, leftovers to fetch, who reports it) instead of deriving it. Everything the server decided in PR-1 and PR-2 is shown, not calculated again; the one exception is the live count difference in the result form, which the server checks.

**Tech Stack:** Next.js, TanStack Query, `@eora/ui`, Vitest, Playwright; Laravel for the small answers that are missing; no new dependency.

**Spec:** `docs/58-MULTI-PROCESS-SCOPE.md` P-5, P-6, P-10, P-12, P-16, P-17; §4, §5, §6; D-173, D-174; `docs/57-SIMPLE-WORKFLOW-SCOPE.md`; `docs/uiux/`. PR-1 is #190, PR-2 is #191.

**Status:** approved by the owner on 2026-12-25: two pull requests, the switch kept until the UAT on the office PC has passed.

## Asked of the owner, approved as proposed

| # | Question | Proposal |
|---|---|---|
| 1 | One pull request or two? | **Two.** PR-3: what is used every day (Production, returns, Part Stock, count differences), switch still off. PR-4: planning pages, routing, guides, UAT, switch on. Each can be reviewed and tried by itself |
| 2 | Remove the switch when it goes on? | **On by default, and kept until the UAT on the office PC has passed.** Then a small PR removes it. Until then `EORA_PROCESS_STAGES=false` is the way back for new work orders |

Decided here, to be corrected by the owner if wrong:

- **Count differences** (*Selisih hitung*) are a page under Advanced → Production. The Production page shows how many still have no reason, with a link. No new daily menu (D-171).
- **Returned leftovers** appear on Incoming Material (*Material Masuk*), the warehouse's daily page, in a section of their own. The older Material Return page stays.
- **Part Stock** gets one column *Semi-finished* (*Setengah jadi*): racks and lines together, per process below it. It is not added to *Enough for*, nor to FG.

## Global constraints

- Texts in `text/en.ts` and `text/id.ts` together for translated areas; API texts in `en.json` and `id.ts` together. The routing, SPK Line and Reconciliation pages are still English only (A14 stage 2) and stay so.
- Words: *Semi-finished* / *Setengah jadi*, *Leftover* / *Sisa*, *Count difference* / *Selisih hitung*, *reason not filled in* / *alasan belum diisi*. Never WIP, never *lost* / *hilang* (D-024). A difference shows its **date**, never its age (owner, 2026-12-24).
- `docs/uiux/` is binding: one theme, Inter, tokens only, Lucide icons with a label, status never by colour alone, 44 px targets on a phone. No native select or date control (owner). Checked at 1920, 1440, 1024, 768, 390 and 375 px, with keyboard and axe.
- New posting forms use `useAttempt` and `LostAnswer`.
- An answer of the API changes: export OpenAPI and regenerate the client in the same commit. `prettier --check` before every push.
- Work orders without processes look exactly as today.
- No migration is expected. If one is needed its number is `008900`.

## Review focus

1. Bending opens before Blanking has made anything: the page says it waits for Blanking, and does not offer *Start* as if material were not needed (Task 1).
2. The answer of a result with a difference is lost: the retry records it once, and the reason typed is kept (Task 2).
3. The warehouse receives fewer pieces than were asked for on a counted return: it is told **before** it confirms that the rest is taken off (Task 3).
4. A phone at 375 px: result form with leftover, difference and reason needs no sideways scroll (Tasks 2, 3).
5. The switch goes on while work orders of before are open: their pages, results and closing stay as they were (Task 8).

## The two screens that change most

Production, one line (Bending), right after 790 good and 10 NG were typed and 150 counted:

```
Material                                      Blank from Blanking     200 pcs at the line
Result
  What is left
  | Blank  L2612-0007   200 pcs here | Left (pcs) [ 150 ] |
  Pieces    Good [ 790 ]  NG repair [    ]  NG reject [ 10 ]
  ! 50 pcs are not accounted for: 850 used, 800 made.
    Reason (optional)  [ Not filled in yet  v ]   Note [            ]
                                                     [ Save result ]
After saving
  Left at the line: 150 pcs of Blank             [ Return to the warehouse ]
```

Count differences, Advanced → Production:

```
Reason: [ Not filled in v ]  Plant  Date  Work center
Date         Part            Process   Work order        Difference   Reason
24 Dec 2026  Bracket front   Bending   WO-P1-2026-0012       50 pcs   Not filled in  [Fill in]
```

# PR-3: the daily screens (switch off)

### Task 1: The Production page knows the process

**Files:** `ProductionFloorController` (API), `modules/production/floor/screen.tsx`, `modules/materials/flow.tsx` (`IssueForm`), `modules/materials/propose.ts`; tests `StageSpkTest`, `production-floor.spec.ts`, `propose.test.ts`.

**Interfaces — produces:** each line of `GET /production/floor` also answers
- `before: {processName, itemCode, itemName, atLineQty} | null` — the pieces of the process before that are at this line for this work order;
- `materials[].leftover: boolean` — true for pieces to fetch from a rack.

- `stepOf` becomes: running; done; not counted; ready when there is something at the line (material or pieces of the process before); *waiting for <process>* when only the process before can supply it and nothing is there; else take material.
- A line that is not counted (`progress.counted = false`) has no Start and no result: it says *Reported at Bending*, with its own progress.
- `IssueForm` takes the materials of the line instead of the whole work order when it is opened from a line, so Bending offers the 200 leftover blanks, oldest lot first, and Blanking the coil. The older Material Issue page also offers leftovers: the work order detail answers them as `leftovers: [{itemId, itemCode, itemName, uomCode, openQty, workCenterId}]`.

- [x] Failing tests: API values for a line before, during and after Blanking; a leftover is offered at Bending only; Playwright: waiting text, no Start on a line that is not counted, 200 proposed from the oldest lot; a work order without processes gives the same page as before.
- [x] Run; FAIL. Implement. Run; PASS. Commit `feat: Production shows what each process works on (A22)`.

### Task 2: The result of a process, with its difference

**Files:** `floor/result-form.tsx`, `floor/result.ts`, `runs.tsx` (run page and Open run), `rework-orders.tsx`; tests `result.test.ts`, `production-floor.spec.ts`, `production-runs.spec.ts`.

**Interfaces — produces:** `differenceOf(stage, lots, entries, pieces): string | null` in `result.ts` — used pieces of the process before less Good and NG; null when they agree, when more was made than used, or without a process.

- The run detail marks the pieces of the process before: `atWorkCenter[].fromBefore: boolean`.
- The difference stands beside the pieces while typing. Reason (NG not recorded, earlier count wrong, trial or setup, not known) and note are optional; a note needs a reason, as the server asks. More made than used is said before saving.
- Pieces are counted, not weighed: when only pieces were used, the scale field is not asked and *Counted* is sent.
- The message after saving says where Good went: *790 to final QC*, or *1000 to the Bending line*, and the difference when there is one.
- The field for a semi-finished location is not shown for a process that is not the last.
- Open run asks for the process when the work order has several at that work center (`stages` of the work order); the run page names its process and takes a reason too.
- A repair result shows where the good pieces went (`goodLocationCode`); the texts no longer promise final QC for pieces of a process.

- [x] Failing tests: unit cases 200 → 150 with 790 + 10 (50), with 50 NG added (none), 1000 made of 850 used (refused text), coil (none); Playwright: post with and without a reason, the body sent, a lost answer retried once with the same reason, a run opened for a chosen process.
- [x] Run; FAIL. Implement. Run; PASS. Commit `feat(web): the result of a process and its count difference (A22)`.

### Task 3: Leftovers back to the warehouse

**Files:** `floor/screen.tsx` (after the result), `materials/incoming.tsx`, `materials/flow.tsx` (list, return page), `MaterialReturnsQuery` only if a field is missing; tests `production-floor.spec.ts`, `materials-incoming.spec.ts`, `materials-issue-return.spec.ts`.

- After a result, pieces still at the line show with *Return to the warehouse* for who has `materials.return.submit`. It asks for the count only and sends `nothingLeft: true`: what is typed is all there is. A lower count is shown as a difference before sending.
- Coil and sheets keep the return they have, from Material at Production.
- Incoming Material gets the section *Back from production* (*Kembali dari produksi*): returns waiting for receipt, oldest first, with Receive for who has `materials.return.post`. Not shown when there is nothing.
- Receiving a counted return says: *Production counted 150 of 200. What you do not find is taken off the line.* The quantity may be 0. With fewer than were there, an optional reason; afterwards the answer names the difference. `COUNT_OUTDATED` offers Refuse, with the reason filled in.
- The list of returns shows *Counted to the end* and never a write-off as received.

- [x] Failing tests: the request sent from Production; receive 150 of 200 with the text before confirming; receive 0; outdated count; who asked cannot receive (SoD) and sees why; an ordinary return as before.
- [x] Run; FAIL. Implement. Run; PASS. Commit `feat(web): return and receive leftovers of a process (A22)`.

### Task 4: Count differences and Part Stock

**Files:** create `modules/production/count-differences.tsx`; `navigation/config.ts`, `labels.id.ts`, `registry.tsx`; `PartStockQuery`, `part-stock.tsx`; tests `count-differences.spec.ts`, `PartStockTest`, `inventory-part-stock.spec.ts`, navigation tests.

- The list reads `production.count_differences`: date, part, process, work order, difference, reason, counted by; filters reason missing (on at first), plant, date, work center; export. *Fill in* opens a drawer with reason and note; the quantity is shown, never editable. Seen with `production.run.view`, filled in with `production.posting.post`.
- The Production page shows *3 count differences without a reason* with a link, only when there are any.
- `inventory.part_stock` answers `semiFinishedQty` and `semiFinishedSteps: [{processName, rackQty, lineQty}]`, UNRESTRICTED only, never added to `fg` or `estimatedPcs`. The column shows the total and the processes below it. It is hidden for a tenant that has none.

- [x] Failing tests: list, filter, fill in, conflict on an old version, reader without the permission; Part Stock 200 in a rack and 50 at the line give 250, FG unchanged; the query stays within its time limit (`EXPLAIN` noted).
- [x] Run; FAIL. Implement. Run; PASS. Commit `feat: count differences and semi-finished stock in sight (A22)`.

### Task 5: Close PR-3

- [ ] OpenAPI, client, messages; docs 24, 46 (menu), HANDOFF.
- [ ] Backend suite; web unit tests, type check, ESLint, Prettier; Playwright complete at the six widths, keyboard, axe; the four screens looked at in the built-in browser on the demo tenant with the switch on, with the numbers of doc 58 §4.1, §4.2 and §4.5.
- [ ] Two independent reviews (code reviewer; accessibility and Indonesian wording), fix P1 and P2. Push and PR on the owner's word.

# PR-4: planning, guides, switch on

### Task 6: The planner sees the plan of each process

**Files:** `SpkController::options`, `SpkPrintData`, `SpkPdf`, `SpkWorkbook`; `spk.tsx`, `ppic/work-orders.tsx`, `ppic/mrp.tsx`, `ppic/daily-recovery.tsx`; tests `SpkTest`, `spk-line.spec.ts`, `ppic-*.spec.ts`.

- SPK editor: an operation proposes the plan of its process less what is planned already (`plannedQty`, `openQty` in `options`), not the quantity of the work order. A line that is not counted says who reports it; its progress is that of the other line.
- Generate SPK: *needed 800, made 806 (62 sheets)*; leftovers used per work order; what was skipped and why, as it answers today.
- The printed SPK and its Excel name the leftover to fetch beside the material.
- Work order page: a table of its processes (plan, made, from a rack, at the line), and sheets with pieces per sheet. A quantity changed to whole sheets is said after saving.
- MRP: an order shows its processes with what comes from stock, and the quantity of its work order when it differs. Daily Recovery says the quantity of the work order it made.

- [x] Failing tests with 800, 806 and 62, and with 200 from a rack; pairs and one-process parts as before.
- [x] Run; FAIL. Implement. Run; PASS. Commit `feat: plans per process on the SPK, work order and MRP pages (A22)`.

### Task 7: Routing

**Files:** `RoutingController::stageProblems`, `RoutingsTemplate`, `en.json`, `id.ts`; `routing-screen.tsx`; tests `StageItemsTest`, `master-routing.spec.ts`.

- *Reports quantity* gets its explanation: *No: the pieces are counted at the next process, on the same line.* The errors of step key and count point stand at their operation.
- A version shows which semi-finished items it makes, before approval as well: `DMO001-BLANK`.
- The texts of these checks get keys in both languages, in the import too. The import template explains `Step key` and `Count point`.

- [x] Failing tests: both errors at their field; the items listed; an import with a repeated key names the row.
- [x] Run; FAIL. Implement. Run; PASS. Commit `feat: count points and process items on the routing page (A22)`.

### Task 8: Switch on

**Files:** `config/eora.php`, `compose.yaml` and both `.env.example` files; the 24 older tests; `tests/Support/planning_helpers.php`; `e2e/stack/`.

- `EORA_PROCESS_STAGES` is `true` by default. `compose.yaml` passes it on like `EORA_MFA_REQUIRED`; it does not today, so the office PC could not switch it off from its `.env`.
- The shared fixture is the same with the switch on and off: Blanking and Welding at two lines, both counted. The 24 tests known to fail (PR #191) are adapted to it one by one; each keeps what it proves. A test that only repeats what the process tests prove is removed with that reason in the commit.
- New: work orders released before the switch, of one and of three processes, are finished and closed with it on.
- `stack-e2e`: from a routing with two processes to FG, with 200 put away, through the real API.
- Demo tenant: one part with two processes and one with sheets, so the UAT has data.

- [x] Full backend suite with the switch on **and** with it off, both green. Migrations up, down and up are unchanged since #191.
- [x] Commit `feat: parts with several processes are on (A22, D-173)`.

### Task 9: Guides, UAT and close

- [x] Guides PRL, OPR, MAT, PPC, SUP, INV, QCI: what changes for each (doc 58 §5), in the words of the screens.
- [x] `docs/uat/M7-UAT.md` §A22: about 30 steps from 222 on, with the numbers of doc 58 §4, criteria 1 to 11 each named at the step that shows it. Run on the demo tenant by Claude first; results in the Hasil column; the owner's run on the office PC follows.
- [x] Docs 15, 16, 17, 24, 38, 44 (A22 done), 57 §6, 58 (status), runbook M6 (the switch and the way back), HANDOFF.
- [x] Checks and two reviews as in Task 5. Push and PR on the owner's word.

## After PR-4

1. Office PC: backup, update, migrations `008300` to `008800`, then UAT A8 and §A22.
2. Import files: one part has a repeated step key; regenerate `docs/import-prod` with step keys and count points (owner's data, never committed).
3. A small PR removes the switch.
4. A20, the clean tenant, as planned.

**Rollback:** `EORA_PROCESS_STAGES=false` and a restart: new work orders are released as before A22; those already released with processes are finished as they are, their screens stay. No data is changed.
