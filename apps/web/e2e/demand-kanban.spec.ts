import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, problem, SESSION, test, type Page } from './fixtures';

/** A21 PR-3 (D-171, doc 57 §4): the kanban table, typed or pasted from Excel. The server is mocked; KanbanTest covers it. */
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const META = { page: { number: 1, size: 200 }, asOf: '2026-12-23T02:00:00Z', timezone: 'Asia/Jakarta' };
const list = (data: unknown[]) => ({ status: 200, json: { data, meta: { ...META, total: data.length } } });
const DLV = ['demand.sales_order.view', 'demand.sales_order.create', 'demand.sales_order.post', 'master.part.view'];
const line = (n: number, name: string, part: string, days: [string, string, string][], over: object = {}) => ({
  lineId: ID(n),
  orderId: ID(100),
  orderCode: 'SO-P1-2026-0001',
  customerId: ID(50),
  customerCode: 'OEM-A',
  customerItemId: ID(n + 20),
  customerPartNo: part,
  itemId: ID(n + 40),
  itemCode: `DMO00${n}`,
  itemName: name,
  spec: 'SPCC270C 1.4 x 250 x 1219',
  uomCode: 'PCS',
  uomDecimals: 0,
  customerPoNo: 'PO-1',
  customerPoLine: part,
  days: days.map(([date, qty, deliveredQty]) => ({ date, qty, deliveredQty })),
  ...over,
});
const ROWS = [
  line(1, 'BRACKET FRONT', '11111-22J00', [
    ['2026-12-22', '100', '100'],
    ['2026-12-23', '500', '200'],
  ]),
  line(2, 'BRACKET REAR', '11111-33J00', []),
];
const PARTS = [
  ...ROWS.map((r) => ({
    id: r.customerItemId,
    customerId: ID(50),
    customerCode: 'OEM-A',
    code: r.customerPartNo,
    itemId: r.itemId,
    itemCode: r.itemCode,
    itemName: r.itemName,
  })),
  { id: ID(29), customerId: ID(50), customerCode: 'OEM-A', code: '11111-99J00', itemId: ID(49), itemCode: 'DMO009', itemName: 'STAY CENTER' },
];

async function setup(page: Page, { permissions = DLV, rows = ROWS as unknown[], locale = 'en' } = {}) {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, user: { ...SESSION.user, locale }, permissions } });
  await mockApi(page, '/query/core.customers?*', list([{ id: ID(50), code: 'OEM-A', name: 'Customer A' }]));
  await mockApi(page, '/query/core.customer_items?*', list(PARTS));
  const saves: { reason?: string; rows: unknown[] }[] = [];
  let answer: { status: number; json?: unknown } = { status: 200, json: { data: { added: 1, revised: 1, cancelled: 0, ordersCreated: [] } } };
  await page.route(/\/api\/v1\/demand\/kanban(\?.*)?$/, (route) => {
    if (route.request().method() === 'POST') {
      saves.push(route.request().postDataJSON() as { rows: unknown[] });
      return route.fulfill({
        status: answer.status,
        json: answer.json,
        headers: { 'content-type': answer.status === 200 ? 'application/json' : 'application/problem+json' },
      });
    }
    const month = new URL(route.request().url()).searchParams.get('month');
    return route.fulfill({ status: 200, json: { data: { month, plantToday: '2026-12-23', truncated: false, rows: month === '2026-12' ? rows : [] } } });
  });
  return { saves, reply: (r: typeof answer) => (answer = r), change: (next: unknown[]) => (rows = next) };
}

