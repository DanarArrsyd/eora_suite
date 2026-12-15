# Handoff
Updated: 2026-12-15 by Claude Code (Opus 5.5)
## Goal
A15 PR-1 backend: production output without a work order (doc 49, D-162), then fix the review findings the owner approved ("Pakai usulan, fix semua").
## Done
- Branch `feat/unplanned-output` from main `2ac1d26`: `d0fbcd9` migration 007300, UnplannedOutputController (report/show/review), ProductionController refactor (startRun, runForPosting, postRun), WorkOrderController::closeReported, MAT_REALLOCATE (`RAL-`) in posting service, OpenAPI + client regenerated, docs 04/17/24/49/51, 4 tests. Full backend suite 659 green; not pushed.
## In progress
- Nothing mid-edit. Review findings below not fixed yet.
## Next step (owner approved all proposals)
1. WO ends at PRODUCTION_COMPLETE, not CLOSED: patch `eora_guard_work_order` (new branch before `ELSIF NEW.status = 'CLOSED' AND OLD.status IN (...)`: IN_PROGRESS→PRODUCTION_COMPLETE for UNPLANNED via `eora_unplanned_by_actor`, no open run, no material left); add `completeReported()`; review ACCEPTED closes the WO in the same request (close guard: allow reviewer with `production.unplanned.review` when report ACCEPTED by actor; drop reporter from close patch). CORRECTION_NEEDED: reversal + correction posting by PRL, then planner closes normally. PRODUCTION_COMPLETE is already excluded from MPS/MRP/DR/SPK/CT lists.
2. Migration: `eora_unplanned_by_actor` and report insert guard require `reported_at = pg_catalog.now()`; source WO status RELEASED/IN_PROGRESS only (drop ON_HOLD in leg guard + controller); `down()` check: `ALTER TABLE work_orders NO FORCE ROW LEVEL SECURITY` → check → FORCE.
3. Controller: `due_date` = max(productionDate, calendarDate); `pg_advisory_xact_lock(hashtextextended('unplanned:'||key,0))` before replay; replay only for the same reporter else 409 IDEMPOTENCY_KEY_REUSED; after release refuse 409 WO_MASTER_MISSING without APPROVED `bom_routing_maps` for (bom_version_id, routing_version_id); sort lines item|lot|source; put measured remaining per line in the RAL document note.
4. DocumentsQuery/MovementsQuery TYPES + label: `MAT_REALLOCATE` = "Material re-allocation".
5. Tests: fixture needs an approved map (see tests/Feature/Planning/BomTest.php:155-180 flow) or prFixture will now fail; reversal + correction of an unplanned posting; review ACCEPTED by another PRL closes WO; window closed in a later transaction (insert WO+report as PRL, commit, then submit refused); replay by another user → 409; WEIGHED_REMAINING.
6. Docs: doc 49 U-9 + scope = plant + "MAT issue to Unplanned WO" deferred; D-162 note; doc 24 status; doc 04 row 11c; fix doc 49 status date (2026-12-15). Then rerun full suite (`~/.cache/eora-validation/t.sh <log>` serial), pint, phpstan, re-review, ask owner "Push + PR".
## Decisions
- Reporter scope = plant (no work-center assignment exists); source WO RELEASED/IN_PROGRESS only; MAT-issue path deferred until a real case (owner, 2026-12-15).
## Open issues / risks
- Local validation DB `eora_m2s2` fails migrate at 006200 (eora_test is fine); owner stack `eora` workers restarting.
## Commands
- test: `~/.cache/eora-validation/t.sh /tmp/x.log tests/Feature/Production/UnplannedOutputTest.php`  style: `dc.sh run --rm --no-deps --entrypoint vendor/bin/pint db-migrate --test <files>`  openapi: see docs/51 / composer openapi:export (memory_limit=1G)
