# 16 — State Machines for Critical Transactions

Conventions: document states (workflow) are separate from stock statuses (ADR-0002). Every transition = authorized command → validation → (ledger posting if any) → audit event → outbox event, inside one DB transaction. `Posted` documents are immutable; `Reversed` is reached only through a linked reversal document. Guards reference rules in doc 15.

## 1. Work Order
```mermaid
stateDiagram-v2
  [*] --> Draft
  Draft --> Released: release (BR-PLN-01 snapshot)
  Draft --> Cancelled: cancel
  Released --> InProgress: first run started
  Released --> Cancelled: cancel (no issue/run posted)
  InProgress --> OnHold: hold (reason)
  OnHold --> InProgress: resume
  InProgress --> ProductionComplete: leader declares complete (no open run)
  ProductionComplete --> InProgress: reopen (supervisor, before Closed)
  ProductionComplete --> Closed: close (BR-PLN-03)
  Closed --> [*]
  Cancelled --> [*]
```
| Transition | Actor | Guard | Ledger | Event |
|---|---|---|---|---|
| release | PPIC | BOM/routing/CP/SY/NW versions effective; demand link valid | none | `wo.released` → Production, Materials |
| cancel from Released | PPIC | no posted issue/run for WO | allocations released | `wo.cancelled` |
| submit / withdraw / return (M4, D-109) | PPIC asks; requester withdraws; approver returns with a reason | Draft ⇄ **Submitted** ("waiting for release"): a manual WO outside MPS waits for a second person | none | `wo.release_requested`, `wo.release_returned` |
| release (M4, D-109) | approver ≠ requester (`planning.wo.approve`) | approved BOM + primary routing versions in force (`WO_MASTER_MISSING` otherwise); snapshot written once | none | `wo.released` |
| close | PPIC + (approver if exception) | no open runs; no WO allocation at MAT_AT_PROD; indicators FINAL or case open; no PENDING drafts | none | `wo.closed` |

## 2. Material Issue (with optional two-step custody)
```mermaid
stateDiagram-v2
  [*] --> Draft
  Draft --> Submitted: submit
  Submitted --> Posted: post (single-step tenants)
  Submitted --> InTransit: post (two-step tenants)
  InTransit --> Accepted: production accepts full qty
  InTransit --> PartiallyAccepted: accepts less (discrepancy case)
  Draft --> Cancelled
  Posted --> Reversed: reversal doc (approval)
  Accepted --> Reversed: reversal doc (approval)
```
| Transition | Ledger legs | Guard |
|---|---|---|
| post (single-step) | `RM_WAREHOUSE/UNRESTRICTED −q` → `MAT_AT_PROD(WC)/UNRESTRICTED +q`; allocation to WO | BR-ISS-04, BR-INV-04/06 |
| post (two-step) | `RM_WAREHOUSE −q` → `CUSTODY_TRANSIT +q` | same |
| accept | `CUSTODY_TRANSIT −a` → `MAT_AT_PROD +a`; if `a<q` remaining stays in transit and case `CUSTODY_DISCREPANCY` opens | acceptor ≠ issuer |

## 3. Production Run and Production Posting
```mermaid
stateDiagram-v2
  [*] --> Planned
  Planned --> Running: start (machine, die, shift, operator, lots)
  Running --> Paused: downtime / breakdown
  Paused --> Running: resume
  Running --> Reporting: stop run
  Reporting --> Reported: post Production Posting(s)
  Reported --> Closed: leader closes run (all measurements captured)
  Reported --> Reporting: add correction posting (before close)
  Closed --> [*]
```
Production Posting document: `Draft → Posted → (Reversed)`. Post = one atomic transformation (ADR-0004): consume legs (measured, BR-CON-01..03), produce legs Good/NG Rework/NG Rejected/Scrap. Lot Split (remnant) and Material Return are separate documents posted before measured remaining is recorded. Multi-shift run: one posting per shift (BR-PER-04); one regular posting per (run, production date, shift) is enforced by a unique key (BR-OUT-08, D-058). Event `production.output_posted` → Quality (if PENDING_QC), PPIC.

