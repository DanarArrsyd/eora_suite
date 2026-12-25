# A22 PR-2 Planning per process — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** plans follow the processes of a part: each SPK line shows its own process, leftovers are used before new material is asked for, and a process that uses sheets is planned in whole sheets.

**Architecture:** one calculator, `StagePlan`, turns a quantity and the leftovers into a plan per process. The release of a work order stores its answer (`work_order_stages.planned_qty`, `from_stock_qty`); everything about a released work order reads that snapshot. Daily Recovery, Generate SPK and MRP call the same calculator for what is not released yet, so the four never disagree.

**Tech Stack:** Laravel 13, PostgreSQL (RLS, deferred constraint triggers), Pest.

**Spec:** `docs/58-MULTI-PROCESS-SCOPE.md` P-6, P-7, P-10, P-12 (MRP part), P-15; §4.1 to §4.4; §6 criteria 2, 5, 8, 10; D-173. PR-1 is #190.

**Status:** approved by the owner on 2026-12-25.

## Owner's answer: whole sheets for every process that uses them

2026-12-25, D-174: a process that uses sheets is always planned in whole sheets, **also when it is the last or the only one**. Its work order is then made for that many pieces: 800 needed, 13 a sheet, gives a work order of **806** and 62 sheets. The 6 finished parts more are wanted. This replaces "a part with one process works as today" (doc 58 §6 criterion 8) for sheets only.

- The quantity is rounded when the work order is made or its quantity is changed, by hand, from MRP, from Daily Recovery or by Generate SPK, so the planner sees it before the release. Coil parts and paired outputs are not touched.
- Material for less than the need: the quantity goes **down** to whole sheets, as a pair does (D-164).
- A work order of an unplanned output (D-162) keeps the quantity that was reported.

## Global constraints

- Everything here works only while `config('eora.process_stages')` is true, the rounding of one-process parts included. Off: every number is the one of today. PR-3 turns it on.
- No stages, so no change except the sheet rounding above for one process, for: one process, paired outputs (D-164, already whole cycles by D-132), work orders with reason `UNPLANNED`, work orders released before.
- The quantity of a work order is rounded only when its last process uses sheets. A leftover never changes it; only the plan of the earlier processes follows.
- Only sheets are rounded, always up, after the leftover is taken off. Coil (KG) is never rounded.
- Pieces per sheet: `blanks_per_sheet × parts_per_blank` of the conversion profile in force; without one, `1 ÷ gross quantity` of the BOM line when that is within 0.1 % of a whole number (1 ÷ 0.076923 is 13). Neither: the need is rounded up to whole sheets and the plan is left alone.
- A leftover serves its owner only (D-135, D-141): a customer's own first, then company stock where `MaterialCapacity::companyServes` allows it.
- A leftover is semi-finished stock with status UNRESTRICTED in a materials rack (`RM_WAREHOUSE`), less what other open work orders still have to take of it. Pieces at a line belong to their work order. It is never counted as finished goods.
- Never the word WIP. New user-facing API texts in `en.json` and `packages/features/src/messages/id.ts` together. No real part data in tests. Run `prettier --check` before a push.
- Next migration number: `008800`.

## Review focus

1. Two work orders of one part are released at the same moment with 200 leftover blanks: together they plan to use 200, not 400 (Task 2).
2. The leftover covers everything: the blanking plan is 0, it asks for no coil, gets no SPK line, and the work order can still be produced and closed (Tasks 2, 4).
3. A leftover that was planned for a work order is gone (adjusted, or used by another): MRP and the shop floor show it as missing; the planner can plan more blanking (Tasks 5, 6).
4. An SPK with a process that is not counted is closed half done: carry-over takes over what is really left, not the whole plan again (Task 3).
5. Customer A's leftover blanks and customer B's need: B's blanking is planned in full (Tasks 1, 5).

## Files

| File | Responsibility |
|---|---|
| `apps/api/database/migrations/2026_12_25_008800_plan_process_stages.php` | columns, changed checks, `work_order_needs`, `mrp_order_stages` |
| `apps/api/app/Modules/Planning/Routing/StagePlan.php` | the calculation: quantity + leftovers → plan per process |
| `apps/api/app/Modules/Planning/Routing/StageRecipe.php` | reads the processes and material lines of a part on a date |
| `apps/api/app/Modules/Planning/Routing/StageLeftovers.php` | leftovers per owner, with the lock a release takes |
| `WorkOrderStages`, `WorkOrderController` | the snapshot at release |
| `SpkProgress`, `SpkController`, `ProductionFloorController`, `SpkPrintData` | progress and material per line |
| `SpkGenerator`, `MaterialCapacity`, `DailyRecoveryPlanner` | Generate SPK and what the material allows |
| `MrpPlanner`, `MrpController`, `CtSql` | net needs and shortages |
| `tests/Unit/StagePlanTest.php`, `tests/Feature/Planning/StagePlanningTest.php`, `tests/Feature/Production/StageSpkTest.php` | tests |

