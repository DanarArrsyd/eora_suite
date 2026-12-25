# 38 — SPK per Line (daily production dispatch) — scope for approval

**Status:** DECIDED decisions S-1..S-8 (owner 2026-11-19, D-138) and G-1..G-5 (owner 2026-11-20, D-139, §12); slice 1 implemented (owner go 2026-11-19: "SPK slice 1 dulu"); slice 2 (Generate SPK, §12) approved 2026-11-20 and implemented (backend, Generate SPK on PPIC → SPK Line → New SPK); slice 3 (execution link, §13) implemented on the owner's go 2026-12-07 ("SPK slice 3"); automatic close S-6 implemented 2026-12-07 (§14, owner: closed by the system); slice 4 Excel part implemented 2026-12-07 (§15, owner: "Excel SPK"); its PDF implemented 2026-12-08 after O-010 was decided (D-150, §16). Asked by the owner after trying the Production module: when a planner makes an SPK/WO, production should see it in its own menu, shaped like `docs/MASTER_SPK_HOURS_PROD.xlsx` (SPK LINE A / B / C…), editable by the planner and released to production.

**Owner-aware (D-141, doc 39 slice 2):** Generate SPK takes the owner-aware Daily Recovery result; every generated WO carries the production customer of the plan line it covers, and an SPK row never mixes owners (BR-OWN-03, BR-OWN-05).

**Basis:** D-109 (WO release), D-130 (Standard Good Output = good pcs per running hour), D-134 (Daily Recovery), D-135 (material owner), D-136 (UI English, guides Indonesian), D-049 (numbering), ADR-0014 (idempotency), doc 16 (state machines), doc 18 (RBAC), doc 22 (frontend gates).

## 1. What exists today

- A **work order** (WO) says *what* to make: item, quantity, due date, BOM and routing snapshot. It is released by a second person (D-109). Daily Recovery "Create draft work order (SPK)" also makes a WO.
- Production sees a WO only (a) in the **Released work order** picker when opening a **Production Run**, and (b) read-only under **PPIC → Work Orders**. The Production module has *Production Runs* and *Production Postings*; there is no daily line schedule.
- Master data already holds what an SPK needs: **work centers** (a line), **machines** under a work center (A1 AIDA 150T…), **routing operations** with process type, work center, setup minutes and standard good output per hour (SPH), work center **available hours per shift**, plant **shifts**.

## 2. What the Excel SPK is

Sheets `LINE A / B / P SPK PRINT` (plus `SPK WELDING PRINT`, `SPK REPAIR PRINT`, `LINE spot`) are a **daily dispatch list per line**, not a work order:

| Part | Excel | EORA source |
|---|---|---|
| Header | date, line (`LINE A`, "200 s/d 80 ton"), SPK number (`2/STP/I/26`) | plant calendar date, work center, numbering |
| Line | ID part, part name, part no, process no (`2/5`), process, machine ID / name, SPH, qty SPK, material qty, priority | WO + routing operation + machine; SPH from the routing (D-130) |
| Time | cycle = 3600 / SPH; dandori (setting dies) 10; QC sample 5; need time | routing setup minutes; QC sample minutes (new); calculated |
| Load per machine | columns A1–A4: hours used; capacity 7 h / shift, 14 h / 2 shifts; balance | work center hours per shift × shifts |
| Actuals (filled by production) | act qty, actual time, plan / act OT, SPH actual, problem code | production postings and runs (never typed twice) |
| Footer | operators per shift; signatures Dibuat (Admin), Diterima (Produksi), Diketahui (HRD) | print layout; manpower is a later slice |
| Related sheets | FORM CARRY OVER, FORM SISA SPK | remaining quantity computed from postings |

**Formula to confirm with PPIC.** Machine hours in the Excel are `qty × cycle / 3600 + (dandori + QC) / 100`. If dandori and QC sample are minutes, the divisor should be 60: 10 + 5 minutes is 0.25 h, not 0.15 h, so today's sheet understates machine load. EORA will use minutes / 60 unless PPIC says the inputs are in another unit.

