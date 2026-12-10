import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, SESSION, test, type Page } from './fixtures';

/* M3 step 3 (doc 32 §1.3, D-062, D-097): Materials → RM Receipts and Incoming Release against a mocked API. */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-10-30T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;

const PLANT = { id: ID(1), code: 'P1', name: 'Plant 1', status: 'ACTIVE', version: 1 };
const SUPPLIER = { id: ID(2), code: 'SUP-STEEL', name: 'Steel service centre', status: 'ACTIVE', version: 1 };
const COIL = {
  id: ID(3),
  code: 'COIL-SPCC-12',
  name: 'SPCC coil 1.2 mm',
  itemType: 'RAW',
  baseUomCode: 'KG',
  baseUomDecimals: 3,
  lotControlled: true,
  status: 'ACTIVE',
  version: 1,
};
const RACK = { id: ID(4), code: 'RM-A01', name: 'Coil rack A01', plantCode: 'P1', locationType: 'RM_WAREHOUSE', status: 'ACTIVE', version: 1 };
const BLOCKED = {
  id: ID(5),
  plantId: PLANT.id,
  plantCode: 'P1',
  warehouseCode: 'RM-WH',
  locationId: RACK.id,
  locationCode: 'RM-A01',
  itemId: COIL.id,
  itemCode: 'COIL-SPCC-12',
  itemName: 'SPCC coil 1.2 mm',
  lotId: ID(6),
  lotNo: 'L2610-0001',
  supplierLotNo: 'HEAT-88121',
  stockStatus: 'BLOCKED',
  qty: '2500',
  availableQty: '0',
  uomCode: 'KG',
  uomDecimals: 3,
  version: 1,
};

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

type Call = { body: unknown; key: string | undefined };

async function capture(page: Page, path: string, answer: Record<string, unknown>): Promise<Call[]> {
  const calls: Call[] = [];
  await page.route(`**/api/v1${path}`, (route) => {
    calls.push({ body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
    return route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: answer }) });
  });
  return calls;
}

// Optional pickers must be synthetic too; real 401 responses would correctly expire the test session.
test.beforeEach(async ({ page }) => {
  await mockApi(page, '/query/core.plants?*', page1([PLANT]));
  await mockApi(page, '/query/core.items?*', page1([COIL]));
  await mockApi(page, '/query/core.customers?*', page1([]));
  await mockApi(page, '/query/materials.inbound_schedule?*', page1([]));
});

test('RM receipts: a receipt is confirmed before it posts, with one idempotency key across a declined attempt', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['materials.receipt.view', 'materials.receipt.post'] } });
  await mockApi(page, '/query/inventory.receipts?*', page1([]));
  await mockApi(page, '/query/core.plants?*', page1([PLANT]));
  await mockApi(page, '/query/core.suppliers?*', page1([SUPPLIER]));
  await mockApi(page, '/query/core.items?*', page1([COIL]));
  await mockApi(page, '/query/core.locations?*', page1([RACK]));
  const calls = await capture(page, '/inventory/receipts', { documentId: ID(7), docNo: 'RCV-P1-2026-0001', lotNo: 'L2610-0001', replayed: false });
  const itemsUrl = page.waitForRequest((r) => r.url().includes('/query/core.items?'));

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/materials/rm-receipts');
  await expect(page.getByRole('heading', { level: 1, name: 'RM Receipts' })).toBeVisible();
  // live screen: no Mock data label on the page (the prototype banner shows only without a session, outside #main)
  await expect(page.locator('#main').getByText('Mock data')).toHaveCount(0);
  await page.getByRole('button', { name: 'New receipt' }).click();
  const drawer = page.getByRole('form', { name: 'New receipt' });
  await choose(page, drawer.getByRole('combobox', { name: 'Plant' }), 'P1 · Plant 1');
  await choose(page, drawer.getByRole('combobox', { name: 'Supplier' }), 'SUP-STEEL · Steel service centre');
  await choose(page, drawer.getByRole('combobox', { name: 'Item' }), 'COIL-SPCC-12 · SPCC coil 1.2 mm (KG)');
  // the item picker offers purchased material only (D-097)
  expect(decodeURIComponent((await itemsUrl).url())).toContain('filter[itemType][]=RAW');
  await choose(page, drawer.getByRole('combobox', { name: 'Put away at' }), 'P1 / RM-A01 · Coil rack A01');
  await drawer.getByRole('textbox', { name: 'Quantity' }).fill('2500');
  await drawer.getByRole('textbox', { name: 'Supplier lot or heat number' }).fill('HEAT-88121');

  // declined: nothing is sent
  await drawer.getByRole('button', { name: 'Post receipt' }).click();
  const ask = page.getByRole('alertdialog', { name: /^(Receive .+ into stock|Post the receipt)\?$/ });
  await expect(ask).toContainText("a wrong receipt is reversed with a second person's approval");
  await axe(page);
  await ask.getByRole('button', { name: 'Cancel' }).click();
  await expect(drawer).toContainText('Nothing was posted');
  expect(calls).toHaveLength(0);

  await drawer.getByRole('button', { name: 'Post receipt' }).click();
  await page
    .getByRole('alertdialog', { name: /^(Receive .+ into stock|Post the receipt)\?$/ })
    .getByRole('button', { name: 'Post receipt' })
    .click();
  await expect(page.getByText('RCV-P1-2026-0001 posted, lot L2610-0001')).toBeVisible();
  expect(calls).toHaveLength(1);
  expect(calls[0]!.key).toMatch(/^[A-Za-z0-9._:-]{8,}$/);
  expect(calls[0]!.body).toEqual({
    plantId: PLANT.id,
    supplierId: SUPPLIER.id,
    ownerCustomerId: null,
    itemId: COIL.id,
    locationId: RACK.id,
    qty: '2500',
    supplierLotNo: 'HEAT-88121',
    inboundLineId: null,
    note: null,
  });
});

