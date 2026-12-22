import type { Page, Route } from '@playwright/test';

/*
 * Synthetic answers of the live Control Tower endpoints (M5 step 10, D-146) for the frontend suite, which runs without
 * the API: GET /query/ct.{weekly_demand,delivery_risk,fg_availability,wo_progress} and GET /planning/control-tower/overview.
 * Values follow the API's shape (numbers as numbers, codes plus names); a list honours the boolean filters its status
 * tabs send, so a tab shows the rows the server would.
 */

const IDS = { item: '00000000-0000-7000-8000-0000000000d1', customer: '00000000-0000-7000-8000-0000000000e1', plant: '00000000-0000-7000-8000-0000000000b1' };
const base = { plantId: IDS.plant, plant: 'P1', itemId: IDS.item, part: 'BRK-100', partName: 'Bracket' };

export const CT_WEEKLY = [
  {
    id: 'w-50',
    bucket: '2026-W50',
    bucketStart: '2026-12-07',
    customerId: IDS.customer,
    customer: 'OEM-A',
    customerName: 'Customer OEM-A',
    customerPart: 'A-100',
    ...base,
    firmRequired: 100,
    firmOutstanding: 100,
    forecast: 150,
    netForecast: 50,
    outstandingDemand: 150,
    matchStatus: 'MATCHED',
  },
  {
    id: 'w-52',
    bucket: '2026-W52',
    bucketStart: '2026-12-21',
    customerId: IDS.customer,
    customer: 'OEM-A',
    customerName: 'Customer OEM-A',
    customerPart: 'A-100',
    ...base,
    firmRequired: 0,
    firmOutstanding: 0,
    forecast: 300,
    netForecast: 300,
    outstandingDemand: 300,
    matchStatus: 'FORECAST_ONLY',
  },
];

export const CT_RISK = [
  {
    id: 'r-1',
    scheduleRef: 'SO-P1-2026-0001 1/1',
    revision: 1,
    dueDate: '2026-12-08',
    customerId: IDS.customer,
    customer: 'OEM-A',
    customerName: 'Customer OEM-A',
    ...base,
    soNo: 'SO-P1-2026-0001',
    soLine: 1,
    outstanding: 100,
    fgAvailable: 180,
    qcReleased: 0,
    pendingQc: 40,
    plannedOutput: 0,
    earlierDemand: 0,
    projected: 180,
    gap: 0,
    atRisk: false,
    dueWithin7: true,
    reasons: [],
  },
  {
    id: 'r-2',
    scheduleRef: 'SO-P1-2026-0002 1/1',
    revision: 1,
    dueDate: '2026-12-10',
    customerId: IDS.customer,
    customer: 'OEM-A',
    customerName: 'Customer OEM-A',
    ...base,
    soNo: 'SO-P1-2026-0002',
    soLine: 1,
    outstanding: 500,
    fgAvailable: 180,
    qcReleased: 0,
    pendingQc: 40,
    plannedOutput: 0,
    earlierDemand: 100,
    projected: 80,
    gap: 420,
    atRisk: true,
    dueWithin7: true,
    reasons: ['MATERIAL_SHORT', 'QC_BACKLOG'],
  },
];

export const CT_FG = [
  {
    id: 'f-1',
    ...base,
    location: 'FG-01',
    lot: 'L2612-0001',
    onHand: 90,
    allocated: 0,
    available: 90,
    blocked: 0,
    incomingFromQc: 300,
    inRepair: 12,
    atRiskDemand: true,
  },
  {
    id: 'f-2',
    ...base,
    location: 'FG-02',
    lot: 'L2612-0002',
    onHand: 60,
    allocated: 60,
    available: 0,
    blocked: 0,
    incomingFromQc: 300,
    inRepair: 12,
    atRiskDemand: true,
  },
];