## 3. Concept

**SPK Line is its own document; it never replaces or duplicates a WO.**

- WO = what to make (demand, quantity, due date, materials). Unchanged.
- **SPK Line** = when and on which machine: one document per **line (work center) per production date** (per shift: see decision S-2), with lines that each point to a **released WO and one of its routing operations**, a **machine** of that line, a **planned quantity**, a **priority** and a **shift**.
- The SPK holds no stock and posts nothing. Stock still moves only through issue / production posting (single ledger). Quantities on the SPK are plans; actuals are read from postings.

### Flow

1. **Planner (PPC)** opens **PPIC → SPK Line**, chooses plant, line and date. *New SPK* starts empty or **from Daily Recovery** (its saved shift plans for that date become proposed lines) or **from the previous SPK's remaining quantities** (carry-over).
2. Planner adds or edits lines: WO (released or in production only), operation, machine of the line, planned qty, priority, shift, note. The screen calculates hours per line and **load per machine against capacity**, and flags overload and machines without SPH.
3. Planner **releases** the SPK to production (S-3). Production gets an inbox notice with a deep link.
4. **Production (PRL)** opens **Production → SPK Line**: today's SPKs of its lines, in priority order. From an SPK line, **Start run** opens a Production Run with the WO, work center and machine filled in, and the run remembers the SPK line.
5. Production posts output and consumption as today. The SPK shows **plan vs actual** per line: good, NG, scrap, run hours (from postings and the run), remaining.
6. At day end the SPK closes; lines with remaining quantity are offered to the next day's SPK (carry-over). Nothing is moved automatically.
7. The SPK prints as PDF in the Excel layout with signature boxes (Dibuat / Diterima / Diketahui).

### States (doc 16 style)

`DRAFT` → `RELEASED` → `CLOSED`, and `DRAFT` → `CANCELLED`.

- Editing a **released** SPK creates a **new revision** (old revision kept, read-only); production is notified and sees what changed (S-4). A line with a production run keeps its WO and operation; only quantity, priority, shift and note can change, and quantity can never go below what is already posted.
- An SPK closes by the planner, or automatically after its last shift ends plus a grace period (S-6).

### Calculation (per SPK line)

- `run hours = planned qty / SPH` (SPH = routing standard good output per hour, D-130; an operation with cycle seconds instead uses `qty × cycle / 3600`).
- `setup hours = setup minutes / 60` (routing), once per line unless the previous line on the same machine runs the same die (later refinement).
- `QC sample hours = QC sample minutes / 60` (new plant default, 5 minutes, editable per line).
- `machine load = Σ line hours` per machine and shift; `capacity = work center available hours per shift` (7 h default in the Excel); `balance = capacity − load`. Each shift is held to one shift of hours (lines without a shift share one bucket); a machine is overloaded when any shift is. Overload is a warning, not a block.
- An operation without SPH shows **Not calculable** (never zero).

## 4. Data model

- `spk_headers` (tenant, plant, `spk_no`, work center, production date, shift or null, revision, status, source `MANUAL | DAILY_RECOVERY | CARRY_OVER`, note, released by/at, closed by/at, audit stamps, version). One open SPK per plant + work center + date (+ shift) + revision chain.
- `spk_lines` (tenant, header, line no, work order, routing operation, machine, shift, planned qty, priority, setup minutes, QC sample minutes, note). The WO must be `RELEASED` or `IN_PROGRESS` and of the same plant; the operation must belong to the WO's routing snapshot; the machine must belong to the line.
- `production_runs.spk_line_id` (nullable) links a run started from an SPK line.
- Forced RLS on tenant, plant scope through permissions, database guards for the rules above, append-only revisions.
- Numbering (S-5, owner 2026-11-19): `SPK-{companyCode}-{DDMMYY}-{sequence}`, e.g. `SPK-STP-191126-0001`. The date is the **release** date in the plant calendar; the sequence is 4 digits, counted per tenant + company + day (atomic daily counter, like the D-135 lot numbers; no gapless promise, D-049). The company code comes from the company master, never hardcoded. A draft has no number yet (shown as *Draft*); a revision keeps its number and adds the revision (`SPK-STP-191126-0001 rev 2`).

