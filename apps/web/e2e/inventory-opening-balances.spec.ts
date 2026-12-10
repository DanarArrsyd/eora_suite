import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, SESSION, test, type Page } from './fixtures';

/* Opening balance (doc 41, D-143): Inventory → Opening Balance against a mocked API. */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-03T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const PLANT = SESSION.plants[0]!.id;

const FG = { id: ID(1), code: 'BEAM-RH', name: 'Beam inner RH', itemType: 'FINISHED', lotControlled: true, baseUomCode: 'PCS', baseUomDecimals: 0 };
const OIL = { id: ID(2), code: 'OIL-1', name: 'Press oil', itemType: 'CONSUMABLE', lotControlled: false, baseUomCode: 'L', baseUomDecimals: 2 };
const PLACES = [
  { id: ID(11), code: 'FG-A01', name: 'FG rack A01', locationType: 'FG_WAREHOUSE', plantId: PLANT },
  { id: ID(12), code: 'RM-A01', name: 'RM rack A01', locationType: 'RM_WAREHOUSE', plantId: PLANT },
];
const CUSTOMER = { id: ID(21), code: 'DPM', name: 'PT Dharma' };
const REQUEST = {
  id: ID(31),
  code: null,
  version: 1,
  status: 'SUBMITTED',
  plantId: PLANT,
  plantCode: 'P1',
  effectiveDate: '2026-11-30',
  note: 'Count sheet 12',
  lineCount: 2,
  itemCount: 2,
  requestedById: ID(41),
  requestedByName: 'Inventory controller',
  submittedAt: '2026-12-03T02:00:00Z',
  decidedByName: null,
  decidedAt: null,
  rejectReason: null,
};
const LINES = [
  {
    id: ID(51),
    lineNo: 1,
    itemCode: 'BEAM-RH',
    itemName: 'Beam inner RH',
    locationCode: 'FG-A01',
    stockStatus: 'UNRESTRICTED',
    qty: '480',
    uomCode: 'PCS',
    ownerCode: 'DPM',
    oldLotNo: 'TAG-77',
    oldLotDate: null,
    lotNo: null,
  },
  {
    id: ID(52),
    lineNo: 2,
    itemCode: 'OIL-1',
    itemName: 'Press oil',
    locationCode: 'RM-A01',
    stockStatus: 'UNRESTRICTED',
    qty: '12.5',
    uomCode: 'L',
    ownerCode: null,
    oldLotNo: null,
    oldLotDate: null,
    lotNo: null,
  },
];
const ME = (permissions: string[], userId = ID(9)) => ({ status: 200, json: { ...SESSION, user: { ...SESSION.user, id: userId }, permissions } });

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('opening balance: inventory control enters several lines and sends them for approval; nothing is posted yet', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(['inventory.opening.view', 'inventory.opening.create']));
  await mockApi(page, '/query/inventory.opening_balances?*', page1([]));
  await mockApi(page, '/query/core.items?*', page1([FG, OIL]));
  await mockApi(page, '/query/core.locations?*', page1(PLACES));
  await mockApi(page, '/query/core.customers?*', page1([CUSTOMER]));
  await mockApi(page, '/query/inventory.opening_balance_lines?*', page1(LINES));
  // before the production day starts it is still the previous day: the cut-over defaults to it
  await mockApi(page, '/inventory/opening-balances/production-day?*', { status: 200, json: { data: { plantId: PLANT, productionDate: '2026-11-30' } } });
  const calls: { body: unknown; key: string | undefined }[] = [];
  await page.route('**/api/v1/inventory/opening-balances', (route) => {
    calls.push({ body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({ data: { documentId: REQUEST.id, status: 'SUBMITTED', replayed: false } }),
    });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/inventory/opening-balances');
  await expect(page.getByRole('heading', { level: 1, name: 'Opening Balance' })).toBeVisible();
  await page.getByRole('button', { name: 'New opening balance' }).click();
  await expect(page).toHaveURL(/new=1/);
  const form = page.getByRole('form', { name: 'New opening balance' });
  await axe(page);

  // nothing chosen: the lines are checked before anything is sent
  await form.getByRole('button', { name: 'Send for approval' }).click();
  await expect(form).toContainText('Choose the item.');
  expect(calls).toHaveLength(0);

  await choose(page, form.getByRole('combobox', { name: 'Item 1' }), 'BEAM-RH · Beam inner RH (PCS)');
  // a finished good goes to the FG warehouse only
  await form.getByRole('combobox', { name: 'Location 1' }).click();
  await expect(page.getByRole('option')).toHaveCount(1);
  await page.getByRole('option', { name: 'FG-A01 · FG rack A01' }).click();
  await form.getByRole('textbox', { name: 'Quantity 1 (PCS)' }).fill('480.5');
  await choose(page, form.getByRole('combobox', { name: 'Owner 1' }), 'DPM · PT Dharma');
  await form.getByRole('textbox', { name: 'Old lot number 1' }).fill('TAG-77');

  await form.getByRole('button', { name: 'Add line' }).click();
  await choose(page, form.getByRole('combobox', { name: 'Item 2' }), 'OIL-1 · Press oil (L)');
  await expect(form).toContainText('OIL-1 is not tracked by lot');
  await expect(form.getByRole('combobox', { name: 'Owner 2' })).toHaveCount(0);
  await choose(page, form.getByRole('combobox', { name: 'Location 2' }), 'RM-A01 · RM rack A01');
  await form.getByRole('textbox', { name: 'Quantity 2 (L)' }).fill('12.5');

  await form.getByRole('button', { name: 'Send for approval' }).click();
  await expect(form).toContainText('Enter a whole number of PCS.');
  expect(calls).toHaveLength(0);
  await form.getByRole('textbox', { name: 'Quantity 1 (PCS)' }).fill('480');
  await form.getByRole('button', { name: 'Send for approval' }).click();
  await page
    .getByRole('alertdialog', { name: /^Send .+ counted on .+\?$/ })
    .getByRole('button', { name: 'Send for approval' })
    .click();

  await expect(page).toHaveURL(new RegExp(`request=${REQUEST.id}`));
  expect(calls[0]!.key).toMatch(/^[A-Za-z0-9._:-]{8,}$/);
  expect(calls[0]!.body).toMatchObject({
    plantId: PLANT,
    effectiveDate: '2026-11-30',
    note: null,
    lines: [
      { itemId: FG.id, locationId: ID(11), qty: '480', ownerCustomerId: CUSTOMER.id, oldLotNo: 'TAG-77', oldLotDate: null },
      { itemId: OIL.id, locationId: ID(12), qty: '12.5', ownerCustomerId: null, oldLotNo: null, oldLotDate: null },
    ],
  });
});