test('RM receipts: a viewer sees the list, not the action', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['materials.receipt.view'] } });
  await mockApi(page, '/query/inventory.receipts?*', page1([]));
  await page.goto('/materials/rm-receipts');
  await expect(page.getByRole('button', { name: /^New receipt\. Your roles do not allow/ })).toHaveAttribute('aria-disabled', 'true');
});

test('incoming release: blocked lines only; Release posts the quantity in place', async ({ page }) => {
  await mockApi(page, '/auth/me', {
    status: 200,
    json: { ...SESSION, permissions: ['materials.incoming_release.view', 'materials.incoming_release.post'] },
  });
  const listUrl = page.waitForRequest((r) => r.url().includes('/query/inventory.stock?'));
  await mockApi(page, '/query/inventory.stock?*', page1([BLOCKED]));
  const calls = await capture(page, '/inventory/incoming-releases', { documentId: ID(8), docNo: 'REL-P1-2026-0001', lotNo: 'L2610-0001', replayed: false });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/materials/incoming-release');
  const url = decodeURIComponent((await listUrl).url());
  expect(url).toContain('filter[stockStatus]=BLOCKED');
  expect(url).toContain('filter[locationType]=RM_WAREHOUSE');
  await expect(page.getByRole('table', { name: 'Incoming Release' }).getByRole('row', { name: /COIL-SPCC-12/ })).toContainText('2,500.000 KG');
  await axe(page);

  await page.getByRole('button', { name: 'Release COIL-SPCC-12 L2610-0001 at RM-A01' }).click();
  const drawer = page.getByRole('dialog', { name: 'Release COIL-SPCC-12 lot L2610-0001' });
  await expect(drawer.getByRole('textbox', { name: 'Quantity to release' })).toHaveValue('2500');
  // above zero and within the unit's decimals, before anything is asked or sent
  await drawer.getByRole('textbox', { name: 'Quantity to release' }).fill('0');
  await drawer.getByRole('button', { name: 'Release' }).click();
  await expect(drawer).toContainText('Enter a quantity above zero.');
  await drawer.getByRole('textbox', { name: 'Quantity to release' }).fill('1.2345');
  await drawer.getByRole('button', { name: 'Release' }).click();
  await expect(drawer).toContainText('Enter KG with at most 3 decimals.');
  await expect(page.getByRole('alertdialog')).toHaveCount(0);
  expect(calls).toHaveLength(0);
  await drawer.getByRole('textbox', { name: 'Quantity to release' }).fill('2000');
  await drawer.getByRole('button', { name: 'Release' }).click();
  await page
    .getByRole('alertdialog', { name: /^Release .+ at .+\?$/ })
    .getByRole('button', { name: 'Release' })
    .click();
  await expect(page.getByText('REL-P1-2026-0001 released, lot L2610-0001')).toBeVisible();
  expect(calls[0]!.body).toEqual({
    plantId: PLANT.id,
    itemId: COIL.id,
    lotId: BLOCKED.lotId,
    lines: [{ locationId: RACK.id, qty: '2000' }],
    note: null,
  });
});