## 5. Permissions (doc 18)

| Permission | PPC | PRL | CSA | SUP | AUD |
|---|---|---|---|---|---|
| `production.spk.view` | ✓ | ✓ | ✓ | ✓ | ✓ |
| `production.spk.create` (draft, edit, revise) | ✓ | | | ✓ | |
| `production.spk.release` | ✓ (S-3) | | ✓ | ✓ | |
| `production.spk.close` | ✓ | | | ✓ | |

Starting a run from an SPK line still needs `production.run.create` (PRL).

## 6. API (sketch, doc 24 style)

- `GET /api/v1/query/production.spk` (list: plant, line, date range, status, search) and `GET /api/v1/production/spk/{id}` (header, lines, load per machine, plan vs actual).
- `POST /production/spk` (draft; optional `fromDailyRecovery` / `fromSpk` for carry-over), `PUT /production/spk/{id}/lines` (If-Match), `POST /production/spk/{id}/actions/release|revise|close|cancel` (If-Match, idempotent).
- `POST /production/runs` accepts optional `spkLineId` and fills WO, work center and machine from it.
- `GET /production/spk/{id}/print` (PDF, after O-010 branding; Excel export via the export jobs).

## 7. Screens

- **PPIC → SPK Line** (planner): list by date and line with status; editor with lines table (WO, part, process, machine, qty, priority, shift, hours) and a **machine load** panel (bar per machine: load vs capacity, balance); actions Save, Release, Revise, Close, Print.
- **Production → SPK Line** (production): today's released SPKs of the user's lines; each line shows plan, posted good / NG, remaining, and **Start run**. Phone layout: one card per line, Start run as the primary action.
- Shared list pattern, Views, formats and English labels (D-136, D-137); guides PPC and PRL in Indonesian.

## 8. Decisions (D-138)

| ID | Question | Decision (owner 2026-11-19: defaults accepted, S-5 and S-8 as stated) |
|---|---|---|
| S-1 | Is LINE A / B / C / D / P a **work center**, with its presses as machines? | Yes. Lines missing in master data are added by the Supervisor. |
| S-2 | One SPK per **line per day** or per **line per shift**? | Per line per day, each line row carries its shift (Excel style). |
| S-3 | Who releases an SPK? | The planner alone (it moves no stock; the WO itself was already released by a second person). |
| S-4 | Edit after release? | Yes, as a new revision with a reason; production notified; posted quantities protected. |
| S-5 | SPK number format? | **DECIDED (owner 2026-11-19):** `SPK-{companyCode}-{DDMMYY of release}-{0001}`, e.g. `SPK-STP-191126-0001`; daily sequence per company; number given at release. |
| S-6 | When does an SPK close? | Planner closes; otherwise automatically 24 h after its date. |
| S-7 | Excel dandori / QC divisor 100 vs 60? | 60 (minutes), confirmed with PPIC. |
| S-8 | Manpower per shift, plan OT, SPK Welding / Repair / Spot? | **DECIDED (owner 2026-11-19): deferred** to a later slice (manpower and OT need HR rules). |

## 9. Slices