async function axe(page: Page) {
  await page.waitForTimeout(250);
  // a button that was just enabled still fades to its colour on a busy machine
  await page.evaluate(() => Promise.race([Promise.allSettled(document.getAnimations().map((x) => x.finished)), new Promise((done) => setTimeout(done, 3000))]));
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

const URL_DEC = '/demand/kanban?month=2026-12';
const cell = (page: Page, part: string, day: string) => page.getByRole('textbox', { name: new RegExp(`^${part} PO-\\S+, ${day} Dec 2026`) });

test('typing: past days are read only, a firm change asks one reason, everything goes in one save', async ({ page }) => {
  const { saves } = await setup(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(URL_DEC);
  await expect(page.getByRole('heading', { level: 1, name: 'Kanban' })).toBeVisible();
  await expect(cell(page, 'BRACKET FRONT', '22')).toHaveCount(0);
  await expect(cell(page, 'BRACKET FRONT', '23')).toHaveValue('500');
  await expect(cell(page, 'BRACKET FRONT', '23')).toHaveAccessibleName(/200 delivered/);
  // it opens at today, with the part's name and number still in view
  await expect(cell(page, 'BRACKET FRONT', '23')).toBeInViewport();
  await expect(page.getByRole('rowheader', { name: 'BRACKET FRONT' })).toBeInViewport();
  await axe(page);

  await cell(page, 'BRACKET FRONT', '23').fill('400');
  await page.keyboard.press('Enter');
  await expect(cell(page, 'BRACKET REAR', '23')).toBeFocused();
  await cell(page, 'BRACKET REAR', '24').fill('60');
  await expect(page.getByText('2 unsaved changes')).toBeVisible();
  const row = page.getByRole('row', { name: /BRACKET FRONT/ });
  await expect(row.getByRole('cell').nth(-3)).toHaveText('500'); // 100 + 400
  await expect(row.getByRole('cell').nth(-1)).toHaveText('200');

  await page.getByRole('button', { name: 'Save', exact: true }).click();
  const dialog = page.getByRole('alertdialog', { name: 'Save 2 changes to the kanban?' });
  await dialog.getByRole('textbox', { name: 'Reason' }).fill('Customer revised');
  await dialog.getByRole('button', { name: 'Save' }).click();
  await expect(page.getByText('Kanban saved: 1 added, 1 changed').first()).toBeVisible();
  expect(saves).toEqual([
    {
      plantId: SESSION.activePlantId,
      reason: 'Customer revised',
      rows: [
        { lineId: ID(1), cells: [{ date: '2026-12-23', was: '500', qty: '400' }] },
        { lineId: ID(2), cells: [{ date: '2026-12-24', was: '0', qty: '60' }] },
      ],
    },
  ]);
  await expect(page.getByText(/unsaved change/)).toHaveCount(0);
});

test('refusals stand in their cells, and unsaved cells are asked about before leaving', async ({ page }) => {
  const { saves, reply, change } = await setup(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(URL_DEC);
  await cell(page, 'BRACKET REAR', '24').fill('1.5');
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(cell(page, 'BRACKET REAR', '24')).toHaveAttribute('aria-invalid', 'true');
  expect(saves).toHaveLength(0);

  await cell(page, 'BRACKET REAR', '24').fill('15');
  await expect(cell(page, 'BRACKET REAR', '24')).not.toHaveAttribute('aria-invalid');
  reply(
    problem(422, 'VALIDATION_FAILED', 'The request is not valid', {
      errors: { 'rows.0.cells.0.qty': ['Finished goods are allocated or picked for this day. Release them first.'] },
    }),
  );
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'nothing was saved' })).toContainText(
    'BRACKET REAR 11111-33J00, 24 Dec 2026: Finished goods are allocated',
  );
  await expect(cell(page, 'BRACKET REAR', '24')).toHaveValue('15');

  reply(problem(409, 'KANBAN_CHANGED', 'Kanban changed meanwhile', { detail: 'The kanban of 2026-12-24 is now 9.' }));
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  change([ROWS[0], line(2, 'BRACKET REAR', '11111-33J00', [['2026-12-24', '9', '0']])]);
  await page.getByRole('button', { name: 'Load again' }).click();
  // what someone else saved is shown, and is replaced only after the user says so
  await expect(page.getByText('1 day was changed by someone else')).toBeVisible();
  await expect(page.getByText('BRACKET REAR 11111-33J00, 24 Dec 2026: now 9')).toBeVisible();
  await expect(cell(page, 'BRACKET REAR', '24')).toHaveValue('15');
  await expect(page.getByRole('button', { name: 'Save', exact: true })).toBeDisabled();
  await page.getByRole('button', { name: 'Keep my quantities' }).click();
  await expect(page.getByRole('button', { name: 'Save', exact: true })).toBeEnabled();

  await page.getByRole('button', { name: 'Next month' }).click();
  await page
    .getByRole('alertdialog')
    .getByRole('button', { name: /Discard/ })
    .click();
  await expect(page).toHaveURL(/month=2027-01/);
  await expect(page.getByText('No kanban yet in this month')).toBeVisible();
});

