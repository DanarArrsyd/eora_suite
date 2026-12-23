# A21 PR-5 Production (Produksi) and Incoming Material (Material Masuk) Implementation Plan

**Goal:** the shop floor works from the released SPK line on one page (take material, start, enter the result), and the raw-material warehouse receives and releases what suppliers deliver on one page.

**Architecture:** one new read, `GET /production/floor`: the released SPK lines of a production day with their progress and the material of their work order. Every write stays the existing one: `POST /inventory/material-issues`, `POST /production/runs`, `POST /production/postings`, `POST /inventory/receipts`, `POST /inventory/incoming-releases`. No migration. The old screens keep their addresses and move to Advanced.

**Spec:** `docs/57-SIMPLE-WORKFLOW-SCOPE.md` §2, §6, §9, R-5, R-6, R-11, §10 criteria 9 and 10; BR-CON-05, D-110, D-111, D-121, D-138.

## Rules

- `GET /production/floor` needs `production.run.view` at the plant: MAT and OPR work from the SPK line but do not hold `production.spk.view`. Drafts are never shown.
- A line of an earlier day stays on the list while a run of it is open.
- Taking material proposes the oldest lots up to what the work order still needs; no quantity is proposed when the BOM unit differs from the stock unit.
- The result lists every lot at the work center with its unit. The user enters what is left. A lot left whole was not used and is not posted. Nothing is consumed from the BOM (BR-CON-05).
- A lot that was not measured needs its reason and opens a reconciliation case, as before (D-144).
- Corrections, "weighed what was used" and cancelling stay on the run page under Advanced.
- One key per attempt for every posting; a lost answer never posts twice.

## Tasks

- [ ] 1. `ProductionFloorController`, route, OpenAPI, `ProductionFloorTest`.
- [ ] 2. Web Production: proposals with tests, list, line page, phone view.
- [ ] 3. Web Incoming Material: expected, waiting for release, received.
- [ ] 4. Navigation, EN/ID, E2E and browser check at the §10 widths.
- [ ] 5. Docs, guides, UAT, backlog, HANDOFF.

**Rollback:** revert the PR; posted documents stay valid.
