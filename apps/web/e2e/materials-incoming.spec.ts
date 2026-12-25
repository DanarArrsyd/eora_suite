import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, SESSION, test, type Page } from './fixtures';

/** A21 PR-5 (D-171, doc 57 §2): expected deliveries, incoming release and receipts on one page. The server is mocked. */
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-23T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const MAT = [
  'materials.receipt.view',
  'materials.receipt.create',
  'materials.receipt.post',
  'materials.inbound_schedule.view',
  'materials.inbound_schedule.create',
  'materials.incoming_release.view',
  'inventory.stock.view',
];
const QCI = ['materials.incoming_release.view', 'materials.incoming_release.post', 'materials.receipt.view', 'inventory.stock.view'];
const line = {
  id: ID(1),
  code: 'INB-P1-2026-0003',
  version: 1,
  status: 'OPEN',
  plantId: SESSION.activePlantId,
  plantCode: 'P1',
  supplierId: ID(2),
  supplierCode: 'SUP-STEEL',
  supplierName: 'Steel service centre',
  itemId: ID(3),
  itemCode: 'COIL-12',
  itemName: 'SPCC 1.2 x 300 x C',
  ownerCustomerId: null,
  ownerCode: null,
  ownerName: null,
  qty: '9000',
  receivedQty: '0',
  outstandingQty: '9000',
  receipts: 0,
  uomCode: 'KG',
  uomDecimals: 3,
  expectedDate: '2020-01-01',
  note: null,
  cancelReason: null,
};
const blocked = {
  id: ID(5),
  code: 'x',
  version: 1,
  plantId: SESSION.activePlantId,
  plantCode: 'P1',
  warehouseCode: 'RM-WH',
  locationId: ID(4),
  locationCode: 'RM-A01',
  itemId: ID(3),
  itemCode: 'COIL-12',
  itemName: 'SPCC 1.2 x 300 x C',
  lotId: ID(6),
  lotNo: 'RM-DMO-221226-0001',
  supplierLotNo: 'HEAT-1',
  stockStatus: 'BLOCKED',
  qty: '2500',
  uomCode: 'KG',
  uomDecimals: 3,
};

