# Handoff
Updated: 2026-12-16 by Claude Code (Opus 5.5)
## Goal
A15 PR-1 backend: production output without a work order (doc 49, D-162), with the review fixes the owner approved 2026-12-15.
## Done
- Branch `feat/unplanned-output` (from main `2ac1d26`, not pushed): `d0fbcd9` PR-1, `c08caff` round-1 review fixes, round-2 fixes in the next commit.
- WO ends PRODUCTION_COMPLETE; ACCEPTED review closes it; a planner closes after a correction; close refused while the report is PENDING, CORRECTION_NEEDED with its posting not reversed, or a reversal of its posting waits (`guard_unplanned_close` + `closeBlockers`).
- Reporter path only in the report's transaction (`reported_at = now()`); scope plant; source WOs RELEASED/IN_PROGRESS; approved BOM–routing map required; key lock per tenant; same-reporter replay.
- 9 tests in `tests/Feature/Production/UnplannedOutputTest.php`.
## In progress
- Nothing mid-edit.
## Next step
1. Owner: "Push + PR" for `feat/unplanned-output`, then "cek ci dan merge".
2. A15 PR-2: report form (desktop/PWA), review list + overdue finding in Control Tower, notifications, guides, UAT.
## Decisions
- Reporter scope = plant; source WO RELEASED/IN_PROGRESS; "materials issue to the unplanned WO" deferred (owner, 2026-12-15).
## Open issues / risks
- No night-shift test (production date comes from the DB clock); the due date uses max(production date, calendar date).
- Local validation DB `eora_m2s2` fails migrate at 006200 (eora_test is fine); owner stack `eora` workers restarting.
## Commands
- test: `~/.cache/eora-validation/t.sh /tmp/x.log tests/Feature/Production/UnplannedOutputTest.php`  style: `dc.sh run --rm --no-deps --entrypoint vendor/bin/pint db-migrate --test <files>`