test('navigation: a quality inspector reaches Incoming Release, and only the live Materials items', async ({ page }) => {
  // the prototype role "Quality Inspector" does not open Materials; the live permission does
  await page.addInitScript(() => window.localStorage.setItem('eora.prototype.role', 'quality-inspector'));
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['materials.incoming_release.view', 'materials.incoming_release.post'] } });
  await mockApi(page, '/query/inventory.stock?*', page1([]));
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/materials/incoming-release');
  await expect(page.getByRole('navigation', { name: 'Modules' }).getByRole('link', { name: 'Materials' })).toBeVisible();
  const menu = page.getByRole('navigation', { name: 'Materials menu' });
  await expect(menu.getByRole('link', { name: 'Incoming Release' })).toBeVisible();
  await expect(menu.getByRole('link', { name: 'RM Receipts' })).toHaveCount(0);
  await expect(menu.getByRole('link', { name: 'Material Issue' })).toHaveCount(0);
});

test('customer material: select an owner independently from the sender and keep the receipt usable at all supported widths', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['materials.receipt.view', 'materials.receipt.post', 'master.part.view'] } });
  await mockApi(page, '/query/inventory.receipts?*', page1([]));
  await mockApi(page, '/query/core.plants?*', page1([PLANT]));
  await mockApi(page, '/query/core.suppliers?*', page1([SUPPLIER]));
  await mockApi(page, '/query/core.customers?*', page1([{ id: ID(40), code: 'DPM', name: 'Customer DPM', status: 'ACTIVE', version: 1 }]));
  await mockApi(page, '/query/core.items?*', page1([COIL]));
  await mockApi(page, '/query/core.locations?*', page1([RACK]));
  const calls = await capture(page, '/inventory/receipts', { documentId: ID(50), docNo: 'RCV-P1-2026-0001', lotNo: 'RM-DPM-181126-0001', replayed: false });
  await page.goto('/materials/rm-receipts');
  await page.getByRole('button', { name: 'New receipt' }).click();
  const form = page.getByRole('form', { name: 'New receipt' });
  await choose(page, form.getByRole('combobox', { name: 'Plant' }), 'P1 · Plant 1');
  await choose(page, form.getByRole('combobox', { name: 'Supplier' }), 'SUP-STEEL · Steel service centre');
  await choose(page, form.getByRole('combobox', { name: 'Material owner' }), 'DPM · Customer DPM');
  await choose(page, form.getByRole('combobox', { name: 'Item' }), 'COIL-SPCC-12 · SPCC coil 1.2 mm (KG)');
  await choose(page, form.getByRole('combobox', { name: 'Put away at' }), 'P1 / RM-A01 · Coil rack A01');
  await form.getByRole('textbox', { name: 'Quantity' }).fill('100');
  for (const width of [1920, 1440, 1024, 768, 390, 375]) {
    await page.setViewportSize({ width, height: 900 });
    await expect(form.getByRole('combobox', { name: 'Material owner' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await axe(page);
  }
  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.screenshot({ path: '/tmp/eora-material-ownership-receipt.png', fullPage: true });
  await form.getByRole('button', { name: 'Post receipt' }).click();
  await page
    .getByRole('alertdialog', { name: /^(Receive .+ into stock|Post the receipt)\?$/ })
    .getByRole('button', { name: 'Post receipt' })
    .click();
  await expect(page.getByText('RCV-P1-2026-0001 posted, lot RM-DPM-181126-0001')).toBeVisible();
  expect(calls[0]!.body).toMatchObject({ supplierId: SUPPLIER.id, ownerCustomerId: ID(40), qty: '100' });
});

test('receipt item: typing searches the server one page at a time instead of loading every item', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['materials.receipt.view', 'materials.receipt.post', 'master.part.view'] } });
  await mockApi(page, '/query/inventory.receipts?*', page1([]));
  await mockApi(page, '/query/core.plants?*', page1([PLANT]));
  await mockApi(page, '/query/core.suppliers?*', page1([SUPPLIER]));
  await mockApi(page, '/query/core.customers?*', page1([]));
  await mockApi(page, '/query/core.locations?*', page1([RACK]));
  const SHEET = { ...COIL, id: ID(60), code: 'RM-SPC270D-0.6-300-420', name: 'SPC270D 0.6 x 300 x 420 (sheet)', baseUomCode: 'SHEET' };
  const searches: URLSearchParams[] = [];
  await page.route('**/api/v1/query/core.items?*', (route) => {
    const params = new URL(route.request().url()).searchParams;
    searches.push(params);
    const q = (params.get('q') ?? '').toUpperCase();
    const rows = [COIL, SHEET].filter((r) => !q || r.code.startsWith(q) || r.name.toUpperCase().includes(q));
    // the server knows 45 more items than this page holds when nothing is typed
    return route.fulfill({ json: { data: rows, meta: { ...META, total: q ? rows.length : 47 } } });
  });
  await page.goto('/materials/rm-receipts?new=1');
  const form = page.getByRole('form', { name: 'New receipt' });
  await form.getByRole('combobox', { name: 'Item' }).click();
  const search = page.getByRole('combobox', { name: 'Search Item' });
  await expect(search).toBeFocused();
  await expect(page.getByText('More match. Type more of the code or name to narrow the list.')).toBeVisible();
  await search.fill('spc270');
  await expect(page.getByRole('option')).toHaveCount(1);
  const last = searches.at(-1)!;
  expect(last.get('q')).toBe('spc270');
  expect(last.get('page[size]')).toBe('20');
  expect(last.getAll('filter[itemType][]')).toEqual(['RAW', 'CONSUMABLE']);
  // keyboard: Enter chooses the highlighted row and the trigger shows it
  await search.press('Enter');
  await expect(form.getByRole('combobox', { name: 'Item' })).toContainText('RM-SPC270D-0.6-300-420 · SPC270D 0.6 x 300 x 420 (sheet) (SHEET)');
  await form.getByRole('combobox', { name: 'Item' }).click();
  await page.getByRole('combobox', { name: 'Search Item' }).fill('nothing-like-this');
  await expect(page.getByText('Nothing matches "nothing-like-this".')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(form.getByRole('combobox', { name: 'Item' })).toBeFocused();
  await axe(page);
});