## Tasks

### Task 1: The calculation

**Files:** create `StagePlan.php`; test `tests/Unit/StagePlanTest.php`.

**Interfaces — produces:**

- `StagePlan::of(string $qty, array $stages, array &$leftovers, list<string> $owners): list<array{planned: string, fromStock: array<string, string>, needs: list<array{line: string, qty: string}>, surplus: string}>`
  - `$stages`: in routing order, `array{output: ?string, lines: list<array{line: string, per: string, sheet: bool, perSheet: ?string}>}`. `per` is the gross quantity a piece in the line's unit.
  - `$leftovers`: `"<owner>|<item id>"` → quantity, as `MaterialCapacity` keys its pool. What is used is taken out; `surplus` (made by rounding) is not put in, the caller decides.
  - `$owners`: whose leftovers may be used, in order; `['COMPANY']` or `['<customer>', 'COMPANY']`.
- Rule, from the last process back to the first: `planned` is what the next process takes from it, less nothing for the last one. If a line is a sheet with a known `perSheet` and the process is not the last, `planned` goes up to whole sheets. Then the leftovers of the process before are taken off, and the rest is what that process must make. A sheet need is `ceil(planned ÷ perSheet)`, or `ceil(planned × per)` when `perSheet` is unknown; any other need is `planned × per`, 6 decimals.

- [ ] Write the failing tests, with these values:

| Case | Input | Expected |
|---|---|---|
| owner's example 4.2 | 1000; BLANK coil 0.5, BEND; leftover 200 | BLANK 800, coil 400; BEND 1000, 200 from stock |
| sheets, 4.4 | 800; BLANK 13 a sheet, BEND | BLANK 806, 62 sheets, surplus 6; BEND 800 |
| both | 1000; leftover 200; 13 a sheet | BLANK 806, 62 sheets; BEND 1000, 200 from stock |
| exact sheets | 806; 13 a sheet | 62 sheets, never 63 |
| leftover covers all | 150; leftover 200 | BLANK 0, no need; BEND 150 from stock; 50 left |
| leftover of a later process | 1000; BLANK, BEND, PIERCE; bent 300, blanks 100 | PIERCE 1000, BEND 700, BLANK 600 |
| two owners | 100; customer's 60, company's 100; customer first | 60 and 40; company keeps 60 |
| last process uses the sheet | one stage, 800, 13 a sheet | planned 800, 62 sheets |
| sheet without a conversion | 800 × 0.08 | 64 sheets, plan 800 |
| coil | 801 × 0.5 | 400.5, not rounded |

- [ ] Run; FAIL (class not found). Implement. Run; PASS. Commit `feat(api): plan of each process from quantity and leftovers`.

### Task 2: The release stores the plan

**Files:** migration `008800`; create `StageRecipe.php`, `StageLeftovers.php`; modify `WorkOrderStages::snapshot`, `WorkOrderController` (material insert, work order detail); test `tests/Feature/Planning/StagePlanningTest.php`.

**Migration:**
- `work_order_stages`: `planned_qty numeric(20,6)` and `from_stock_qty numeric(20,6) NOT NULL DEFAULT 0`; `planned_qty` is empty only on rows written before this migration, and readers take the work order's quantity for them.
- `work_order_materials`: `pieces_per_sheet numeric(20,6)`, empty when not a sheet or not known. `CHECK (required_qty > 0)` becomes `>= 0`; zero only for a line of a stage with `planned_qty = 0`.
- The guard on `work_order_materials` now demands `required_qty = round(w.qty × gross, 6)` exactly. New rule, with *P* the stage's `planned_qty`, else the work order's quantity: with `pieces_per_sheet` `ceil(P ÷ pieces_per_sheet)`; else `round(P × gross, 6)`, or for a line in SHEET also its `ceil`. Paired lines keep their rule.
- Deferred check on `work_order_stages`: the last `planned_qty` is the work order's quantity; `0 <= from_stock_qty <= planned_qty`; the process before plans at least `planned_qty − from_stock_qty`; `from_stock_qty = 0` on the first.
- View `work_order_needs` (`security_invoker = true`): `work_order_id, stage_id, item_id, uom_id, required_qty` of the material lines, and per stage with `from_stock_qty > 0` one row for the item of the process before, in PCS. This is what a released work order must be issued.
- `down()` refuses when a stage has a `planned_qty` that differs from its work order's quantity.

