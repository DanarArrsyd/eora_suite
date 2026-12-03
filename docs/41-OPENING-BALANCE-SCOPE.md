# 41 — Opening balance (scope proposal)

Status: **APPROVED, 2026-12-03 (D-143)** — owner: "Approve, pakai usulan"; §4 O-1..O-6 decided as proposed.
Progress: slices 1–4 built on `feat/opening-balance` (migration `2026_12_03_005600`, `OpeningBalances` service, Inventory → Opening Balance screen, import template `opening_balances`, BR-INV-12); waiting for PR review and owner merge.

Implementation notes (simpler than §3, same behaviour):
- No `opening_balance_lines` table: the lines live in the request (`inventory_documents.request.lines`), like every other request decided by a second person; a request is never edited — rejected and sent again.
- The Excel import does not create a draft: it submits one request per plant in the committing user's name (Waiting for approval); the CSA still approves on the page. Only roles with `exchange.import.post` import (today SUP).
- Permissions: `inventory.opening.view` INV, CSA, AUD, SUP; `.create` INV, SUP; `.approve` CSA, SUP (never their own request).
Builds on M3 ledger (doc 32, D-096..D-106: posting service, lots, adjustment with two people, reversal, periods), BR-OUT-02 / BR-FG-01 (where FG and semi-finished stock lives), D-141 (stock per owner), import framework (doc 12, idempotent import jobs).

## 1. Why

Tenant `kmi` goes live with stock already on the floor: coils and sheets in RM-WH, blanks in SF-A01, finished parts in FG-A01. Today only raw material can be entered:

| Path | Accepts | Problem for go-live |
|---|---|---|
| RM Receipt (`POST /inventory/receipts`) | RAW / CONSUMABLE only, needs a supplier | FG and blanks refused; old RM stock is recorded as a new delivery from a supplier |
| Adjustment (`POST /inventory/adjustments`) | any item, but a lot-controlled item needs an **existing** lot | every FG and blank of kmi is lot-controlled and has no lot yet → refused |
| Production posting | creates FG / SF lots | needs a WO and consumes material that was already used months ago |

So FG and blank stock cannot be entered. MPS, MRP and Daily Recovery then plan with 0 FG on hand and ask for production that is not needed. The virtual location `V_OPENING` ("Opening balance") was created in M1 for this case but nothing posts to it.

## 2. Proposed behaviour

### 2.1 Document *Opening Balance*
A new inventory document `OPENING_BALANCE` (number `OB-<plant>-<year>-nnnn`, D-049) with **many lines**, posted through `InventoryPostingService` like every other posting (idempotency, period open, balances, audit, outbox):

- Each line: item, location, stock status, qty, owner (Company or a customer, D-141), and for a lot-controlled item: **new internal lot** (automatic number) with optional old lot / heat / coil number and production date of the old lot.
- Each line posts one movement `OPENING_IN`: `V_OPENING → location`. New lots get `origin = 'OPENING'`.
- Works for **every item type**: RAW, CONSUMABLE, SEMI_FINISHED, FINISHED. RM Receipt stays for real deliveries.

Default location and status per item type (user may change within the allowed set):

| Item type | Location type | Stock status |
|---|---|---|
| RAW, CONSUMABLE | RM_WAREHOUSE | UNRESTRICTED (or BLOCKED when incoming release required) |
| SEMI_FINISHED | RM_WAREHOUSE (SF rack) | UNRESTRICTED (BR-OUT-02) |
| FINISHED | FG_WAREHOUSE | UNRESTRICTED (BR-FG-01) |

Not allowed: work center locations (material at production belongs to a WO), virtual locations, QC area with PENDING_QC (old stock is counted, not inspected), NG/scrap areas.

### 2.2 Two people
Same pattern as adjustment (D-100): **INV prepares and submits**, **CSA approves or rejects with reason**; the preparer never decides. Stock moves only on approval. A posted opening balance is corrected by the existing **Reversal** flow (D-101) and a new opening balance, never edited.

