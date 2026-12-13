# 07 — Mobile PWA, Eventing & Notification Center

## PWA
> UI patterns: see `docs/uiux/EORA-PAGE-TEMPLATES.md` §5 (mobile task template, D-021).

Installable over HTTPS with manifest/service worker; role-based home, My Tasks, My Shift, Scan, Transaction Wizard, Approvals, Inbox, Profile/Device. Camera scan with permission and manual fallback. Responsive, accessible, supports degraded connectivity. Offline drafts permitted only for approved non-posted forms; critical stock/quality/delivery posting requires server confirmation and revalidation. Display pending sync/conflict state clearly.

**As built (M7 A11, D-153), online only:** `apps/web/app/manifest.ts` (name EORA Suite, the EORA app icon, standalone, navy), `apps/web/public/sw.js` and `apps/web/public/offline.html`. Each production build registers `/sw.js?v=<build>`. API calls and page navigations always go to the network; a navigation that fails shows the offline page at the same address, which asks the server every five seconds and opens the page again when it answers. A menu already loaded still opens without a connection, with the figures read last; the shell then shows "No connection. Figures on this page may be out of date." That note follows the device's own network; when only the server cannot be reached, requests show their normal error states. Cached: the offline page and `/_next/static` files only. A new build deletes the older cache; Sign out empties it down to the offline page (an expired session does not), and the sign-in page then keeps the build files it uses itself. A development server removes any left-over service worker. Everything else in this section (drafts, scan, push) stays with frontend Phase 5 / R2.

## Reliable event pipeline
Domain transaction commits + transactional outbox → worker → recipient resolution (tenant, plant, role, assignment, permission, preferences) → durable inbox → realtime WebSocket/SSE/poll fallback → optional Web Push. At-least-once with deduplication, retries, dead-letter, idempotent consumers. Do not claim exactly-once delivery.

## Events
Customer PO changed → PPIC; WO released → Production; RM shortage → PPIC/Materials; material issued → Production; output Pending QC → Quality; QC released → FG Warehouse; variance threshold → Supervisor/PPIC; shipment delayed → Delivery; breakdown → Maintenance/PPIC; stock count adjustment approval → approver; export/import job complete → requestor.

## Bell behavior
Persistent unread/action-required badges; filters, mark read, action status, severity, timestamp, deep link to exact authorized record, quiet hours and user preferences. Permission and tenant checked again on click. No sensitive stock/customer content in lock-screen push by default. Push requires user opt-in and supported platform/browser; on compatible iOS configurations, Home Screen installation may be required. Bell inbox remains authoritative when push unsupported.

## Acceptance
No cross-tenant push; duplicate outbox processing yields one logical inbox event; revoked user loses access to deep link; failed push does not lose in-app event; offline draft never displays 'posted' before server acknowledgment.