**Interfaces — produces:**
- `StageRecipe::of(EoraPostgresConnection $db, string $plant, string $item, string $bomVersion, string $routingVersion, string $date): list<Stage array as StagePlan takes it>` — empty when the version has no stages. Each material line goes to the process its approved BOM-routing map names, else to the first: the rule of `WorkOrderController`, moved here so both use one.
- `StageLeftovers::read(EoraPostgresConnection $db, string $plant, list<string> $items, bool $lock = false): array<string, string>` — `"<owner>|<item>"` → rack stock less the open part of `from_stock_qty` of released work orders (needed − net issued). `$lock` takes `pg_advisory_xact_lock` per plant and item, in item order.
- `WorkOrderStages::snapshot` writes `planned_qty` and `from_stock_qty`; the work order detail answers `stages: [{id, no, processName, stepKey, workCenterId, workCenterCode, plannedQty, fromStockQty, sheets}]` (PR-3 also needs this list to start a run without an SPK line).

- [ ] Failing tests: 4.2 and 4.4 end to end through the API, stages and material lines with the numbers above; leftover covers all → blanking 0, coil line 0, the work order is issued the blanks, bent and closed; two releases at once in two processes (`tests/Support/`, as `stage_post_and_hold.php`) use 200 together; another customer's leftover is not used; company leftover serves a customer only where it may top up; a single-process sheet part of 800 becomes a work order of 806 with 62 sheets, made by hand, changed by hand and from MRP; SQL as `eora_app` with 61.54 or a last process below the work order's quantity is refused; switch off → `61.538400` as today.
- [ ] Run; FAIL. Implement. Run with `WorkOrderApiTest`, `ProcessStageReleaseTest`, `PairedBlankingTest`; PASS. Commit `feat(api): a release plans each process and uses leftovers first`.

### Task 3: Progress of an SPK line is its process

**Files:** modify `SpkProgress`, `SpkController` (detail, carry-over, revision guards), `ProductionFloorController::lines`; test `tests/Feature/Production/StageSpkTest.php`.

- Good, NG rework and NG reject of a line count the item its run's stage makes, the part itself on the last. Without a stage: as today.
- A line of a process that is not counted has no result of its own. It answers `counted: false` and `reportedBy: {opSeq, processName}`. Its done and remaining are those of the line of the counted process that reports it, for the same work order in the same SPK, never more than its own plan; without such a line nothing is done yet.
- Carry-over uses these remainders, so both lines move together.

- [ ] Failing tests: the numbers of 4.1 (line Blank: plan 1000, done 1000, left 0; line Bending: plan 1000, done 800 of which 790 good and 10 NG, left 200); a repair of a blank does not change the line; BLANK not counted + BEND 600 of 1000 → both have 400 left, the carry-over takes 400 and 400; a plan is not lowered below what the process has posted; the floor list answers the same numbers; a work order without stages as before.
- [ ] Run; FAIL. Implement. Run with `SpkExecutionTest`, `ProductionFloorTest`, `SpkTest`, `SpkAutoCloseTest`; PASS. Commit `feat(api): progress of an SPK line is that of its process`.

### Task 4: Generate SPK

**Files:** modify `MaterialCapacity::recipe`, `::consumeAs`, `DailyRecoveryPlanner`, `SpkGenerator::generate`; test `StageSpkTest.php`.

- `MaterialCapacity`: a recipe with stages is consumed through `StagePlan` for the run's owner, leftovers from the same pool as the material. What rounding makes too much goes back into the pool as leftover, as the other side of a pair does (D-164 R-6). Its commitments of released work orders come from `work_order_needs`.
- `SpkGenerator`: an operation is planned for its stage's `planned_qty` (one that is not counted: the stage that reports it), not for the work order's quantity. `posted` is the good output of that stage before today. The cap from the operation before it becomes what that one has, plus `from_stock_qty`. An operation planned for 0 gets no line and is not listed as skipped.
- The fingerprint of Daily Recovery gains the stage recipes, only when a part has stages, so saved plans of other parts stay valid.

