import AxeBuilder from '@axe-core/playwright';
import { expect, mockApi, SESSION, test, type Page } from './fixtures';

/* A21 PR-1 (D-171, doc 57 §3): Inventory → Part Stock against a mocked API. */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-23T02:00:00Z', timezone: 'Asia/Jakarta' };
const list = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;

const PART = {
  id: ID(1),
  itemId: ID(2),
  plantId: ID(3),
  plantCode: 'P1',
  code: 'DEMO001',
  name: 'BRACKET FRONT',
  partNo: '11111-22J00',
  customerCodes: 'OEM-A',
  spec: 'SPCC 1.4 x 250 x 1219 (sheet)',
  uomCode: 'PCS',
  materialCount: 1,
  materialShared: true,
  materialUom: 'SHEET',
  rmQty: 40,
  estimatedPcs: 240,
  atProductionQty: 10,
  pendingQc: 120,
  qcReleased: 0,
  onHold: 0,
  inRepair: 5,
  fg: 300,
  version: 1,
};
const DEMAND = { kanbanToday: 500, deliveredToday: 200, remainingToday: 300, overdue: 0, shortForKanban: false };
const TWO = {
  ...PART,
  id: ID(4),
  itemId: ID(5),
  code: 'DEMO002',
  name: 'BRACKET REAR',
  partNo: null,
  spec: 'Coil + Nut',
  materialCount: 2,
  materialShared: false,
  materialUom: null,
  rmQty: null,
  atProductionQty: null,
  estimatedPcs: null,
};

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('part stock: the whole part and its kanban in one row; opening it shows its lots', async ({ page }) => {
  await mockApi(page, '/query/core.plants?*', list([]));
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['inventory.stock.view', 'demand.sales_order.view'] } });
  await mockApi(
    page,
    '/query/inventory.part_stock_demand?*',
    list([
      { ...PART, ...DEMAND },
      { ...TWO, ...DEMAND },
    ]),
  );
  await mockApi(page, '/query/inventory.part_stock?*', list([]));
  await mockApi(page, '/query/inventory.stock?*', list([]));
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/inventory/part-stock');
  await expect(page.getByRole('heading', { level: 1, name: 'Part Stock' })).toBeVisible();
  const table = page.getByRole('table', { name: 'Part Stock' });
  const row = table.getByRole('row', { name: /DEMO001/ });
  for (const text of ['BRACKET FRONT', '11111-22J00', 'OEM-A', 'SPCC 1.4 x 250 x 1219', '40 SHEET', 'shared', '240', '120', '5', '300', '500', '200'])
    await expect(row).toContainText(text);
  // two materials have no single quantity, and an unknown estimate is not zero
  const two = table.getByRole('row', { name: /DEMO002/ });
  await expect(two).toContainText('2 materials');
  await expect(two).toContainText('—');
  // no part has pieces between two processes: no column for them
  await expect(table.getByRole('columnheader', { name: 'Semi-finished' })).toHaveCount(0);
  await axe(page);

  const asked = page.waitForRequest((r) => r.url().includes('inventory.part_stock_demand') && r.url().includes('q=1.4x250'));
  await page.getByRole('searchbox').or(page.getByPlaceholder('Search part, part no., ID or material…')).first().fill('1.4x250');
  await asked;

  const lots = page.waitForRequest((r) => r.url().includes('/query/inventory.stock?'));
  await page.getByRole('button', { name: /Open DEMO001/ }).click();
  expect(decodeURIComponent((await lots).url())).toContain(`q=${PART.code}`);
});

test('part stock without demand permission reads the list without kanban, on a phone too', async ({ page }) => {
  await mockApi(page, '/query/core.plants?*', list([]));
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['inventory.stock.view'] } });
  await mockApi(page, '/query/inventory.part_stock?*', list([PART]));
  const asked: string[] = [];
  page.on('request', (r) => asked.push(r.url()));
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/inventory/part-stock');
  await expect(page.getByText('BRACKET FRONT').first()).toBeVisible();
  await expect(page.getByText('Kanban today')).toHaveCount(0);
  expect(asked.some((u) => u.includes('part_stock_demand'))).toBe(false);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await axe(page);
});

test('pieces between two processes have their own column, per process, apart from FG', async ({ page }) => {
  await mockApi(page, '/query/core.plants?*', list([]));
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['inventory.stock.view'] } });
  await mockApi(
    page,
    '/query/inventory.part_stock?*',
    list([
      {
        ...PART,
        semiFinishedQty: 1250,
        semiFinishedSteps: [
          { step: 'BEND', rackQty: 0, lineQty: 50 },
          { step: 'BLANK', rackQty: 1200, lineQty: 0 },
        ],
      },
    ]),
  );
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/inventory/part-stock');
  const table = page.getByRole('table', { name: 'Part Stock' });
  await expect(table.getByRole('columnheader', { name: 'Semi-finished' })).toBeVisible();
  await expect(table.getByRole('row', { name: /DEMO001/ })).toContainText('BEND 50 (50 at the line), BLANK 1,200');
  await axe(page);
});