test('receipt item: rows of an earlier search cannot be chosen, and reopening retries a failed lookup', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['materials.receipt.view', 'materials.receipt.post', 'master.part.view'] } });
  await mockApi(page, '/query/inventory.receipts?*', page1([]));
  await mockApi(page, '/query/core.plants?*', page1([PLANT]));
  await mockApi(page, '/query/core.suppliers?*', page1([SUPPLIER]));
  await mockApi(page, '/query/core.customers?*', page1([]));
  await mockApi(page, '/query/core.locations?*', page1([RACK]));
  const SHEET = { ...COIL, id: ID(61), code: 'SHEET-SPCC-16', name: 'SPCC sheet 1.6 mm', baseUomCode: 'SHEET' };
  let down = true;
  await page.route('**/api/v1/query/core.items?*', async (route) => {
    if (down) return route.fulfill({ status: 503, json: { title: 'Service unavailable', status: 503 } });
    const q = (new URL(route.request().url()).searchParams.get('q') ?? '').toUpperCase();
    // the search for SHEET answers slowly: the earlier rows are still on screen meanwhile
    if (q) await new Promise((resolve) => setTimeout(resolve, 800));
    const rows = [COIL, SHEET].filter((r) => !q || r.code.startsWith(q));
    return route.fulfill({ json: { data: rows, meta: { ...META, total: rows.length } } });
  });
  await page.goto('/materials/rm-receipts?new=1');
  const form = page.getByRole('form', { name: 'New receipt' });
  const item = form.getByRole('combobox', { name: 'Item' });
  await item.click();
  await expect(page.getByText('The list could not be loaded. Close and open it again to retry.')).toBeVisible({ timeout: 15_000 });
  down = false;
  await page.keyboard.press('Escape');
  await item.click();
  await expect(page.getByRole('option')).toHaveCount(2);
  // typing SHEET while COIL is still the highlighted row of the earlier list: Enter must not pick COIL
  const search = page.getByRole('combobox', { name: 'Search Item' });
  await search.fill('SHEET');
  await search.press('Enter');
  await expect(item).toContainText('Select…');
  await expect(page.getByRole('option')).toHaveCount(1);
  await search.press('Enter');
  await expect(item).toContainText('SHEET-SPCC-16 · SPCC sheet 1.6 mm (SHEET)');
});