- [ ] Failing tests: a one-process sheet part needs 800 → work order 806, with nuts for 800 only → 793; a need of 1000 with 200 blanks in a rack → work order 1000, lines Blank 800 and Bending 1000; with 13 a sheet, Blank 806; material for 800 and 200 blanks → 1000 planned and nothing short; the same without the blanks → 800 and 200 short; two parts of one coil share it with the leftover counted once; Generate twice on a day adds nothing; the day after Blank 1000 and Bending 800, both planned 1000, Generate adds nothing (their SPK lines still hold the plan) and the carry-over brings Bending 200 and no Blank; two operations at one line, the first not counted → both lines, one place for the result; a saved plan of a one-process part keeps its fingerprint.
- [ ] Run; FAIL. Implement. Run with `SpkGenerateTest`, `DailyRecoveryTest`, `OwnerAwareRecoveryTest`, `FinishedPairTest`; PASS. Commit `feat(api): Generate SPK plans each process and uses leftovers first`.

### Task 5: MRP

**Files:** modify `MrpPlanner::run`, `::makeOrder`, `::input`, `MrpController::show`; the migration's `mrp_order_stages`; test `tests/Feature/Planning/StagePlanningTest.php`.

- `mrp_order_stages` (insert-only, like the other children of a run): order, stage item, needed, from stock, to make. It explains why an order asks for less material.
- At the start of a run the leftovers are read once. They go first to Drafts already released from the plan, in due-date order, then to planned orders in the order they are written. `makeOrder` asks `StagePlan` for the needs of each BOM line; owners follow the order's customer.
- `input()` reads needs of released work orders from `work_order_needs`, and those of Drafts through `StagePlan` instead of `w.qty × gross`.
- A leftover still to be issued to a released work order that is no longer in a rack is a shortage of that work order: a warning `LEFTOVER_MISSING` on the part's row, never a purchase.

- [ ] Failing tests: an order of 1000 with 200 blanks asks coil for 800 and shows 200 from stock; two orders of 600 in two weeks → 400 and 600; with sheets → 62; a released work order that will take the 200 leaves nothing for the next order; customer A's blanks do not lower customer B's need; the leftover planned for a released work order is adjusted away → `LEFTOVER_MISSING`; safety stock and a part without stages give the same rows as before.
- [ ] Run; FAIL. Implement. Run with `MrpTest`, `MrpOwnerTest`, `MpsTest`; PASS. Commit `feat(api): MRP nets leftovers of a process before asking for material`.

### Task 6: What the shop floor and the Control Tower ask for

**Files:** modify `ProductionFloorController::materials`, `::owners`, `CtSql::SHORTAGE`, `WoProgressQuery`, `SpkPrintData`; test `StageSpkTest.php`, `ControlTowerQueriesTest`.

- `materials()` lists per line what its own process uses, from `work_order_needs` by stage: the coil at Blank, the leftover blanks and the nuts at Bending. Pieces the process before puts at the line are not listed as something to fetch.
- The proposal of lots for a leftover is oldest lot first, as for any material (`StockQuery` age sort); its owner rule is the material's.
- The shortage view reads `work_order_needs`. The SPK print shows the material of the line's stage, in whole sheets.

- [ ] Failing tests: two processes at one line each list only their own material; 200 leftover blanks are asked for at Bending, not at Blank; a missing leftover is a shortage in the Control Tower; the print of the Blank line says 62 SHEET; a work order without stages lists as before.
- [ ] Run; FAIL. Implement. Run with `ProductionFloorTest`, `ControlTowerQueriesTest`, `SpkTest`; PASS. Commit `feat(api): material per process on the floor and in the Control Tower`.

### Task 7: Contract, documents and full checks

- [ ] `ProblemResponses.php`, OpenAPI export, regenerated client; messages EN and ID.
- [ ] Docs 15 (BR-PLN: whole sheets, leftovers first), 17, 24, 38 (progress and Generate), 58 (D-174), HANDOFF.
- [ ] Migration up, down and up on a copy of the demo data, schemas compared, as for PR-1.
- [ ] Full backend suite with the switch off; `tests/Feature/{Planning,Production,Inventory,Traceability}` with it on, with a fixture of one counted process (the trial of PR-1: change the shared fixture for good, so the switch can go on in PR-3). Every failure left with the switch on is named with its reason.
- [ ] Prettier, ESLint, type check, web unit tests, Pint, PHPStan.
- [ ] Two independent reviews (code reviewer, silent-failure hunter), fix P1 and P2, commit. Push and PR on the owner's word.

## Left for PR-3

Screens: Production (process, leftover to return), Part Stock column for semi-finished stock and its API field (P-12), list *Selisih hitung* with its date, stages and sheets on the work order and SPK pages, count point on the routing page, guides, UAT. The switch goes on and is removed.

**Rollback:** leave the switch off. The migration goes back only while no stage is planned for another quantity than its work order.