export const CT_WO = [
  {
    id: 'wo-1',
    wo: 'WO-P1-2026-0001',
    ...base,
    status: 'IN_PROGRESS',
    dueDate: '2026-12-10',
    plannedQty: 100,
    good: 60,
    ngRework: 2,
    ngRejected: 1,
    scrapKg: 1.5,
    consumed: 32.5,
    consumedUom: 'kg',
    consumptionMeasured: true,
    materialShort: false,
  },
  {
    id: 'wo-2',
    wo: 'WO-P1-2026-0002',
    ...base,
    status: 'RELEASED',
    dueDate: '2026-12-12',
    plannedQty: 100,
    good: 0,
    ngRework: 0,
    ngRejected: 0,
    scrapKg: 0,
    consumed: 0,
    consumedUom: 'kg',
    consumptionMeasured: true,
    materialShort: true,
  },
];

type Row = Record<string, unknown>;
/** A server boolean filter that is not a column of the row, as the API computes it. */
const DERIVED: Record<string, (r: Row) => boolean> = {
  short: (r) => r.materialShort === true,
  open: (r) => r.status !== 'CLOSED',
  unmeasured: (r) => r.consumptionMeasured === false,
  hasAvailable: (r) => Number(r.available) > 0,
  hasBlocked: (r) => Number(r.blocked) > 0,
  hasIncoming: (r) => Number(r.incomingFromQc) > 0,
};

function list(route: Route, rows: Row[]) {
  const url = new URL(route.request().url());
  let out = rows;
  for (const [key, value] of url.searchParams) {
    const m = /^filter\[(\w+)\](\[\])?$/.exec(key);
    if (!m || !value) continue;
    const k = m[1]!;
    if (DERIVED[k]) out = out.filter((r) => String(DERIVED[k]!(r)) === value);
    else if (k === 'dueDate' || k === 'bucketStart') continue;
    else out = out.filter((r) => !(k in r) || String(r[k]) === value); // a filter the sample rows do not carry narrows nothing
  }
  const size = Number(url.searchParams.get('page[size]') ?? 50);
  return route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({
      data: out.slice(0, size),
      meta: {
        total: out.length,
        page: { number: 1, size },
        asOf: new Date().toISOString(),
        timezone: 'Asia/Jakarta',
        freshness: { source: 'live', lagSeconds: 0, stale: false, thresholdSeconds: 600 },
      },
    }),
  });
}