**Parts with several processes (D-173, on since A22 PR-4; `EORA_PROCESS_STAGES`):** a run belongs to one process of its work order. Posting a process that is not the last moves its Good to the line of the next one; the work order closes only when no pieces of a process are left at a line (D-063): used, returned to a rack, or taken off by a counted return. A count difference has no state that holds anything up: `reason not filled in` → `filled in`, changed later only in its reason.

## 4. Inspection Lot (Quality)
```mermaid
stateDiagram-v2
  [*] --> Pending: created by Good Output posting
  Pending --> InInspection: inspector starts
  InInspection --> PartiallyDisposed: disposition < lot qty (split)
  InInspection --> Disposed: full qty disposed
  PartiallyDisposed --> InInspection
  Disposed --> [*]
```
Disposition lines (each is a status-change movement at `QC_AREA`/`NG_AREA`):
| Disposition | From → To stock status | Next |
|---|---|---|
| Accept | `PENDING_QC → QC_RELEASED` | FG Receipt (separate) |
| Hold | `PENDING_QC → HOLD` | later Accept/Reject (`HOLD → PENDING_QC` then dispose, or `HOLD → REJECTED`) |
| Rework | `PENDING_QC / HOLD → REWORK` (move to the repair area, an NG_AREA) | Rework Order (`OPEN → COMPLETED / CANCELLED`; a reversed result reopens a completed order) → `REWORK → PENDING_QC / REJECTED` (D-165). FG found damaged in the warehouse joins here: `UNRESTRICTED → REWORK` by an approved `FG_RECALL`, undone by a reversal after its Rework Order |
| Reject | `PENDING_QC → REJECTED` (move to NG_AREA) | Scrap Disposition |
Guards: BR-QC-01..03. Reversal of a disposition allowed only if no downstream document (FG Receipt, Rework Order, Scrap Disposition) is posted; otherwise reverse downstream first.

## 5. FG Receipt
`Draft → Posted → (Reversed)`. Post: `QC_AREA/QC_RELEASED −q` → `FG_WAREHOUSE(bin)/UNRESTRICTED +q`, handling unit assignment. Guard: q ≤ QC_RELEASED balance of that lot. Reversal blocked if FG quantity already allocated/picked beyond remaining. Event `fg.received` → PPIC, Delivery.

## 6. Delivery Order and Shipment
```mermaid
stateDiagram-v2
  [*] --> Draft
  Draft --> Allocated: allocate FG (allocations only, BR-INV-08)
  Allocated --> Picking: pick list issued
  Picking --> Staged: pick confirmed (FG_WAREHOUSE → STAGING)
  Staged --> Shipped: dispatch posted (STAGING → V_CUSTOMER)
  Shipped --> Delivered: proof of delivery
  Allocated --> Draft: release allocation
  Shipped --> PartiallyReturned: customer return (V2 detail)
  Delivered --> [*]
```
Partial shipment = multiple Shipment documents per Delivery Order. Over-shipment blocked (BR-FG-03).

## 7. Reconciliation Case
```mermaid
stateDiagram-v2
  [*] --> ReconciliationRequired: tolerance breach / unmeasured consumption / custody discrepancy
  ReconciliationRequired --> InvestigationOpen: owner assigned
  InvestigationOpen --> EvidenceCollected: measurements, attachments
  EvidenceCollected --> Reviewed: reviewer ≠ owner
  Reviewed --> InvestigationOpen: more evidence
  Reviewed --> ApprovedResolution: approver (maker-checker)
  ApprovedResolution --> Closed: resolution actions posted (adjustment/reclassification/master-data fix)
  Closed --> InvestigationOpen: reopen (reversal of included doc, approval)
```
Resolution types: `MEASUREMENT_ERROR`, `UNREPORTED_OUTPUT` (late posting), `STANDARD_INCORRECT` (CP/SY/NW change via versioning, no retro edit), `PROCESS_LOSS_EXPLAINED` (reason code), `ACTUAL_MATERIAL_LOSS_CONFIRMED` (investigation proves physical loss — damage, spillage, missing material; requires evidence, independent approval and a stock adjustment with loss reason code; D-024), `PHYSICAL_DISCREPANCY_CONFIRMED` (requires approved stock count + adjustment). Indicators must be FINAL (BR-REC-04).