test('opening balance: an approver reads the lines and approves; the requester cannot decide', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(['inventory.opening.approve']));
  await mockApi(page, '/query/inventory.opening_balances?*', page1([REQUEST]));
  await mockApi(page, '/query/inventory.opening_balance_lines?*', page1(LINES));
  const approvals: (string | undefined)[] = [];
  await page.route(`**/api/v1/inventory/opening-balances/${REQUEST.id}/approve`, (route) => {
    approvals.push(route.request().headers()['idempotency-key']);
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({
        data: { documentId: REQUEST.id, docNo: 'OB-P1-2026-0001', productionDate: '2026-11-30', replayed: false, lotId: null, lotNo: null },
      }),
    });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/inventory/opening-balances');
  await page.getByRole('button', { name: /^Open opening balance request P1/ }).click();
  await expect(page).toHaveURL(new RegExp(`request=${REQUEST.id}`));
  await expect(page.getByRole('heading', { level: 1, name: 'Opening balance request' })).toBeVisible();
  const lines = page.getByRole('table', { name: 'Opening balance lines' });
  await expect(lines).toContainText('BEAM-RH');
  await expect(lines).toContainText('480 PCS');
  await axe(page);
  await page.getByRole('button', { name: 'Approve' }).click();
  await expect(page.getByText('Opening balance approved and posted')).toBeVisible();
  expect(approvals[0]).toMatch(/^ob-approve-/);
});

test('opening balance: the requester sees its request waiting with no decision to make', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(['inventory.opening.view', 'inventory.opening.create', 'inventory.opening.approve'], REQUEST.requestedById));
  await mockApi(page, '/query/inventory.opening_balances?*', page1([REQUEST]));
  await mockApi(page, '/query/inventory.opening_balance_lines?*', page1(LINES));
  await page.goto(`/inventory/opening-balances?request=${REQUEST.id}`);
  await expect(page.getByText('You sent this opening balance')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Approve' })).toHaveCount(0);
});
