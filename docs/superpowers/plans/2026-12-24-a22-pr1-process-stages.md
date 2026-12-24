# A22 PR-1 Process stages: stock and posting — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** in one work order, every counted process but the last makes semi-finished stock at the line of the next process; only the last makes the finished part.

**Architecture:** releasing a work order snapshots its counted operations into `work_order_stages`. A run belongs to one stage; its posting consumes the stage's inputs and puts the output where the next stage consumes it, as an ordinary lot-controlled `SEMI_FINISHED` item in the existing ledger. A work order without stage rows behaves exactly as today, so old, single-process, paired and unplanned work orders need no branch of their own.

**Tech Stack:** Laravel 13, PostgreSQL (RLS, deferred constraint triggers), Pest.

**Spec:** `docs/58-MULTI-PROCESS-SCOPE.md` P-1..P-5, P-7..P-11, P-13, P-14, P-16, P-17; §4.1, §4.5; §6 criteria 1, 3–8, 11; D-173.

## Global constraints

- Stage rows are written only while `config('eora.process_stages')` is true (`EORA_PROCESS_STAGES`, default `false`). PR-3 turns it on for good and removes it. Until then nothing changes for users.
- No stage rows for: a routing with one operation, a paired output (D-164), a work order with reason `UNPLANNED` (D-162).
- Stage item: code `<ID PART>-<STEP KEY>`, name `<PART NAME> (<STEP KEY>)`, type `SEMI_FINISHED`, unit PCS, lot-controlled, no inspection. An operation without a step key uses `OP<op_seq>`.
- Never the word WIP. An unexplained difference is "not explained yet", never "lost" (D-024).
- One owner per posting (D-135); tenant tables get composite FKs, forced RLS on `ctx_api.context()`, column grants, the audit stamp.
- New user-facing API texts in `en.json` and `packages/features/src/messages/id.ts` together. No real part data in tests.
- Database rules are tested as `eora_app`, never as a superuser. Next migration number: `008700`.

## Review focus

1. Two stages at the **same** work center: the coil and the blanks of one work order lie in one location. A blanking result must not consume blanks, nor a bending result coil (Task 3).
2. Two people take the same 200 blanks for two results at once: the second is refused, stock never goes below zero (Task 3).
3. The blanking result is reversed after bending used some of it: refused; allowed again after the bending result is reversed (Task 5).
4. A repaired blank comes back after its work order was closed: it goes to a materials rack, not to a closed work order (Task 6).
5. A routing revision renames or drops a step while blanks of the old step are in a rack: the item stays usable by a work order whose routing still has that step key (Task 1).

## Files

| File | Responsibility |
|---|---|
| `apps/api/database/migrations/2026_12_24_008700_add_process_stages.php` | tables, columns, patched guards |
| `apps/api/app/Modules/Planning/Routing/StageItems.php` | the semi-finished item of a step |
| `apps/api/app/Modules/Production/Application/WorkOrderStages.php` | snapshot at release; the stage of a run and its inputs |
| `apps/api/app/Modules/Production/Application/CountDifferences.php` | records a difference with its cause |
| `RoutingController`, `RoutingsTemplate` | step key and count point rules |
| `WorkOrderController` | calls the snapshot at release |
| `ProductionController` | run ↔ stage; inputs and destination of a posting |
| `MaterialFlowController`, `InventoryPostingService` | issue of a stage item; return with a difference |
| `ReworkOrderController` | where a repaired stage item goes |
| `VarianceCalculator`, `WorkOrderReconciler` | pieces in against pieces out per stage |
| `apps/api/tests/Support/stage_helpers.php`, `tests/Feature/Production/ProcessStage*Test.php` | tests |

## Tasks

### Task 1: Step keys, count points and stage items

**Files:** create the migration (part 1: `item_stages`), `StageItems.php`; modify `RoutingController::submit`, `::approve`, `RoutingsTemplate`; test `tests/Feature/Planning/StageItemsTest.php`.