## 8. Stock Count
`Planned → SnapshotTaken → Counting → Counted → (Recount) → VarianceReview → Approved → Posted → Closed`. Snapshot freezes book quantity per location/lot at cut-off; later movements tracked as deltas. Counter ≠ approver. Posted adjustments: `location ±d ↔ V_ADJUSTMENT`.

## 9. Stock Adjustment / Reversal / Correction Request
```mermaid
stateDiagram-v2
  [*] --> Draft
  Draft --> Submitted: maker submits (reason, evidence, impact preview)
  Submitted --> Approved: checker ≠ maker (step-up auth)
  Submitted --> Rejected
  Approved --> Posted: system posts in open period
  Rejected --> [*]
  Posted --> [*]
```
Approval expiry: approved but unposted requests expire per tenant policy and must be resubmitted.

## 10. Inventory Period
`Open → Closing → Closed → (Reopened → Closing)`. `Closing` blocks new postings with effective date in period except by inventory controller; `Closed` blocks all; reopen per BR-PER-03.

## 11. Import Job (cross-cutting)
`Uploaded → Validating → Validated(with errors|clean) → AwaitingApproval → Committing → Committed | PartiallyCommitted | Failed`. Commit chunks are idempotent by `(job_id, row_key)`; retry never duplicates postings (doc 14 #15).

## 12. Sales Order line and Delivery Schedule Line (D-034, BR-DEM-05..11)
```mermaid
stateDiagram-v2
  [*] --> Draft
  Draft --> Firm: SO confirmed / schedule accepted (counts as firm demand)
  Firm --> PartiallyFulfilled: posted shipment, 0 < delivered < required
  PartiallyFulfilled --> Fulfilled: delivered ≥ required
  Firm --> Fulfilled: posted shipment, delivered ≥ required
  PartiallyFulfilled --> Firm: shipment reversal brings delivered to 0
  Fulfilled --> PartiallyFulfilled: shipment reversal
  Draft --> Cancelled
  Firm --> Cancelled: cancel (no delivered qty; allocations released)
  Firm --> Superseded: revision n+1 replaces line
  PartiallyFulfilled --> Superseded: revision n+1 (delivered stays here; only outstanding re-allocated)
  Superseded --> [*]
  Cancelled --> [*]
  Fulfilled --> [*]
```
| Transition | Guard | Effect |
|---|---|---|
| Draft → Firm | SO line mapped (BR-DEM-05); qty > 0; UOM = SO line UOM | enters firm demand (BR-DEM-07), consumes forecast (BR-DEM-08) |
| → PartiallyFulfilled / Fulfilled | posted shipment line referencing this schedule line (BR-DEM-09) | outstanding recomputed (BR-DEM-10); allocation consumed by shipment |
| → Superseded | revision posted with unambiguous or user-confirmed mapping (BR-DEM-11, D-038); or a partly delivered line is lowered to its delivered quantity: no successor, nothing left to re-allocate (D-171) | outstanding counts zero; posted shipments keep this line as reference; outstanding re-allocated via `schedule_reallocations`; ambiguous mapping → `REVISION_MAPPING_AMBIGUOUS` exception, line stays active until resolved; pegged WO/MPS/allocation → PPIC notification |
| → Cancelled | delivered = 0 | allocations released; pegged records notified |
**Sales Order header (D-108, M4):** `DRAFT → CONFIRMED` (PPC, `demand.sales_order.post`; schedule lines Draft → Firm) or `DRAFT → CANCELLED` (reason; lines and schedule lines Cancelled, customer PO lines freed). A confirmed order only gains lines / schedule lines (born Firm) or cancels a Firm schedule line without allocation or delivery (reason); a line whose schedule lines are all cancelled is cancelled. Firm lines are never edited (BR-DEM-16); revision (Superseded) is M5.
SO **line** status is derived: `OPEN` (any Firm/PartiallyFulfilled), `FULFILLED` (all active lines Fulfilled), `CANCELLED` (all Cancelled), `CLOSED` (manual short-close with reason and approval, outstanding written off as demand only — no inventory effect).

## Concurrency notes (all machines)
- Commands carry `If-Match` (document version) and `Idempotency-Key`.
- Transitions that post ledger legs lock balance rows in key order (BR-INV-05).
- Stale offline PWA drafts are revalidated on submit; conflict returns `409` with server state; UI shows conflict view (doc 14 #16).
