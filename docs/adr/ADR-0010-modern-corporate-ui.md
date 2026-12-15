# ADR-0010 — Modern Corporate Enterprise Workspace (supersedes ADR-0009)

- **Status:** Accepted direction (D-021); **final mockup approval pending** before production frontend · **Date:** 2026-10-08 · **Supersedes:** ADR-0009

## Context
The owner reviewed the ADR-0009 prototypes (Ledger Ink desktop, Andon Signal floor mode, condensed IBM Plex/Barlow typography, monospace numerals) and rejected them as rigid, dated and terminal-like. The owner requires a modern corporate ERP workspace, one theme, Inter, dual sidebar navigation and a shared design system, using an inventory-ERP screenshot as the structural reference.

## Decision
1. Direction **EORA Modern Corporate Enterprise Workspace**, single theme **Modern Corporate Blue** (owner palette, no dark mode or theme switching).
2. **Inter** as the only UI typeface; tabular numerals; monospace only for technical codes.
3. Desktop shell: **primary icon sidebar + grouped secondary sidebar + topbar** (breadcrumb, permission-aware search, page context, company/plant switcher, notifications, profile). Mobile PWA: bottom navigation with central Scan.
4. Shared design system on shadcn/ui + Radix + Tailwind + TanStack Table/Query + Lucide; five-layer component architecture.
5. Canonical specifications in `docs/uiux/` (constitution, tokens, navigation, components, page templates); prototypes in `design/mockups/` (01–04).
6. Kept from ADR-0009: `MaterialFlowStrip` as a business visualization (redesigned as UOM-grouped bands), `QuantityWithUom`, `ConversionBadge`, `VarianceIndicator`, exception-first Control Tower, all business-rule protections.
7. Contrast adjustments within the palette: added `--color-border-control #7F8EA3`; muted text limited to disabled/decorative use; badge foregrounds use darker status shades.

## Consequences
+ Familiar ERP ergonomics, consistent modules, smaller learning curve.
+ One theme reduces design/test surface.
− Inter and Lucide are common choices; identity comes from navigation structure, business components and disciplined colour use rather than typography (owner decision, recorded as a skill conflict with frontend-design/antislop guidance).
− Topbar density needs rules at 1280–1440 px (company+plant combined, labels hide < 1680 px).

## Verification
Prototype QA at 1920/1440/1024/768/390/375 px (overflow, keyboard, states) recorded in the delivery report; owner final approval recorded in doc 13 before any `apps/web` work.

## Amendment 1 — UX risk refinement (2026-10-08, D-024..D-026)
**Context:** Owner conditionally approved mockups 01–04 as the design baseline (O-016) and required the identified UX risks to be resolved before any production frontend.

**Decisions (prototype + spec level):**
1. **Responsive topbar priorities** — never hidden: current-page crumb, bell, profile, company/plant access. Search input → icon + command dialog below 1600 px; middle crumbs collapse to "…"; page context and workspace become icons below 1024 px and move into an overflow menu below 768 px. Bell and profile stay at the right end (O-018).
2. **Mobile navigation sheet** — labelled Menu trigger, drill-down sheet (current module menu ⇄ module list), backdrop, Close, Esc, focus trap and return, body scroll lock, `aria-expanded` / `aria-modal`. Desktop dual sidebar is never shown on phones.
3. **Actionable numeric badges only** (D-025) — sources: approvals, QC inspections, variance investigations, assigned tasks, action-required notifications; tenant- and permission-scoped, computed server-side. Supersedes the amber attention dot and record-count pills.
4. **DataTable density presets** *(since D-160: Compact 34 px only, no preference)* — Comfortable 44 px / Compact 34 px rows as a per-user preference in one shared table implementation; grouped quantity columns replace the stacked compound cell; single-line text columns; pinned identity/action columns; row overflow menu with disabled-with-reason items; one pagination component; phone card reflow.
5. **Filter bar** — one form element rendered as segmented bar (≥ 768 px) or bottom sheet (phones); saved views and dependent filters.
6. **Terminology** (D-024) — Material Variance for menus/indicators; Actual Material Loss and Physical Stock Discrepancy kept as proven outcomes.
7. **Accessibility** — token `--color-text-secondary-strong` added; rendered-page audit procedure and results recorded in EORA-COMPONENT-STANDARDS.md §8a.

**Consequences:** + Topbar, tables and navigation hold from 1920 to 375 px without page-level horizontal scroll (verified). − Compact density hides secondary sub-lines (available via tooltip/drawer) *(historical; since D-154 there are no sub-lines in any preset)*. − Screen-reader and real-device testing still outstanding.

**Status:** Accepted as refinement; production frontend still requires explicit owner approval.

## Amendment 2 — Final approval adjustments (2026-10-08, D-027..D-029)
- **Baseline:** prototype v2.1 approved with conditions as the official design baseline (D-027). Production frontend proceeds in phases (D-033, ADR-0011).
- **Global search (D-028)** — supersedes Amendment 1 item 1 ("search icon below 1600 px"):
  | Viewport | Search presentation |
  |---|---|
  | ≥ 1600 px | Full input (placeholder + `Ctrl K` hint) |
  | 1440–1599 px | Compact input |
  | 1200–1439 px | Compact input when the page declares no topbar context; icon when it does (layout density wins) |
  | < 1200 px | Icon → search dialog |
  `Ctrl+K` / `Cmd+K` everywhere. Permission-aware, tenant-scoped, keyboard accessible, debounced, loading/empty/error states.
- **Density (D-029; default superseded by D-154: Compact, no secondary sub-lines; D-160: Compact only):** *(historical text below; current rule: D-160)* default Comfortable for new users; Compact may hide secondary descriptions only — never critical information, quantity/UOM or critical status. Secondary info stays reachable through the detail drawer or row expansion; tooltips are supplementary, never the only path. Supersedes the Amendment 1 note "secondary sub-lines move to tooltip".