test('adding a part asks its PO once; the new row is saved by part and PO', async ({ page }) => {
  const { saves, reply } = await setup(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`${URL_DEC}&customer=${ID(50)}`);
  await page.getByRole('button', { name: 'Add part' }).click();
  const dialog = page.getByRole('dialog', { name: 'Add part' });
  await choose(page, dialog.getByRole('combobox', { name: /^Part/ }), /BRACKET FRONT/);
  await dialog.getByLabel(/^Customer PO number/).fill('po-1');
  await expect(dialog.getByText('This part and PO are already in the table.')).toBeVisible();
  await choose(page, dialog.getByRole('combobox', { name: /^Part/ }), /STAY CENTER/);
  await dialog.getByLabel(/^Customer PO number/).fill('PO-9');
  await axe(page);
  await dialog.getByRole('button', { name: 'Add part' }).click();
  await cell(page, 'STAY CENTER', '28').fill('70');
  reply({ status: 200, json: { data: { added: 1, revised: 0, cancelled: 0, ordersCreated: ['SO-P1-2026-0002'] } } });
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(page.getByText('New sales orders: SO-P1-2026-0002').first()).toBeVisible();
  expect(saves[0]!.rows).toEqual([{ customerItemId: ID(29), customerPoNo: 'PO-9', cells: [{ date: '2026-12-28', was: '0', qty: '70' }] }]);
});

