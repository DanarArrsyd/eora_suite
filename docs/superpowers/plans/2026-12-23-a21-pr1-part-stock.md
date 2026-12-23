# A21 PR-1 Part Stock Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Find a part by name, ID, customer part number or material anywhere, and see its stock from raw material to FG in one row.

**Architecture:** One SQL helper describes a part (customer part number, material spec from the BOM in force) and is reused by the master lists. A read-only query lists one row per plant and finished part from the ledger. No table, migration or posting changes.

**Tech Stack:** Laravel query definitions (ADR-0008), Next.js `MasterScreen`.

**Spec:** `docs/57-SIMPLE-WORKFLOW-SCOPE.md` §3, §10 criteria 1–3 (D-171).

## Global constraints

- No total is stored; the ledger stays the only source of stock.
- Spec material is the name of the raw material item in the BOM in force.
- A material used by several parts is flagged and never summed. Without an approved BOM the estimate is "—", not 0.
- UI in English and Indonesian; never "WIP".

## Review focus

- A paired RH/LH part has no BOM of its own: its material comes from the main part's BOM.
- Material owned by another customer is not this part's stock.
- A user without demand permission sees stock but no kanban columns.
- A part with two raw materials shows both names and no single quantity.
- `SPCC270C 1.4x250x1219` finds `SPCC270C 1.4 x 250 x 1219 (sheet)`.

### Task 1: Part identity

**Files:** create `apps/api/app/Modules/Core/Queries/PartIdentity.php`; modify `ItemsQuery`, `RoutingsQuery`, `BomVersionsQuery`, `ItemWeightsQuery`, `ConversionProfilesQuery`; test `apps/api/tests/Feature/Planning/PartStockTest.php`.

**Produces:** `PartIdentity::fields(string $item): list<Field>` with keys `partNo`, `customerCodes`, `spec`; `PartIdentity::materials(string $item): string` with columns `item_id`, `per`, `pairs`.

- [ ] Test: search by part number, name and material finds the same item in `core.items`; see it fail; implement; pass.

### Task 2: Part stock query

**Files:** create `apps/api/app/Modules/Planning/ControlTower/PartStockQuery.php` and `PartStockDemandQuery.php`; modify `config/eora.php`, `ExportTest`.

**Produces:** resources `inventory.part_stock` (`inventory.stock.view`) and `inventory.part_stock_demand` (also `demand.sales_order.view`).

- [ ] Test: quantities equal the ledger per stage, kanban today and overdue, shared material, other customer's material, permission, tenant isolation; see it fail; implement; pass.

### Task 3: Screen and master columns

**Files:** create `apps/web/modules/inventory/part-stock.tsx`; modify the inventory registry, texts, navigation, master resources, `editor.tsx` pickers; test `apps/web/e2e/inventory-part-stock.spec.ts`.

- [ ] Test: one row shows the whole part, kanban columns follow the permission, the page has no axe finding; see it fail; implement; pass.

### Task 4: Guides, UAT and handoff

- [ ] Role guides, `docs/uat/M7-UAT.md` §A21, doc 24, HANDOFF; full backend suite, web checks, independent review.
