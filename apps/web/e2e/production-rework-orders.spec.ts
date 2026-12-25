import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, problem, SESSION, test, type Page } from './fixtures';

/* A17 (doc 54 W-1..W-5): Production → Rework Orders against a mocked API. */

const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-23T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const ME = (permissions: string[]) => ({ status: 200, json: { ...SESSION, permissions } });
const RPR = [
  'production.rework.view',
  'production.rework.create',
  'production.rework.post',
  'inventory.stock.view',
  'quality.inspection.view',
  'master.org.view',
];
const ORDER = {
  id: ID(7),
  code: 'RWO-P1-2026-0001',
  version: 1,
  status: 'OPEN',
  plantId: ID(2),
  plantCode: 'P1',
  itemId: ID(4),
  itemCode: 'BRK-A100',
  itemName: 'Bracket front A100',
  lotId: ID(5),
  lotNo: 'L2612-0001',
  locationId: ID(3),
  locationCode: 'REPAIR-01',
  uomCode: 'PCS',
  uomDecimals: 0,
  customerReturn: false,
  qty: '10',
  postedQty: '0',
  goodQty: '0',
  rejectQty: '0',
  remainingQty: '10',
  note: null,
  createdByName: 'Repair Lead',
  createdAt: '2026-12-23T01:00:00Z',
  cancelReason: null,
  cancelledByName: null,
  cancelledAt: null,
  results: [] as unknown[],
};

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('the repair team orders goods, posts good and rejected pieces, and sees the rest', async ({ page }) => {
  const sent: { url: string; body: unknown; key: string | undefined }[] = [];
  let order = ORDER;
  await mockApi(page, '/auth/me', ME(RPR));
  await mockApi(
    page,
    '/query/inventory.stock?*',
    page1([
      {
        id: ID(1),
        code: 'BRK-A100',
        version: 1,
        plantCode: 'P1',
        locationCode: 'REPAIR-01',
        itemCode: 'BRK-A100',
        itemName: 'Bracket front A100',
        lotNo: 'L2612-0001',
        qty: '10',
        uomCode: 'PCS',
        uomDecimals: 0,
      },
    ]),
  );
  await mockApi(page, `/quality/stock-lines/${ID(1)}/origins`, {
    status: 200,
    json: { data: { customerReturnQty: '4', repairedQty: '0', productionQty: '6' } },
  });
  await mockApi(page, '/query/core.locations?*', page1([{ id: ID(31), code: 'NG-01', name: 'NG area' }]));
  await mockApi(page, '/query/production.rework_orders?*', page1([ORDER]));
  await page.route('**/api/v1/production/rework-orders', (route) => {
    sent.push({ url: 'create', body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
    return route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: ORDER }) });
  });
  await page.route(`**/api/v1/production/rework-orders/${ID(7)}`, (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: order }) }),
  );
  await page.route(`**/api/v1/production/rework-orders/${ID(7)}/postings`, (route) => {
    sent.push({ url: 'post', body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
    order = {
      ...ORDER,
      version: 1,
      postedQty: '8',
      remainingQty: '2',
      results: [
        {
          documentId: ID(50),
          code: 'RWK-P1-2026-0001',
          status: 'POSTED',
          productionDate: '2026-12-23',
          goodQty: '6',
          rejectQty: '2',
          rejectReasonCode: 'CRACK',
          rejectNote: null,
          note: null,
          postedByName: 'Repair Lead',
          postedAt: '2026-12-23T02:00:00Z',
        },
      ],
    };
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({ data: { documentId: ID(50), docNo: 'RWK-P1-2026-0001', replayed: false } }),
    });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/production/rework-orders');
  await expect(page.getByRole('heading', { level: 1, name: 'Rework Orders' })).toBeVisible();
  await expect(page.getByText('RWO-P1-2026-0001')).toBeVisible();
  await axe(page);

  await page.goto('/production/rework-orders?new=1');
  await choose(page, page.getByRole('combobox', { name: 'Goods to repair' }), /BRK-A100 · Bracket front A100/);
  await expect(page.getByText('4 PCS came back from the customer, 6 PCS from production. Order one group at a time, in this order.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Quantity (PCS)' }).fill('11');
  await page.getByRole('button', { name: 'Create rework order' }).click();
  await expect(page.getByText('Only 10 PCS waits for repair there.')).toBeVisible();
  expect(sent).toHaveLength(0);
  await page.getByRole('textbox', { name: 'Quantity (PCS)' }).fill('10');
  await axe(page);
  await page.getByRole('button', { name: 'Create rework order' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'RWO-P1-2026-0001' })).toBeVisible();
  expect(sent[0]).toEqual({ url: 'create', body: { stockLineId: ID(1), qty: '10', note: null }, key: expect.stringMatching(/^rwo-/) });

  await page.getByRole('button', { name: 'Post result' }).click();
  await expect(page.getByText('Enter what was repaired: good, rejected or both.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('6');
  await page.getByRole('textbox', { name: 'Rejected (PCS)' }).fill('5');
  await page.getByRole('button', { name: 'Post result' }).click();
  await expect(page.getByText('Only 10 PCS of this order is left to repair.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Rejected (PCS)' }).fill('2');
  await page.getByRole('button', { name: 'Post result' }).click();
  await expect(page.getByText('Choose why the pieces are rejected.')).toBeVisible();
  await choose(page, page.getByRole('combobox', { name: 'Reject reason' }), 'Crack');
  // one NG area only: no place to choose
  await expect(page.getByRole('combobox', { name: 'Rejected goes to' })).toHaveCount(0);
  await axe(page);
  await page.getByRole('button', { name: 'Post result' }).click();
  await page.getByRole('alertdialog', { name: 'Post good 6, rejected 2 PCS for RWO-P1-2026-0001?' }).getByRole('button', { name: 'Post result' }).click();
  await expect(page.getByText('RWK-P1-2026-0001 posted; the good pieces wait for the final QC')).toBeVisible();
  await expect(page.getByRole('table', { name: 'Results of RWO-P1-2026-0001' }).getByText('Crack')).toBeVisible();
  expect(sent[1]).toEqual({
    url: 'post',
    body: { goodQty: '6', rejectQty: '2', rejectReasonCode: 'CRACK', rejectNote: null, note: null },
    key: expect.stringMatching(/^rwk-/),
  });
});

test('quality orders a repair but posts none; cancelling asks for the reason; a refusal is shown', async ({ page }) => {
  const cancelled: { body: unknown; match: string | undefined }[] = [];
  await mockApi(page, '/auth/me', ME(['production.rework.view', 'production.rework.create', 'inventory.stock.view']));
  await mockApi(page, `/production/rework-orders/${ID(7)}`, { status: 200, json: { data: ORDER } });
  await page.route(`**/api/v1/production/rework-orders/${ID(7)}/actions/cancel`, (route) => {
    cancelled.push({ body: route.request().postDataJSON(), match: route.request().headers()['if-match'] });
    const p = problem(412, 'VERSION_CONFLICT', 'Changed by someone else');
    return route.fulfill({ status: p.status, contentType: 'application/problem+json', body: JSON.stringify(p.json) });
  });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(`/production/rework-orders?order=${ID(7)}`);
  await expect(page.getByRole('heading', { level: 1, name: 'RWO-P1-2026-0001' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Post result' })).toHaveCount(0);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await page.getByRole('button', { name: 'Cancel order' }).click();
  const dialog = page.getByRole('alertdialog', { name: 'Cancel RWO-P1-2026-0001?' });
  await dialog.getByRole('textbox', { name: 'Reason' }).fill('Not worth repairing');
  await dialog.getByRole('button', { name: 'Cancel order' }).click();
  await expect(dialog.getByRole('alert')).toBeVisible();
  expect(cancelled).toEqual([{ body: { reason: 'Not worth repairing' }, match: '"1"' }]);
});

test('repaired pieces of a process go back to their process, not to QC (A22)', async ({ page }) => {
  const result = {
    documentId: ID(50),
    code: 'RWK-P1-2026-0001',
    status: 'POSTED',
    productionDate: '2026-12-23',
    goodQty: '6',
    goodLocationCode: 'MAP-BND-01',
    rejectQty: '0',
    rejectReasonCode: null,
    rejectNote: null,
    note: null,
    postedByName: 'Repair Lead',
    postedAt: '2026-12-23T02:00:00Z',
  };
  await mockApi(page, '/auth/me', ME(RPR));
  await mockApi(page, '/query/core.locations?*', page1([]));
  await mockApi(page, `/production/rework-orders/${ID(7)}`, {
    status: 200,
    json: { data: { ...ORDER, ofProcess: true, goodQty: '6', postedQty: '6', remainingQty: '4', results: [result] } },
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/production/rework-orders?order=${ID(7)}`);
  await expect(page.getByRole('heading', { level: 1, name: ORDER.code })).toBeVisible();
  await expect(page.getByText('MAP-BND-01')).toBeVisible();
  await expect(page.getByText(/final QC/i)).toHaveCount(0);
});