test('paste from Excel: a preview names what cannot be placed; the rest becomes unsaved cells', async ({ page }) => {
  const { saves } = await setup(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(URL_DEC);
  await page.getByRole('button', { name: 'Paste from Excel' }).click();
  const dialog = page.getByRole('dialog', { name: 'Paste from Excel' });
  await choose(page, dialog.getByRole('combobox', { name: /^Customer/ }), /OEM-A/);
  const area = dialog.getByRole('textbox', { name: 'Cells copied from Excel' });
  const sheet = (...rows: string[]) => ['CUST\tID PART\tPART NAME\tPART NO\tKanban Harian', '\t\t\t\t22\t23\t24\t25', ...rows].join('\n');
  await area.fill('BRACKET\t5');
  await expect(dialog.getByText('No PART NO heading was found.')).toBeVisible();
  await area.fill(sheet('OEM\tX\tSOMETHING\tNOPE\t\t5', 'OEM\tDMO001\tBRACKET FRONT\t11111-22J00\t90\t\t1,000\t'));
  await expect(dialog.getByRole('row', { name: /NOPE/ })).toContainText('Part no. unknown for this customer');
  await expect(dialog.getByRole('button', { name: 'Use in the table' })).toBeDisabled();

  await area.fill(sheet('OEM\tDMO001\tBRACKET FRONT\t11111-22J00\t90\t\t1,000\t', 'OEM\tDMO009\tSTAY CENTER\t11111-99J00\t\t30\t\t'));
  await expect(dialog.getByRole('row', { name: /STAY CENTER/ })).toContainText('No PO yet');
  await dialog.getByLabel('PO number for this paste').fill('PO-1');
  await expect(dialog.getByRole('row', { name: /STAY CENTER/ })).toContainText('PO-1 (new PO)');
  await expect(dialog.getByRole('row', { name: /BRACKET FRONT/ })).toContainText('1 day changed');
  await expect(dialog.getByText(/1 day has a kanban here but nothing in the paste/)).toBeVisible();
  await expect(dialog.getByText(/1 past day differs/)).toBeVisible();
  await axe(page);
  await dialog.getByRole('button', { name: 'Use in the table' }).click();
  await expect(cell(page, 'BRACKET FRONT', '24')).toHaveValue('1000');
  await expect(cell(page, 'BRACKET FRONT', '23')).toHaveValue('500');
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(page.getByText(/Kanban saved/).first()).toBeVisible();
  expect(saves[0]!.rows).toEqual([
    { customerItemId: ID(29), customerPoNo: 'PO-1', cells: [{ date: '2026-12-23', was: '0', qty: '30' }] },
    { lineId: ID(1), cells: [{ date: '2026-12-24', was: '0', qty: '1000' }] },
  ]);
});

test('the planner reads the kanban and changes nothing; search finds a part by its material', async ({ page }) => {
  await setup(page, {
    permissions: ['demand.sales_order.view', 'planning.mps.create'],
    rows: [...ROWS, line(3, 'PLATE', '22222-11J00', [], { spec: 'SPHC 2.0' })],
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(URL_DEC);
  const table = page.getByRole('table', { name: 'Kanban' });
  await expect(table.getByRole('rowheader')).toHaveCount(3);
  await expect(table.getByRole('textbox')).toHaveCount(0);
  for (const name of ['Save', 'Add part', 'Paste from Excel']) await expect(page.getByRole('button', { name, exact: true })).toHaveCount(0);
  await page.getByRole('searchbox').fill('sphc');
  await expect(table.getByRole('rowheader')).toHaveText(['PLATE']);
  await expect(page.getByRole('navigation', { name: 'Daily Work menu' }).getByRole('link', { name: 'Kanban' })).toHaveAttribute('aria-current', 'page');
});

for (const width of [1920, 1440, 1024, 768, 390, 375]) {
  test(`kanban in Indonesian without sideways page scroll @${width}`, async ({ page }) => {
    const { saves } = await setup(page, { locale: 'id' });
    await page.setViewportSize({ width, height: 800 });
    await page.goto(URL_DEC);
    await expect(cell(page, 'BRACKET FRONT', '23')).toHaveValue('500');
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    await axe(page);
    if (width >= 768) return;
    // a phone works one day at a time
    await page.getByRole('button', { name: 'Hari berikutnya' }).click();
    await cell(page, 'BRACKET REAR', '24').fill('25');
    await page.getByRole('button', { name: 'Simpan', exact: true }).click();
    await expect(page.getByText(/Kanban tersimpan/).first()).toBeVisible();
    expect(saves[0]!.rows).toEqual([{ lineId: ID(2), cells: [{ date: '2026-12-24', was: '0', qty: '25' }] }]);
  });
}

test('cells are locked while a save is running, so nothing typed meanwhile is lost', async ({ page }) => {
  await setup(page);
  let release = () => {};
  const held = new Promise<void>((done) => (release = done));
  await page.route(/\/api\/v1\/demand\/kanban$/, async (route) => {
    await held;
    await route.fulfill({ status: 200, json: { data: { added: 1, revised: 0, cancelled: 0, ordersCreated: [] } } });
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(URL_DEC);
  await cell(page, 'BRACKET REAR', '24').fill('60');
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(cell(page, 'BRACKET REAR', '25')).not.toBeEditable();
  await expect(page.getByRole('button', { name: 'Paste from Excel' })).toBeDisabled();
  release();
  await expect(page.getByText(/Kanban saved/).first()).toBeVisible();
  await expect(cell(page, 'BRACKET REAR', '25')).toBeEditable();
});