**Interfaces — produces:**
- `StageItems::ensure(EoraPostgresConnection $db, string $routingVersionId): array<string, string>` — routing operation id → stage item id, for every counted operation but the last. Idempotent; the same step key of a later version gives the same item.
- `item_stages (tenant_id, item_id, step_key, stage_item_id)`, unique on `(tenant_id, item_id, step_key)` and on `(tenant_id, stage_item_id)`.

- [ ] Write the failing tests:
  - `approving a routing makes one item per counted step but the last`: BLANK, BEND, PIERCE on `DMO001` → `DMO001-BLANK`, `DMO001-BEND`; semi-finished, PCS, lot-controlled, `inspection_required = false`; audit `item.created` with `source = routing`.
  - `a second version with the same steps makes no new item`; a renamed step makes one new item and keeps the old one `ACTIVE`.
  - `refuses at submit`: a repeated step key (`operations.1.stepKey`); the last operation with `isCountPoint = false` (`operations.N.isCountPoint`); `isCountPoint = false` when the next operation is at another work center.
  - `an existing item with that code that is not this step's` → 409 `STAGE_ITEM_CODE_TAKEN`, nothing approved.
  - the import refuses the same three cases by row.
- [ ] Run `~/.cache/eora-validation/t.sh <log> tests/Feature/Planning/StageItemsTest.php`; expect failures for the missing table.
- [ ] Implement. `ensure()` runs after `lifecycle_api.approve_routing_version` in the same transaction, single and bulk approval alike, only while the switch is on; the three submit checks are always on.
- [ ] Run again; expect PASS. Commit `feat(api): semi-finished item per counted process step`.

### Task 2: Stages of a released work order

**Files:** migration part 2; create `WorkOrderStages.php`; modify `WorkOrderController` (the shared release used by the planner and by Generate SPK); test `ProcessStageReleaseTest.php`; create `stage_helpers.php`.

**Interfaces — produces:**
- `work_order_stages (id, work_order_id, stage_no, routing_operation_id, op_seq, work_center_id, output_item_id NULL on the last)`; insert only, immutable; `work_order_materials.stage_id`.
- `WorkOrderStages::snapshot(EoraPostgresConnection $db, string $workOrderId): void`
- `WorkOrderStages::ofRun(EoraPostgresConnection $db, string $runId): ?Stage` with `Stage { string $id; int $no; string $workCenterId; ?string $outputItemId; ?string $inputItemId; ?string $nextWorkCenterId; }`
- `psFixture(object $test, array $t, array $steps): array` — a released work order of `DMO001` for 1000 pcs with the given steps, coil at the first line.

- [ ] Failing tests:
  - three counted steps → stages 1–3; the last has no output item; each input is the output of the one before.
  - BOM lines go to the stage of the operation the approved BOM–routing map names; without a map, to stage 1; a line mapped to an uncounted operation goes to the next counted one.
  - BLANK and BEND with `count point = NO`, then PIERCE: one stage, all material on it.
  - no rows for a single operation, a paired routing, an `UNPLANNED` work order, or with the switch off.
  - as `eora_app` by SQL: a stage row for a released work order, an update and a delete are refused.
- [ ] Run; expect FAIL. Implement; `snapshot()` calls `StageItems::ensure()` first, so a routing approved before this change works. Run; expect PASS. Commit `feat(api): snapshot the counted processes of a work order`.

### Task 3: Run and posting per stage

**Files:** migration part 3 (`production_runs.stage_id`; patches of `eora_check_production_posting`, `eora_guard_material_leg`, `eora_guard_run_spk_line`); modify `ProductionController::open`, `runForPosting`, `postRun`, `respondRun`, `InventoryPostingService` leg rule; test `ProcessStagePostingTest.php`; support script `tests/Support/stage_post_and_hold.php`.