export const CT_OVERVIEW = {
  data: {
    businessDate: '2026-12-05',
    kpis: [
      {
        id: 'delivery-risk',
        label: 'Demand lines at delivery risk · next 7 days',
        locked: false,
        value: 1,
        uom: 'lines',
        secondary: { value: 420, uom: 'pcs' },
        definition: 'Schedule lines due within 7 days whose projected FG supply is below the outstanding quantity.',
        sourceDomain: 'Demand · Inventory · Planning (CT-8)',
        basis: 'Projected = FG available + QC released + planned output of released WOs before due − earlier demand. Pending QC is not projected.',
        meaning: 'Pieces still uncovered (gap). Not a material shortage and not a delivery failure yet.',
        href: '/ppic/shortage?view=next7',
        tone: 'danger',
      },
      {
        id: 'material-short',
        label: 'Released WOs short of material',
        locked: false,
        value: 1,
        uom: 'WOs',
        secondary: null,
        definition: 'Released or in-progress work orders whose still-needed material exceeds the plant stock left for them in due-date order.',
        sourceDomain: 'Planning · Materials (CT-10)',
        basis: 'Compared in the material unit (kg or sheet), never in estimated pieces.',
        meaning: 'Material must be received or substituted before the WO can finish.',
        href: '/ppic/wo-progress?view=materialShort',
        tone: 'warning',
      },
      {
        id: 'qc-aging',
        label: 'Pending QC over 24 h SLA',
        locked: false,
        value: 0,
        uom: 'lots',
        secondary: { value: 0, uom: 'pcs' },
        definition: 'Output still PENDING_QC more than 24 hours after it was posted.',
        sourceDomain: 'Quality',
        basis: 'Age from the output lot to now.',
        meaning: 'Output that exists but is not FG available until QC releases it and FG receipt is posted.',
        href: '/quality/pending-qc',
        tone: 'neutral',
      },
      {
        id: 'variance-cases',
        label: 'Open material variance cases',
        locked: true,
        value: 0,
        uom: 'cases',
        secondary: null,
        definition: 'Reconciliation cases not closed.',
        sourceDomain: 'Reconciliation',
        basis: 'Opened per ADR-0005 tolerance on FINAL results.',
        meaning: 'Unexplained variance under investigation — not confirmed material loss.',
        href: '/traceability/reconciliation-cases',
        tone: 'neutral',
      },
    ],
    flow: {
      material: [
        {
          id: 'rm',
          label: 'RM unrestricted',
          href: '/inventory/raw-material',
          quantities: [
            { value: 2480, uom: 'kg' },
            { value: 120, uom: 'sheet' },
          ],
        },
        { id: 'atprod', label: 'Material at Production', href: '/materials/material-at-production', quantities: [{ value: 54, uom: 'kg' }] },
      ],
      output: [
        { id: 'pending', label: 'Pending QC', href: '/quality/pending-qc', quantities: [{ value: 40, uom: 'pcs' }] },
        {
          id: 'released',
          label: 'QC released · not received',
          href: '/warehouse/fg-receipt',
          quantities: [{ value: 300, uom: 'pcs' }],
          note: 'Not FG available until FG receipt',
        },
        { id: 'fg', label: 'FG available', href: '/ppic/fg-availability?view=available', quantities: [{ value: 90, uom: 'pcs' }] },
        { id: 'shipped', label: 'Shipped · this week', href: '/delivery/shipments', quantities: [{ value: 0, uom: 'pcs' }] },
      ],
    },
    exceptions: [
      {
        id: 'x-r-2',
        type: 'DELIVERY_AT_RISK',
        title: 'BRK-100 · SO-P1-2026-0002 1/1 (OEM-A)',
        detail: 'Gap 420 pcs · MATERIAL_SHORT, QC_BACKLOG',
        part: 'BRK-100',
        dueDate: '2026-12-10',
        qty: 420,
        uom: 'pcs',
        href: '/ppic/shortage?view=atRisk',
        impactRank: 1,
      },
      {
        id: 'x-wo-2',
        type: 'MATERIAL_SHORTAGE',
        title: 'WO-P1-2026-0002 · BRK-100 short of material',
        detail: 'Still-needed material above the plant stock left for it after earlier work orders (material unit)',
        part: 'BRK-100',
        dueDate: '2026-12-12',
        qty: null,
        uom: null,
        href: '/ppic/wo-progress?view=materialShort',
        impactRank: 2,
      },
    ],
    dueVsSupply: [
      {
        part: 'BRK-100',
        points: Array.from({ length: 10 }, (_, i) => {
          const date = `2026-12-${String(6 + i).padStart(2, '0')}`;
          return { date, due: date === '2026-12-08' ? 100 : date === '2026-12-10' ? 500 : 0, projected: date > '2026-12-08' ? 80 : 180 };
        }),
      },
    ],
  },
  meta: { asOf: '2026-12-05T02:00:00Z', timezone: 'Asia/Jakarta', freshness: { source: 'live', lagSeconds: 0, stale: false, thresholdSeconds: 600 } },
};

export const CT_ITEMS = [{ id: IDS.item, code: 'BRK-100', name: 'Bracket' }];
export const CT_CUSTOMERS = [{ id: IDS.customer, code: 'OEM-A', name: 'Customer OEM-A' }];

/** Registers the live Control Tower answers (the session fixture calls it; a spec may register its own afterwards). */
export async function mockControlTower(page: Page) {
  const listOf = (rows: Row[]) => (route: Route) => list(route, rows);
  await page.route('**/api/v1/query/ct.weekly_demand?**', listOf(CT_WEEKLY));
  await page.route('**/api/v1/query/ct.delivery_risk?**', listOf(CT_RISK));
  await page.route('**/api/v1/query/ct.fg_availability?**', listOf(CT_FG));
  await page.route('**/api/v1/query/ct.wo_progress?**', listOf(CT_WO));
  await page.route('**/api/v1/query/core.items?**', listOf(CT_ITEMS));
  await page.route('**/api/v1/query/core.customers?**', listOf(CT_CUSTOMERS));
  await page.route('**/api/v1/planning/control-tower/overview**', (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(CT_OVERVIEW) }),
  );
}
