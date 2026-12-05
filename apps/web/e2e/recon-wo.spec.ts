import AxeBuilder from '@axe-core/playwright';
import { expect, mockApi, SESSION, test, type Page } from './fixtures';

/* M5 step 9a (doc 42 §4, D-145 C-4/C-5): the work order's reconciliation card and the reconciliation settings. */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-05T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const ME = (permissions: string[]) => ({ status: 200, json: { ...SESSION, permissions } });

const wo = (over: Record<string, unknown> = {}) => ({
  id: ID(1),
  code: 'WO-P1-2026-0002',
  version: 5,
  status: 'IN_PROGRESS',
  plantId: ID(2),
  plantCode: 'P1',
  itemId: ID(3),
  itemCode: 'BRK-A100',
  itemName: 'Bracket front A100',
  qty: '1000',
  uomCode: 'PCS',
  dueDate: '2026-11-25',
  reasonCode: 'URGENT_ORDER',
  note: null,
  scheduleLineId: null,
  salesOrderId: null,
  salesOrderCode: null,
  customerCode: null,
  scheduleDate: null,
  scheduleQty: null,
  bomVersionNo: 1,
  routingCode: 'RA100',
  routingVersionNo: 1,
  standardYield: '0.98',
  createdAt: '2026-11-12T07:00:00Z',
  createdByName: 'Planner',
  submittedById: ID(91),
  submittedByName: 'Planner',
  submittedAt: '2026-11-12T07:05:00Z',
  releasedByName: 'Approver',
  releasedAt: '2026-11-12T08:00:00Z',
  returnReason: null,
  cancelledByName: null,
  cancelReason: null,
  materials: [],
  plantToday: '2026-11-15',
  closeBlockers: ['material is still at production; return it, or ask for a close exception.'],
  atProduction: [{ locationCode: 'MAP-PRS-200', itemCode: 'COIL-SPCC-12', lotNo: 'L2611-0001', qty: '15', uomCode: 'KG' }],
  closedAt: null,
  closedByName: null,
  closeException: null,
  ...over,
});