**Interfaces — consumes** `WorkOrderStages::ofRun`. **Produces:** `POST /production/runs` takes `stageId` when the work order has more than one stage at the work center; run detail gains `stage: {id, processName, outputItemCode, last}`.

Destination of `OUTPUT_GOOD`: a stage with a next one → the `MAT_AT_PROD` location of the next stage's work center, `UNRESTRICTED`, naming the work order. The last stage → QC as today.

- [ ] Failing tests, with the numbers of doc 58 §4.1:
  - blanking good 1000 → `DMO001-BLANK` 1000 at the bending line; nothing Pending QC, nothing of `DMO001`.
  - bending, 200 left, good 790, NG reject 10 → `DMO001` 790 Pending QC, 10 rejected, blanks 200 at the line; trace of the finished lot reaches the coil through the blank lot, and back.
  - blanking 1100 on a work order of 1000 is accepted (P-7).
  - both stages at one work center: each result lists and accepts only its own inputs; the other stage's item → 422 `consumptions.0.itemId`.
  - a result of a later stage without its input item, or with more pieces than it used → 422; there is no over-report reason for it (P-4).
  - an SPK line of an uncounted process → 409 naming the process that takes the result.
  - two processes consume the same 200 blanks → one 201, one 409 `INSUFFICIENT_STOCK`; 0 left.
  - blanks from a customer's coil carry that owner; mixing owners is refused (criterion 5).
  - by SQL as `eora_app`: good of a middle stage into QC, into another work order, or as the finished item → refused.
- [ ] Run; expect FAIL. Implement. Run with `ProductionPostingTest`, `PairedBlankingTest`, `PairedCoilTest`, `FinishedPairTest`, `UnplannedOutputTest`, `SpkExecutionTest`; expect all PASS unchanged. Commit `feat(api): each process reports its own output`.

### Task 4: Count differences at the result and at the return

**Files:** migration part 4 (`count_differences`; movement code `COUNT_DIFFERENCE`, only in `MAT_RETURN`, only of a stage item, line → `V_ADJUSTMENT`); create `CountDifferences.php`; modify `postRun`, `MaterialFlowController::requestReturn`, `::receive`, `InventoryPostingService::receiveReturn`; test `ProcessStageDifferenceTest.php`.

**Interfaces — produces:**
- causes `NG_NOT_RECORDED`, `PREVIOUS_COUNT`, `SETUP`, `UNKNOWN`, or `null` = not filled in yet. The cause is never required. NG entered with the result leaves no difference.
- query resource `production.count_differences` (part, process, work order, lot, quantity, cause, who, production date of the difference; filter `causeMissing`), read with `production.run.view`; `PATCH /production/count-differences/{id}` `{cause, note?}` with If-Match and `production.posting.post`, audited, also after the work order is closed. It never changes stock.
- posting body `differenceCause`, `differenceNote`; return body `nothingLeft: bool`; receive body `differenceCause`, `differenceNote`.
- `CountDifferences::record(EoraPostgresConnection $db, string $documentId, string $itemId, ?string $lotId, string $qty, string $cause, ?string $note): void`

- [ ] Failing tests, with doc 58 §4.5 (1000 blanks, 800 good):
  - left 150 without a cause → posted, blanks 150, one difference of 50 with `cause = null`, listed by `causeMissing`; the answer names the 50 pcs.
  - its cause is filled in later → listed with it, no longer under `causeMissing`, audited, stock unchanged; by another role or tenant → refused; a second writer with an old version → 412.
  - the work order closes while a cause is missing; the difference stays listed.
  - left 150, good 800, NG reject 50 → posted, no difference.
  - return with `nothingLeft`, received 150 of 200, with or without a cause → rack 150, line 0, one difference of 50, the work order closes.
  - a partial return without `nothingLeft` keeps the rest at the line, as today.
  - 250 counted → refused, stock unchanged, the text says to correct the earlier result or adjust the stock (P-17).
  - a replayed request records the difference once; reversing the result or the return removes its difference from the open ones.
  - a raw material return keeps today's behaviour; `COUNT_DIFFERENCE` on a coil by SQL → refused.
