# A21 PR-2 Daily Menus Implementation Plan

**Goal:** a signed-in user sees the daily menus first and every other working page under *Lanjutan* (Advanced), with the same addresses and permissions.

**Architecture:** `NAV_MODULES` stays the single source for pages, routes and permissions. An item names its daily menu with `daily`; `menuSections()` arranges the live items into the sections of the sidebar (Daily Work, Advanced, Master Data, Administration). Frontend only: no API, permission or data change.

**Spec:** `docs/57-SIMPLE-WORKFLOW-SCOPE.md` §2, §7 (R-5, R-6, R-11), §9, §10 (9, 10).

## Global constraints

- A menu moves to Advanced only when its replacement exists (§9). Until PR-3 to PR-6 the pages below stay in their daily menu.
- A menu shows by permission as before (D-126); nothing is deleted; addresses stay.
- Advanced groups are closed at first (R-6), except the group of the page that is open.
- Texts in EN and ID (D-161). One navigation config; pages never declare menus.

| Daily menu | Pages now | Later |
|---|---|---|
| Part Stock / Stok Part | Part Stock | |
| Kanban | Sales Orders | Kanban (PR-3) |
| SPK | SPK Line (PPIC) | |
| Incoming Material / Material Masuk | Inbound Schedule, RM Receipts, Incoming Release | one screen (PR-5) |
| Production / Produksi | SPK Line (Production), Material Issue, Production Runs, Production Postings | one screen (PR-5) |
| QC | Pending QC Queue, Dispositions, FG Receipt | FG Receipt to Advanced (PR-6) |
| Repair | Rework Orders | |
| Ship / Kirim | Allocation & Pick, Shipments | one screen (PR-4) |

Every other live page outside Master Data and Administration goes to Advanced, grouped by its module. Daily Recovery and Work Orders are replaced by Generate SPK; Stock Overview and Material at Production by Part Stock for daily use.

## Review focus

1. A role without daily menus (auditor, tenant admin) lands on its first section, never on an empty page.
2. An old module address (`/inventory`, a bookmark or a breadcrumb) still lists that module's pages for the user.
3. A page the user may read but that is not their menu shows its own breadcrumb and the user's first section.
4. The same group name in two sections (Production) opens and closes on its own.
5. SPK Line is in two daily menus: the search shows both, each with its own address.

## Tasks

- [x] 1. `packages/features/src/navigation`: `daily` in the config, `sections.ts` (`menuSections`, `matchMenu`), labels, `selectors.test.ts` / `sections.test.ts` / `labels.test.ts`.
- [x] 2. Shell: `use-navigation.ts`, `sidebars.tsx`, search index, `shell.test.tsx`.
- [x] 3. Web: `/daily` and `/advanced` overview pages, home and not-found links, e2e.
- [x] 4. Docs: navigation architecture, role guides, UAT §A21, docs 51, 57, HANDOFF.

**Rollback:** revert the PR; no data or address changed.