const result = (over: Record<string, unknown> = {}) => ({
  id: ID(70),
  versionNo: 1,
  postings: 1,
  uomCode: 'PCS',
  theoreticalQty: '161',
  accountedQty: '158',
  goodQty: '150',
  gyv: '3',
  gyvPct: '1.86',
  gyvStatus: 'PROVISIONAL',
  gyvBreach: null,
  expectedGood: '157',
  pvs: '-7',
  pvsPct: '-4.46',
  pvsStatus: 'PROVISIONAL',
  consumedKg: null,
  umvKg: null,
  umvPct: null,
  umvStatus: 'NOT_CALCULABLE',
  umvBreach: null,
  umvFloorKg: '0.1',
  missing: 'mass of NUT-9 (no validated net weight per PCS)',
  notFinalBecause: 'work order not closed',
  caseCode: null,
  calculatedByName: 'Planner',
  calculatedAt: '2026-12-05T02:00:00Z',
  ...over,
});

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('work order: the reconciliation card shows T, GYV, PvS and UMV with status, and the planner reconciles on demand', async ({ page }) => {
  let rows = [result()];
  let reconciled = 0;
  await mockApi(page, '/auth/me', ME(['planning.wo.view', 'recon.result.create']));
  await page.route(/\/api\/v1\/planning\/work-orders\/[^/]+$/, (route) =>
    route.fulfill({
      status: 200,
      contentType: 'application/json',
      headers: { ETag: '"5"' },
      body: JSON.stringify({ data: wo({ closeBlockers: [], atProduction: [] }) }),
    }),
  );
  const sorts: (string | null)[] = [];
  await page.route('**/api/v1/query/recon.wo_results?*', (route) => {
    sorts.push(new URL(route.request().url()).searchParams.get('sort'));
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(page1(rows).json) });
  });
  await page.route('**/api/v1/traceability/work-orders/*/actions/reconcile', (route) => {
    reconciled += 1;
    rows = [result({ versionNo: 2, gyvStatus: 'FINAL', pvsStatus: 'FINAL', gyvBreach: true, notFinalBecause: null, caseCode: 'RC-P1-2026-0001' })];
    return route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: rows[0] }) });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/ppic/work-orders?order=${ID(1)}`);
  await expect(page.getByRole('heading', { name: 'Reconciliation' })).toBeVisible();
  await expect(page.getByText('161 PCS · 158 PCS')).toBeVisible();
  await expect(page.getByText('+3 PCS')).toBeVisible();
  await expect(page.getByText('Not final yet: work order not closed.')).toBeVisible();
  await expect(page.getByText('Not calculable without: mass of NUT-9 (no validated net weight per PCS).')).toBeVisible();
  await axe(page);

  await page.getByRole('button', { name: 'Reconcile now' }).click();
  await expect(page.getByText('Beyond tolerance')).toBeVisible();
  await expect(page.getByText('Case RC-P1-2026-0001 is open')).toBeVisible();
  expect(reconciled).toBe(1);
  // the newest version, whatever its timestamp
  expect(sorts.every((s) => s === '-versionNo')).toBe(true);
});

test('reconciliation settings: the controller keeps the tenant tolerance; half a pair is refused before sending', async ({ page }) => {
  const saved: { body: unknown; ifMatch: string | undefined }[] = [];
  await mockApi(page, '/auth/me', ME(['recon.settings.create', 'recon.case.view', 'master.org.view']));
  await page.route('**/api/v1/traceability/recon-settings', (route) => {
    if (route.request().method() === 'PUT') {
      saved.push({ body: route.request().postDataJSON(), ifMatch: route.request().headers()['if-match'] });
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        headers: { ETag: '"1"' },
        body: JSON.stringify({ data: { gyvAbsPcs: '5', gyvPct: '5', umvAbsKg: null, umvPct: null, scaleResolutionKg: '0.1', version: 1 } }),
      });
    }
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      headers: { ETag: '"0"' },
      body: JSON.stringify({ data: { gyvAbsPcs: null, gyvPct: null, umvAbsKg: null, umvPct: null, scaleResolutionKg: '0.1', version: 0 } }),
    });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/master/reconciliation-settings');
  await expect(page.getByRole('heading', { level: 1, name: 'Reconciliation Settings' })).toBeVisible();
  await expect(page.getByRole('textbox', { name: 'Scale resolution (kg)' })).toHaveValue('0.1');
  await page.getByRole('textbox', { name: 'GYV tolerance (pcs)' }).fill('5');
  await page.getByRole('button', { name: 'Save settings' }).click();
  await expect(page.getByText('GYV: give both the amount and the percentage, or leave both empty (strict default).')).toBeVisible();
  expect(saved).toHaveLength(0);
  await page.getByRole('textbox', { name: 'GYV tolerance (%)' }).fill('5');
  await axe(page);
  await page.getByRole('button', { name: 'Save settings' }).click();
  await expect(page.getByText('Saved. Work orders reconciled from now on use these values.')).toBeVisible();
  expect(saved[0]).toEqual({ body: { gyvAbsPcs: 5, gyvPct: '5', umvAbsKg: null, umvPct: null, scaleResolutionKg: '0.1' }, ifMatch: '"0"' });
});

test('reconciliation settings: a failed load says so and retries', async ({ page }) => {
  let calls = 0;
  await mockApi(page, '/auth/me', ME(['recon.settings.create']));
  await page.route('**/api/v1/traceability/recon-settings', (route) => {
    calls += 1;
    return calls === 1
      ? route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ title: 'Unavailable', status: 503, code: 'UNAVAILABLE' }) })
      : route.fulfill({
          status: 200,
          contentType: 'application/json',
          headers: { ETag: '"0"' },
          body: JSON.stringify({ data: { gyvAbsPcs: null, gyvPct: null, umvAbsKg: null, umvPct: null, scaleResolutionKg: '0.1', version: 0 } }),
        });
  });
  await page.goto('/master/reconciliation-settings');
  await expect(page.getByText('The reconciliation settings could not be loaded')).toBeVisible();
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByRole('textbox', { name: 'Scale resolution (kg)' })).toHaveValue('0.1');
});