- [ ] Run; FAIL. Implement. Run with `tests/Feature/Inventory`; PASS. Commit `feat(api): record a count difference with its cause`.

### Task 5: Leftovers, close and reversal

**Files:** patch `eora_guard_material_leg` for the issue; modify `MaterialFlowController::issue`; test `ProcessStageLeftoverTest.php`.

- [ ] Failing tests:
  - 200 blanks returned to a rack are issued to a **new** work order of `DMO001`, to the line of the stage that consumes them; to any other line, or to another part's work order → 422.
  - a work order with 200 blanks at the line does not close; after the return it does (D-063).
  - reversing the blanking result after bending used it → 409 `REVERSAL_BLOCKED_BY_DOWNSTREAM`; after the bending result is reversed → accepted, coil back at the line.
  - a customer's blanks are refused for another customer's work order.
- [ ] Run; FAIL. Implement: an issue accepts the input item of any stage of the work order besides its material lines. Run; PASS. Commit `feat(api): store and reuse what a process left over`.

### Task 6: Repair of a middle stage

**Files:** migration part 5 (rework legs); modify `ReworkOrderController`, `InventoryPostingService` leg rule; test `ProcessStageReworkTest.php`.

- [ ] Failing tests: NG rework of blanks → repair area; repaired good → the bending line of its work order, `UNRESTRICTED`, not Pending QC; work order closed meanwhile → the plant's first active `RM_WAREHOUSE` location; reject → NG area. A finished part's repair still goes to final QC.
- [ ] Run; FAIL. Implement. Run with `ReworkOrderTest`; PASS. Commit `feat(api): repaired blanks go back to their process`.

### Task 7: Variance per stage

**Files:** modify `VarianceCalculator::theoretical`, `::consumedKg`, `WorkOrderReconciler`; test `ProcessStageVarianceTest.php`.

Rules: a stage that consumes the stage item allows as many pieces as it consumed (1 : 1). For the work order: T is that of the stage that uses the profiled material; Good is the last stage's; GYV is the sum of the stage differences; kilograms count raw material in and the last stage's pieces, NG and scrap out, never the stage items in between. A formula change gets a new `formula_code` version; stored results keep theirs.

- [ ] Failing tests: coil for 1000 → blanking GYV 0; bending 850 used, 800 made → −50, and −50 on the work order, once; Good of the work order 800, not 1800; an NG blank without a net weight → kilograms `NOT_CALCULABLE` with the reason, never a wrong number; a difference beyond the tolerance opens one case at close.
- [ ] Run; FAIL. Implement. Run with `VarianceIndicatorsTest`, `WorkOrderReconciliationTest`, `ReconCaseWorkflowTest`; PASS. Commit `feat(api): variance per process`.

### Task 8: Contract, documents and full checks

- [ ] `ProblemResponses.php`, `OpenApiContractTest`, EN/ID messages; export OpenAPI, regenerate the client.
- [ ] Migration down and up; full backend suite once with the switch off (nothing changed) and `tests/Feature/{Production,Planning,Inventory,Traceability}` once with it on; Pint, PHPStan, web typecheck and unit tests.
- [ ] Docs 04 (codes), 15 (BR-OUT-11 stage output, BR-CNT-04 count difference), 16, 17, 24, ADR-0004; HANDOFF.
- [ ] Two independent reviews (code reviewer, silent-failure hunter), fix P1/P2, commit. Push and PR on the owner's word.

## Left for the next PRs

- **PR-2:** progress per SPK line, Generate SPK and MRP with leftovers (P-6, P-12), whole sheets (P-15).
- **PR-3:** Production, Part Stock and return screens, count point on the routing screen, guides, UAT; the switch goes on.

**Rollback:** leave the switch off. The migration goes back only while no stage row, stage item or count difference exists.