1. **SPK document + planner screen + production menu (read):** tables, guards, numbering, RLS, draft/release/revise/close, load per machine, Production → SPK Line read view, inbox notice. *(PR #97)*
2. **Generate SPK (§12, D-139):** *Generate SPK* for a date from the Daily Recovery shortfall + safety stock, work orders found or created, operations spread over preferred then alternative machines and shifts, OT proposal per machine, release of the SPK releases its generated work orders.
3. **Execution link (§13):** Start run from an SPK line, plan vs actual from postings, carry-over to the next day.
4. **Print and export:** Excel export of one SPK in the SPK LINE form (§15, done); PDF in the same layout with the company logo (§16, done, D-150).
5. **Later:** manpower per shift, OT approval and actual OT, SPK Welding / Repair / Spot.

## 10. Acceptance (slice 1–2)

1. An SPK accepts only released / in-production WOs of its plant, operations of their routing snapshot and machines of its line — also through direct SQL as the runtime role.
2. Hours: 800 pcs at SPH 350 with 10 min setup and 5 min QC = 2.286 + 0.250 = **2.536 h** on A1; capacity 7 h → balance 4.464 h. An operation without SPH shows *Not calculable*.
3. Release notifies production; a released SPK appears under Production → SPK Line for PRL of that plant only (tenant + plant isolation).
4. Revision keeps the old revision read-only; a line's quantity never goes below its posted good + NG.
5. Start run from an SPK line opens the run with WO, work center and machine; postings update plan vs actual; nothing posts stock outside the existing ledger.
6. Carry-over proposes remaining = planned − posted (good + NG + scrap per policy), never negative, never moved without the planner.
7. Idempotency and If-Match on every action; e2e + axe at 1920 / 1440 / 1024 / 768 / 390 / 375 px; guides PPC and PRL updated.

## 11. Out of scope

A full optimising scheduler (APS: sequence by die family, minimum-cost search) beyond the rules of §12, machine-level capacity calendars and breakdowns, die change optimisation, manpower assignment, payroll / OT approval, and any change to WO release rules or stock posting.

## 12. Generate SPK (slice 2) — D-139

**Why.** The owner asked (2026-11-20) why a planner keeps both a WO and an SPK. Both stay in the data — the WO carries materials, issue, postings, genealogy and close; the SPK carries the day, line, machine and shift — but **the planner works in one screen, SPK Line**, and production sees only SPKs. Work orders become a secondary menu (approval, close, audit). Daily Recovery's *Create draft work order (SPK)* is renamed *Generate SPK*.

### Flow

1. Planner (or Supervisor) opens **PPIC → SPK Line → Generate SPK**, picks plant and production date.
2. **Need per item** = the Daily Recovery shortfall of that date (demand of the day − firm available finished and semi-finished stock) **+ the item's safety stock** from Plan Parameters (G-1). Never netted against Projected or Pending QC (D-043).
3. **Work order per item:** an open WO of the item (released / in production, then draft) with remaining quantity is used; the rest gets a **new WO** with reason `SPK` (G-2).
4. **Operations:** every routing operation of the WO is planned **on the same day** (G-3); a later operation never plans more than the earlier one's planned output plus the firm semi-finished stock of its input, and sits after it in the shift order.
5. **Machine and shift** per operation, in **due-date order** (earliest first), then priority (G-4):
   - the **preferred machine** of the routing operation, first shift with room;
   - when that shift is full, its other shifts, then the operation's **alternative machines** (`routing_operation_machines`) in their order;
   - two needs of the **same item and operation on the same machine and day** become one line with one setup.
6. **Over capacity:** what still does not fit stays on the preferred machine and is shown as **Proposed OT: machine, shift, hours, WO and customer** (G-5). Nothing is hidden or dropped.
7. One **draft SPK per line** is created or added to (an existing draft is never overwritten without the planner's confirmation). The planner edits anything — part, qty, machine, shift, priority, note, delete or add lines — before release.
8. The work orders the generate creates are **released at Generate by the generating planner** (G-2, G-6) so their operations can be planned; manual work orders keep their second-person release (D-109). Each SPK is then released to production by the planner as in slice 1.

### Decisions (owner 2026-11-20; G-6..G-9 "Ya, pakai default")

| ID | Question | Decision |
|---|---|---|
| G-1 | Kanban buffer source | **Safety stock** of Plan Parameters (no new field). |
| G-2 | Who releases the generated WOs | **The planner, by releasing the SPK** — an exception to D-109 for WOs created by Generate SPK only (reason `SPK`), audited per WO; manual WOs unchanged. Supervisor (SUP) holds every permission (D-126) and can generate and release too. |
| G-3 | Same-day operations | **Allowed**: operation 20 may run on the same day as operation 10, after it, within its output. |
| G-4 | Machine order | **Due date first**, then priority; same item + operation on the same machine and day merged into one line with one setup. |
| G-5 | OT | **The system proposes OT** per machine and shift for the hours over capacity, for the customer need it serves. More than 4 h a day is allowed. An optional plant limit of OT hours per machine per day (empty = no limit); proposals beyond it are flagged, not blocked. Manpower and OT approval stay deferred (S-8). |
| G-6 | When a generated WO is released (a draft WO has no routing snapshot to point SPK lines at) | **At Generate**, by the generating planner: the WO is created with reason `SPK`, recorded in `spk_generated_orders` and released at once with the usual snapshot. A generated WO that no SPK plans any more (line removed, draft cancelled) is cancelled automatically while nothing was issued or run for it. |
| G-7 | Items | **Finished goods** (Daily Recovery's scope) first; generated semi-finished work orders follow later. |
| G-8 | Need formula | The Daily Recovery quantity (min / batch as Daily Recovery rounds it; without a batch the shortfall rounded up), with its buffer = **the larger of the Daily Recovery buffer and the safety stock**, never both. A saved Daily Recovery shift plan without a WO counts as the planner's quantity and is linked to the generated WO. |
| G-9 | Material short | Generate plans up to what the material allows; the rest is listed as **Material short** and gets no line. |

### Acceptance (slice 2)

1. A shortfall of 2 800 pcs for tomorrow + safety stock 200 on an item whose preferred machine A1 runs 350 pcs/h with 7 h per shift plans 3 000 pcs = 8.571 h + setup and QC: A1 shift 1 up to 7 h, the rest on A1 shift 2 or on alternative A2; hours that fit nowhere are proposed as OT, never planned above capacity silently.
2. Re-running Generate for the same date adds only needs not yet planned (idempotent per item and date), never double-counts a WO already on an SPK (D-034).
3. The planner's edits after generate are kept; a generated WO the planner removes from every SPK is cancelled while nothing was issued or run; a manual WO is never released or cancelled by Generate.
4. RLS, plant scope and every rule also through direct SQL as the runtime role; audit per generated and per released WO.

## 13. Execution link (slice 3) — implemented 2026-12-07

**What it does.** Production starts a run from a line of a released SPK; the run takes the line's work order, the SPK's line and the line's machine, and remembers the line (`production_runs.spk_line_id`). What its postings make is the line's actual; the SPK still posts nothing (single ledger). A closed SPK's remaining is carried to a draft SPK of the same line on a later day by the planner.

**Data.** `spk_lines.line_key` keeps one planned line through its revisions (a revision copies it; a draft save sends it back as `lineKey`), so actuals posted on revision 1 still count on revision 2. `spk_lines.carried_from_key` names the line of the closed SPK a carried line came from. Database guards (also for SQL as the runtime role): a run starts only from a line of a released SPK and runs exactly its work order, line and machine; a line key continues only a line of the SPK it revises; a started line keeps its work order, operation, machine, setup and QC sample minutes and never plans below its posted good + NG; a revision is released only with every started line whose work order still runs and whose machine is still on the line, each still as production started it (a run may start on the released SPK after the revision was saved); a carried line comes from a closed SPK of the same line on an earlier day, and a source line is carried once.

**API.** `POST /production/runs` takes `spkLineId` (instead of work order / work center / machine). `GET /production/spk/{id}` returns per line `lineKey`, `carriedFromSpk` and `progress` (good, NG rework, NG reject, scrap kg, made = good + NG, remaining, runs, open run). `PUT /production/spk/{id}` takes `lines.*.lineKey`. `POST /production/spk/{id}/actions/carry-over` (If-Match, `productionDate`) — an action on the closed SPK instead of `POST /production/spk` with `fromSpk` (§6 sketch): the source is what is locked and checked.

**Rules chosen for this slice (implementation of §3 / §10; owner to confirm in UAT).**

| ID | Rule | Why |
|---|---|---|
| X-1 | Remaining = planned − (good + NG rework + NG reject), never below 0; scrap is not subtracted. | Scrap is weighed in KG on a scrap item, never pieces of the part; §10 #4 already counts good + NG. |
| X-2 | Actuals count only runs started from the line (by line key). A paired WO (D-164 R-8, amended 2026-12-19) is one line with two outputs: Good/NG per part, planned and made are shown per part, and the line's progress and remaining follow the part with more good + NG pieces, never the sum. | A run opened without an SPK line belongs to no line; no guessing. One stroke makes both parts, so adding them would count it twice. |
| X-3 | Carry over only from a **closed** SPK, to the same line, a later day (≥ today); refused while a run started from a carried line is open; each line carried once; lines whose WO no longer runs or whose machine left the line are listed, not carried. | What is left is known only once the day is closed and its runs are closed; prevents double planning. |
| X-4 | Carry over adds to that day's draft SPK, or creates one; a day with only a released SPK is refused — revise it first. | A released plan changes only through a revision (S-4). |
| X-5 | A started line's work order, operation, machine, setup and QC sample minutes are fixed; its quantity, priority, shift and note may change. | §3 States. |
| X-6 | A line has one open run at a time, counted by line key (D-172, 2026-12-24); the API answers `409` with the open run's number and the database repeats it. | Two runs on one line split its actuals, and the second is usually a double press. |

**Not in this slice.** Automatic close 24 h after the SPK's date (S-6) — done as its own slice, §14; actual run hours (runs have open/close times, not machine time); print/PDF and Excel export (slice 4, O-010).

**Tests.** `SpkExecutionTest` (start run, plan vs actual, revisions and SQL guards, carry-over), `SpkTest`, `SpkGenerateTest`; e2e `spk-line.spec.ts` (Start run, Open run, made / remaining, carry-over page, axe). UAT: `docs/uat/M5-UAT.md` → *SPK per Line — execution link*.

## 14. Automatic close (S-6) — implemented 2026-12-07

Owner 2026-12-07: an SPK left released is closed **by the system** (not a reminder).

- `eora:spk:auto-close` runs hourly (scheduler). In every tenant it closes each RELEASED SPK whose plant's current production date (business calendar, day start and shifts included) is two or more days after the SPK's date — its day is over by at least 24 h.
- The system actor (`TenantContext::SYSTEM_ACTOR`, set only by the server's signed context) is recorded as `closed_by`; the close is audited as `spk.auto_closed`. The SPK page shows *Closed … automatically, 24 h after the production day*; `production.spk` returns `closedAt`, `closedByName`, `closedAutomatically`.
- Database guard (migration `2026_12_08_006200`, patching `eora_guard_spk_header` in place): without `production.spk.close` only the system actor may close, only a RELEASED SPK, only when its production date is at least two days before the plant's current production date (`eora_plant_production_date`: business calendar in force, its time zone and production-day start, as `BusinessCalendar` resolves it), so never today's or yesterday's plan; the job applies the same bound. A plant without a business calendar is never auto-closed.
- An auto-closed SPK carries over as any closed one. A draft revision of it stays a draft and can no longer be released; the planner cancels it.
- Tests: `SpkAutoCloseTest`. UAT: `docs/uat/M5-UAT.md` → *SPK per Line — execution link* step 5.

## 15. Excel SPK (slice 4, Excel part) — implemented 2026-12-07

- `GET /production/spk/{id}/export` returns one SPK as an `.xlsx` sheet shaped like the factory's SPK LINE form. It is a synchronous download: one document, at most 999 lines, so no export job. It uses the same reader and plant scope as `GET /production/spk/{id}` (404 outside them).
- The sheet:
  - Header: company, production date, line, SPK number and revision, status, released at / by, reference, hours per shift.
  - One row per line (two for a line that makes RH and LH, each with its own planned and made; hours and remaining stand on the first): priority, part, work order, op n/m, process, machine, shift, SPH, planned, unit, setup / QC minutes, hours, made (good + NG), good, NG, remaining, note (carried-over origin included). Blank *Actual time* and *Remark* columns are left for hand writing.
  - Machine load per machine and shift (planned, capacity, balance, overloaded).
  - Signature boxes: Prepared by (PPIC), Received by (Production), Acknowledged by (HR). The footer names who exported it and when, in the plant's time zone.
- Text is escaped so nothing starts a formula, and numbers are typed. No logo or watermark until O-010.
- Web: **Download Excel** on the SPK page (PPIC and Production). It is disabled while the planner has unsaved edits.
- Tests: `SpkExecutionTest` (export content, made / remaining, tenant isolation) and e2e `spk-line.spec.ts` (download).

## 16. SPK PDF and company logo (slice 4, PDF part) — implemented 2026-12-08 (D-150)

- **Company logo** (Administration → Organization → Company, `master.org.create`):
  - `PUT /core/companies/{id}/logo` (multipart `logo`, If-Match) takes a PNG or JPEG of at most 2 MB, judged by its content.
  - The server decodes the image, trims the corner-coloured margin, scales it to at most 900 × 300 px and writes a new PNG (no metadata). It is stored as `companies.logo_png` (bytea ≤ 512 KB, with `logo_updated_at`).
  - `DELETE` removes it. `GET` serves it to readers whose scope covers the company (404 otherwise, and in another tenant).
  - Audit rows record the change and the image size, never the bytes. The list returns `hasLogo` and `logoUpdatedAt`.
- **SPK PDF** (`GET /production/spk/{id}/pdf`; same reader and scope as the page): A4 landscape, rendered with dompdf (no remote resources, PHP and JavaScript off, font subsetting).
  - **Layout = the plant's Excel form** *SURAT PERINTAH KERJA PRODUKSI STAMPING* (owner 2026-12-08), one PDF per line (Line A, B, C, P each list only their own machines). English labels, Helvetica (Arial metrics, built into the PDF reader), no text wraps. **One font size for the whole grid** (owner 2026-12-21): each column is as wide as its longest text and the grid prints at the largest size that fits (7.2 pt for a usual SPK); when a row is too long for that, the whole grid gets smaller, and below 5.2 pt only names and processes may end in "…", never codes, part numbers or quantities. Page margins 5 / 4 / 9 / 4 mm.
  - **A line that makes two parts (RH/LH, D-164 R-8) prints as two rows**, one per part with its own ID, name, part number, quantity and actual quantity; what the strokes share (operation, machine, SPH, material, changeover, hours) is one cell across both, so machine time is never read twice. The two rows stay on one page.
  - **Header:** the company logo (or its name), the form box *PRODUCTION WORK ORDER (SPK) — STAMPING* with day / date and SPK number + reference, and the line in a yellow box; status and released at / by on the right.
  - **Grid:** CONV PCS (pcs per sheet `N/sht` from SHEET_V1, or per stroke `N/stk` from COIL_V1), ID PART, PART NAME, PART NO (customer item, production customer first), OP, PROCESS, machine, SPH, QTY SPK, MAT'L (material requirement: the work order's material quantity × line qty ÷ WO qty, by the routing operation's BOM map, else on the first operation), blank *actual qty*, *plan OT* and *SPH act* columns for the floor, die set and QC sampling minutes, one column per active machine of the line (a line with more than 16 machines shows only the machines with work on the SPK; if those are still more than 16, or their codes are so long that the grid would print below 5 pt, the grid shows one TIME (h) column beside the machine code, and the capacity table and chart repeat in blocks of 12 machines, so every code stays readable) with the S-7 hours rounded up (like the form's *Round*), and a *USED CAPACITY (h)* row. *Priority*, *act time*, *act OT*, *cycle*, *need (h)* and *problem* are left out of the PDF so the columns breathe (owner 2026-12-08); the SPK page and the Excel keep the priority and the exact hours.
  - **Bottom:** note; machine table (capacity, used, balance with negative in red, 1-shift and 2-shift capacity); bar chart of used vs balance with the 1-shift and 2-shift lines; *ABSENT OPERATORS* per shift; signatures *PREPARED BY* (PPIC), *RECEIVED BY* (Production, two boxes), *ACKNOWLEDGED BY* (HR), names left blank.
  - **Watermark:** *DRAFT*, *CANCELLED* or *SUPERSEDED* across the page when the SPK is not the plan in force.
  - **Footer on every page:** *Printed on 8 Dec 2026, 21:30 (Asia/Jakarta) by <user> · Generated by EORA*, plus *Page n of m*.
- The Excel SPK footer carries the same *Printed on …* line.
- **Web:** *Download PDF* next to *Download Excel* on the SPK page (PPIC and Production). *Logo for documents* (upload, replace, remove) on the company page.
- **Tests:**
  - `CompanyLogoTest`: trim and scale; not-an-image, SVG and oversize refused; If-Match; permission; company scope; tenant isolation; audit without bytes.
  - `SpkPdfTest` (unit): printed line, watermark.
  - `SpkExecutionTest`: PDF download, embedded logo, no remote URL, the form's sections, per-line extras for every line, DRAFT watermark, other tenant.
  - e2e `master.spec.ts` (logo, axe) and `spk-line.spec.ts` (PDF download).

## A22: beberapa proses dan lembar utuh (D-173, D-174)

Berlaku untuk WO yang dirilis selama `EORA_PROCESS_STAGES` menyala (bawaan sejak A22 PR-4).

- **Kemajuan baris** menghitung hasil proses baris itu sendiri. Proses yang tidak dihitung ikut baris proses yang melaporkannya, di SPK yang sama; carry-over membawa sisa yang sama untuk keduanya.
- **Generate SPK** merencanakan tiap proses dari yang terakhir ke belakang: kebutuhan proses berikutnya dikurangi sisa di rak. Proses yang rencananya 0 tidak mendapat baris.
- **Lembar utuh:** proses yang memakai sheet dibulatkan ke atas. Bila itu proses terakhir atau satu-satunya, qty WO ikut dibulatkan (800 menjadi 806); bila bahannya kurang, dibulatkan ke bawah.
- Hari berikutnya Generate SPK tidak menambah rencana yang sudah ada di SPK; sisanya dibawa oleh carry-over.
- **Editor SPK** mengisi *Planned qty* dengan yang masih harus dibuat proses itu, dikurangi SPK lain, hasil run tanpa SPK, dan sisa yang ternyata sudah tidak ada. SPK yang sudah ditutup dihitung sebesar hasilnya. Angka yang sudah diketik planner tidak diganti.
- **Hasil Generate** menampilkan yang dibutuhkan, qty WO, jumlah lembar, dan sisa yang dipakai.
- **PDF dan Excel** menulis sisa yang harus diambil dari rak, mis. `200 PCS FORM`, di baris pertama proses yang memakainya. Bila prosesnya dibagi ke beberapa SPK, hanya bagian yang belum tertulis di SPK sebelumnya. Di Excel kolomnya *Material*, paling kanan.