### 2.3 Entry: screen + Excel import
- Screen **Inventory → Control → Opening Balance**: list of documents (draft, submitted, posted, rejected), a form page (D-140) with a line grid, item search (EoraCombobox, no native select/date controls), totals per item.
- **Excel template** in Master Data → Import style (existing import framework: validate first, show row errors, idempotent by file hash): one row per lot / coil. The import creates a **draft** document; the CSA still approves on the screen. File 19 sheets 1 and 2 map 1:1 to this template.

### 2.4 Cut-over guard
Opening balance is for go-live only, not a back door for adjustments:
- Effective date = the cut-over date chosen on the document (≤ today, inside an open period).
- **O-2 proposal:** a line is refused when the item already has any posted movement at that plant other than opening balances (from then on use Adjustment). This keeps one clean start per item and plant.

## 3. Data and API (after approval)

- Migration (new, never editing a merged one):
  - `inventory_documents.doc_type` CHECK + `OPENING_BALANCE`; `inventory_movements.movement_code` CHECK + `OPENING_IN`; `lots.origin` CHECK + `OPENING`.
  - `opening_balance_lines` (draft lines before posting: document, line no, item, location, status, qty, owner, old lot no, lot date) with RLS like other inventory tables.
  - permissions `inventory.opening.create` (INV, SUP), `inventory.opening.approve` (CSA, SUP); role templates + `tenants:sync`.
- API: `POST /inventory/opening-balances` (draft), `PUT …/{id}/lines`, `POST …/{id}/submit`, `…/approve`, `…/reject`; list `inventory.opening-balances`; import template `inventory.opening-balance`. Idempotency-Key on writes, If-Match on draft edits, ProblemResponses rows, OpenAPI + client regenerated.
- Docs: BR-INV row (doc 15), doc 17 ERD, doc 23 API, doc 24 states, RBAC, guide INV/CSA, UAT script.

## 4. Decisions for the owner

| # | Question | Proposal |
|---|---|---|
| O-1 | One document type for all item types, or only FG/SF (RM keeps RM Receipt)? | **All types.** Old RM is not a supplier delivery; one path for go-live is simpler to explain. |
| O-2 | When is opening balance allowed? | **Per item and plant, until its first other posting.** After that only Adjustment. |
| O-3 | Who prepares / approves? | **INV prepares, CSA approves** (same as adjustment). SUP can do both but never approve its own. |
| O-4 | Excel import in this slice? | **Yes** — kmi has ~30 items with several coils each; typing per line is slow and error-prone. |
| O-5 | Old lot number? | **Optional text** on the new lot (like supplier lot); internal lot no is always generated. |
| O-6 | Customer-owned opening stock? | **Allowed** for lot-controlled items (owner = customer), same rule as RM Receipt. |

## 5. Slices

1. **Backend:** migration, posting (`OPENING_IN`, new lots), draft/submit/approve/reject API, cut-over guard, tests (posting, two people, guard, lot-controlled vs not, owner, reversal, RLS, idempotent replay).
2. **Screen:** list + form page + decision page, e2e + axe.
3. **Excel import:** template, validation, draft creation, e2e.
4. **Docs + UAT**, then kmi: owner fills file 19 sheets 1–2, imports, CSA approves, Stock Overview and MPS show on-hand.

One PR (`feat/opening-balance`) with the slices as commits, or one PR per slice if the owner prefers.

## 6. Out of scope (separate items from file 19 "Temuan")

- Wire conversion formula (`WIRE_V1`) for RM-SWRM-D7.
- BOM for BLANK-A2019070804010000-LH; BOM check of 63416-74T00 (0.01099 kg/pc).
- Suppliers for SJM / SUP material.
These are master-data fixes or their own scope; they do not block opening balance.

## 7. Acceptance

- An FG lot-controlled item gets an opening balance at FG-A01: after CSA approval Stock Overview shows the qty in a new lot with origin Opening and the old lot number; Movement Ledger shows `V_OPENING → FG-A01`.
- The preparer cannot approve; rejected documents post nothing.
- A second opening balance for an item that already has a production posting at the plant is refused with a clear message.
- Reversal of a posted opening balance brings the balances back; refused when the stock has already moved (D-101).
- MPS of kmi uses the opening FG as on-hand.
- Excel file with a bad row shows the row error and creates nothing; a good file creates one draft; uploading it twice does not create two.