async function setup(page: Page, permissions: string[], { places = 1, locale = 'en' } = {}) {
  const state = {
    lines: [line] as unknown[],
    returns: [] as unknown[],
    posts: [] as { path: string; key: string | undefined; body: Record<string, unknown> }[],
    answer: null as null | { status: number; json?: unknown },
  };
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, user: { ...SESSION.user, locale }, permissions } });
  await mockApi(page, '/query/materials.inbound_schedule?*', () => page1(state.lines));
  await mockApi(page, '/query/inventory.stock?*', page1([blocked]));
  await mockApi(page, '/query/inventory.receipts?*', page1([]));
  await mockApi(page, '/query/materials.returns?*', () => page1(state.returns));
  await mockApi(page, '/query/core.items?*', page1([{ id: ID(3), code: 'COIL-12', name: line.itemName, lotControlled: true }]));
  await mockApi(
    page,
    '/query/core.locations?*',
    page1(Array.from({ length: places }, (_, i) => ({ id: ID(4 + i * 100), code: `RM-A0${i + 1}`, name: `Rack ${i + 1}` }))),
  );
  for (const [path, docNo] of [
    ['receipts', 'RCV-P1-2026-0009'],
    ['incoming-releases', 'REL-P1-2026-0002'],
  ] as const) {
    await page.route(`**/api/v1/inventory/${path}`, (route) => {
      state.posts.push({ path, key: route.request().headers()['idempotency-key'], body: route.request().postDataJSON() as Record<string, unknown> });
      const a = state.answer ?? { status: 201, json: { data: { documentId: ID(90), docNo, lotNo: 'RM-DMO-231226-0001', replayed: false } } };
      return route.fulfill({
        status: a.status,
        json: a.json ?? {},
        headers: { 'content-type': a.status < 300 ? 'application/json' : 'application/problem+json' },
      });
    });
  }
  return state;
}
async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}
const send = async (page: Page) => {
  await page.getByRole('form', { name: 'Receive' }).getByRole('button', { name: 'Receive' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Receive' }).click();
};

test('a delivery of two coils is received lot by lot against its schedule', async ({ page }) => {
  const s = await setup(page, MAT);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/materials/incoming');
  const due = page.getByRole('table', { name: 'Expected from suppliers' });
  await expect(due).toContainText('Late');
  // the warehouse sees what is blocked, and does not release it
  await expect(page.getByRole('table', { name: 'Waiting for release' })).toContainText('RM-DMO-221226-0001');
  await expect(page.getByRole('button', { name: /^Release/ })).toHaveCount(0);
  await axe(page);
  await due.getByRole('button', { name: 'Receive SPCC 1.2 x 300 x C INB-P1-2026-0003' }).click();

  // proposed: all that is expected, in the only rack
  const qty = page.getByRole('textbox', { name: 'Quantity (KG)' });
  await expect(qty).toHaveValue('9000');
  await expect(page.getByRole('combobox', { name: 'Put away at' })).toContainText('RM-A01');
  await qty.fill('0');
  await page.getByRole('form', { name: 'Receive' }).getByRole('button', { name: 'Receive' }).click();
  await expect(page.getByText('Enter a quantity above zero.')).toBeVisible();
  await qty.fill('4400');
  await page.getByRole('textbox', { name: 'Supplier lot or heat number' }).fill('HEAT-7');
  await axe(page);
  s.lines = [{ ...line, status: 'PARTIALLY_RECEIVED', receivedQty: '4400', outstandingQty: '4600' }];
  await send(page);
  await expect(page.getByText('4,400.000 KG received, lot RM-DMO-231226-0001')).toBeVisible();
  await expect(qty).toHaveValue('4600');
  await expect(page.getByRole('textbox', { name: 'Supplier lot or heat number' })).toHaveValue('');
  s.lines = [];
  await send(page);
  await expect(page).toHaveURL(/\/materials\/incoming$/);
  await expect(page.getByText('4,600.000 KG received, lot RM-DMO-231226-0001')).toBeVisible();
  expect(s.posts.map((p) => p.body.qty)).toEqual(['4400', '4600']);
  expect(s.posts[0]!.key).not.toBe(s.posts[1]!.key);
  expect(s.posts[0]!.body).toEqual({
    plantId: SESSION.activePlantId,
    supplierId: line.supplierId,
    ownerCustomerId: null,
    itemId: line.itemId,
    locationId: ID(4),
    qty: '4400',
    supplierLotNo: 'HEAT-7',
    inboundLineId: line.id,
    note: null,
  });
});

test('several racks: one is chosen; more than expected is said; a lost answer keeps its key', async ({ page }) => {
  const s = await setup(page, MAT, { places: 2 });
  await page.goto(`/materials/incoming?line=${line.id}`);
  await page.getByRole('form', { name: 'Receive' }).getByRole('button', { name: 'Receive' }).click();
  await expect(page.getByText('Choose where it is put away.')).toBeVisible();
  await choose(page, page.getByRole('combobox', { name: 'Put away at' }), 'RM-A02 · Rack 2');
  await page.getByRole('textbox', { name: 'Quantity (KG)' }).fill('9100');
  await expect(page.getByText('This is more than is still expected.')).toBeVisible();
  s.answer = { status: 502 };
  // the whole server is down: the item cannot be read again either
  await expect(page.getByRole('textbox', { name: 'Supplier lot or heat number' })).toBeVisible();
  await mockApi(page, '/query/core.items?*', { status: 502 });
  await send(page);
  await expect(page.getByText(/The server did not answer/)).toBeVisible();
  await expect(page.getByRole('textbox', { name: 'Quantity (KG)' })).toBeDisabled();
  // it was received in part of the schedule's figures: the retry is what was sent, not what is expected now
  s.answer = null;
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByText('9,100.000 KG received, lot RM-DMO-231226-0001')).toBeVisible();
  expect(s.posts[1]).toEqual(s.posts[0]);
});

test('QC releases a blocked lot in one confirmation and sees no schedule it may not read', async ({ page }) => {
  const s = await setup(page, QCI);
  await page.goto('/materials/incoming');
  await expect(page.getByText('Expected from suppliers')).toHaveCount(0);
  await page.getByRole('button', { name: 'Release SPCC 1.2 x 300 x C RM-DMO-221226-0001' }).click();
  await page.getByRole('alertdialog', { name: 'Release 2500 KG at RM-A01?' }).getByRole('button', { name: 'Release' }).click();
  await expect(page.getByText(/REL-P1-2026-0002 released/)).toBeVisible();
  expect(s.posts[0]!.body).toEqual({
    plantId: SESSION.activePlantId,
    itemId: ID(3),
    lotId: ID(6),
    lines: [{ locationId: ID(4), qty: '2500' }],
    note: null,
  });
});

test('Indonesian on a phone, no sideways scroll at any width; no permission is told', async ({ page }) => {
  await setup(page, MAT, { locale: 'id' });
  await page.setViewportSize({ width: 375, height: 800 });
  for (const at of ['/materials/incoming', `/materials/incoming?line=${line.id}`]) {
    await page.goto(at);
    await expect(page.getByText('SPCC 1.2 x 300 x C').first()).toBeVisible();
    await axe(page);
    for (const width of [375, 390, 768, 1024, 1440, 1920]) {
      await page.setViewportSize({ width, height: 800 });
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), `${at} ${width}`).toBeLessThanOrEqual(0);
    }
    await page.setViewportSize({ width: 375, height: 800 });
  }
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['delivery.shipment.view'] } });
  await page.goto('/materials/incoming');
  await expect(page.getByText('Incoming material is not available for your roles')).toBeVisible();
});

test('leftovers of production wait on the same page, and only while there are any', async ({ page }) => {
  const s = await setup(page, [...MAT, 'materials.return.view', 'materials.return.post']);
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/materials/incoming');
  await expect(page.getByText('Expected from suppliers').first()).toBeVisible();
  await expect(page.getByText('Back from production')).toHaveCount(0);
  s.returns = [
    {
      id: ID(80),
      itemName: 'BRACKET FRONT (BLANK)',
      lotNo: 'L2612-0009',
      askedQty: '200',
      nothingLeft: true,
      uomCode: 'PCS',
      workCenterCode: 'BND-01',
      workOrderCode: 'WO-P1-2026-0001',
      submittedAt: '2026-12-25T03:00:00Z',
      requestedByName: 'Production lead',
    },
  ];
  await page.reload();
  await expect(page.getByText('Back from production').first()).toBeVisible();
  await expect(page.getByText('Everything counted').first()).toBeVisible();
  await axe(page);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await page.getByRole('button', { name: 'Receive BRACKET FRONT (BLANK) L2612-0009' }).click();
  await expect(page).toHaveURL(new RegExp(`/materials/material-return\\?request=${ID(80)}$`));
});
