import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, problem, SESSION, test, type Page } from './fixtures';

/** A21 PR-4 (D-171, doc 57 §5): the kanban due shipped in one act. The server is mocked; DirectShipmentTest covers it. */
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const FGW = ['delivery.shipment.view', 'delivery.shipment.post'];
const line = (n: number, name: string, item: number, day: string, left: string, held: unknown[] = []) => ({
  scheduleLineId: ID(n),
  soNo: 'SO-P1-2026-0001',
  customerPoNo: `PO-${n}`,
  customerPartNo: `11111-2${item}J00`,
  itemId: ID(item + 40),
  itemCode: `DMO00${item}`,
  itemName: name,
  requirementDate: day,
  requiredQty: left,
  deliveredQty: '0',
  outstandingQty: left,
  uomCode: 'PCS',
  uomDecimals: 0,
  held,
});
const rack = (n: number, item: number, lot: string, freeQty: string) => ({
  stockLineId: ID(n),
  itemId: ID(item + 40),
  locationCode: 'FG-01',
  lotNo: lot,
  freeQty,
});
const LINES = [line(1, 'BRACKET FRONT', 1, '2026-12-22', '80'), line(2, 'BRACKET FRONT', 1, '2026-12-23', '50'), line(3, 'STAY CENTER', 2, '2026-12-23', '30')];
const STOCK = [rack(101, 1, 'L2612-0001', '90'), rack(102, 1, 'L2612-0002', '20')];
const A = { id: ID(70), code: 'OEM-A', name: 'Sample customer A', lines: 3, lateLines: 1 };
const B = { id: ID(71), code: 'OEM-B', name: 'Sample customer B', lines: 1, lateLines: 0 };

async function setup(page: Page, { customers = [A, B], lines = LINES as unknown[], permissions = FGW, locale = 'en' } = {}) {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, user: { ...SESSION.user, locale }, permissions } });
  const asked: string[] = [];
  const posts: { key: string | undefined; body: Record<string, unknown> }[] = [];
  let answer: { status: number; json?: unknown } = {
    status: 201,
    json: { data: { documentId: ID(900), docNo: 'SHP-P1-2026-0007', pickNo: 'PCK-P1-2026-0009', replayed: false } },
  };
  let stock = STOCK;
  await page.route(/\/api\/v1\/delivery\/due\?/, (route) => {
    const query = new URL(route.request().url()).searchParams;
    asked.push(`${query.get('date')} ${query.get('customerId') ?? '-'}`);
    const who = query.get('customerId');
    return route.fulfill({
      status: 200,
      json: { data: { plantToday: '2026-12-23', customers, truncated: false, lines: who === A.id ? lines : [], stock: who === A.id ? stock : [] } },
    });
  });
  await page.route(/\/api\/v1\/delivery\/direct-shipments$/, (route) => {
    posts.push({ key: route.request().headers()['idempotency-key'], body: route.request().postDataJSON() as Record<string, unknown> });
    return route.fulfill({
      status: answer.status,
      json: answer.json,
      headers: { 'content-type': answer.status < 300 ? 'application/json' : 'application/problem+json' },
    });
  });
  return { asked, posts, reply: (r: typeof answer) => (answer = r), restock: (s: typeof STOCK) => (stock = s) };
}

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}
const URL_A = `/delivery/ship?date=2026-12-23&customer=${A.id}`;
const qty = (page: Page, part: string) => page.getByRole('textbox', { name: `Ship ${part}`, exact: true });

test('proposes the oldest lots once, lets the user correct them, and ships in one act', async ({ page }) => {
  const { posts } = await setup(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/delivery/ship?date=2026-12-23');
  await choose(page, page.getByRole('combobox', { name: 'Customer' }), 'OEM-A · Sample customer A (3, 1 late)');
  await expect(page).toHaveURL(new RegExp(`customer=${A.id}`));
  // 110 pieces for 80 late and 50 of today: the late one is served in full, the other gets the rest
  await expect(qty(page, 'BRACKET FRONT PO-1, 22 Dec 2026')).toHaveValue('80');
  await expect(qty(page, 'BRACKET FRONT PO-2, 23 Dec 2026')).toHaveValue('30');
  await expect(qty(page, 'STAY CENTER PO-3, 23 Dec 2026')).toHaveValue('');
  const table = page.getByRole('table', { name: 'Due deliveries' });
  await expect(table.getByRole('row', { name: /PO-1/ })).toContainText('Late');
  await expect(table.getByRole('row', { name: /STAY CENTER/ })).toContainText('No FG');
  await expect(page.getByText('2 deliveries, 110 PCS')).toBeVisible();
  await axe(page);

  await qty(page, 'BRACKET FRONT PO-2, 23 Dec 2026').fill('60');
  await expect(page.getByText('More than is left to ship.')).toBeVisible();
  await qty(page, 'BRACKET FRONT PO-2, 23 Dec 2026').fill('40');
  await expect(page.getByText('Not enough FG.')).toBeVisible();
  await page.getByRole('main').getByRole('button', { name: 'Ship', exact: true }).click();
  await expect(page.getByRole('main').getByRole('alert')).toContainText('Correct the marked quantities first.');
  // fewer of the late one leave more of the old lot for the next
  await qty(page, 'BRACKET FRONT PO-1, 22 Dec 2026').fill('60');
  await expect(page.getByText('Not enough FG.')).toHaveCount(0);
  await page.getByRole('button', { name: 'Lots of BRACKET FRONT PO-2, 23 Dec 2026' }).click();
  await expect(page.getByRole('textbox', { name: 'Quantity from L2612-0001 at FG-01' })).toHaveValue('30');
  await expect(page.getByRole('textbox', { name: 'Quantity from L2612-0002 at FG-01' })).toHaveValue('10');
  await page.getByRole('textbox', { name: 'Quantity from L2612-0002 at FG-01' }).fill('20');
  await page.getByRole('textbox', { name: 'Quantity from L2612-0001 at FG-01' }).fill('25');
  await expect(qty(page, 'BRACKET FRONT PO-2, 23 Dec 2026')).toHaveValue('45');
  await axe(page);

  await page.getByRole('textbox', { name: 'Vehicle number' }).fill('B 1234 XY');
  await page.getByRole('textbox', { name: 'Driver' }).fill('Budi');
  await page.getByRole('main').getByRole('button', { name: 'Ship', exact: true }).click();
  const dialog = page.getByRole('alertdialog', { name: 'Ship 2 deliveries to OEM-A?' });
  await expect(dialog).toContainText('105 PCS on B 1234 XY');
  await dialog.getByRole('button', { name: 'Ship' }).click();
  await expect(page.getByText('SHP-P1-2026-0007 shipped')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Open the shipment' })).toHaveAttribute('href', '/delivery/shipments?q=SHP-P1-2026-0007');
  expect(posts).toHaveLength(1);
  expect(posts[0]!.key).toMatch(/^dir-/);
  expect(posts[0]!.body).toEqual({
    plantId: SESSION.activePlantId,
    customerId: A.id,
    vehicleNo: 'B 1234 XY',
    driverName: 'Budi',
    note: null,
    lines: [
      { scheduleLineId: ID(1), stock: [{ stockLineId: ID(101), qty: '60' }] },
      {
        scheduleLineId: ID(2),
        stock: [
          { stockLineId: ID(101), qty: '25' },
          { stockLineId: ID(102), qty: '20' },
        ],
      },
    ],
  });
});

test('a refusal names the part, keeps what was entered and shows the stock there is now; a retry keeps its key', async ({ page }) => {
  const { posts, reply, restock } = await setup(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(URL_A);
  await qty(page, 'BRACKET FRONT PO-1, 22 Dec 2026').fill('70');
  const ship = async () => {
    await page.getByRole('main').getByRole('button', { name: 'Ship', exact: true }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Ship' }).click();
  };
  reply(problem(503, 'RETRYABLE_CONFLICT', 'Busy'));
  await ship();
  await expect(page.getByRole('main').getByRole('alert')).toBeVisible();
  // the answer may be lost although the shipment was posted
  await expect(page.getByText('The answer did not arrive; the shipment may have been posted.')).toBeVisible();
  restock([rack(101, 1, 'L2612-0001', '40')]);
  reply(problem(422, 'VALIDATION_FAILED', 'The request is not valid', { errors: { 'lines.0.stock.0.qty': ['Only 40 PCS is available for it there.'] } }));
  await ship();
  await expect(page.getByRole('main').getByRole('alert')).toContainText('BRACKET FRONT PO-1, 22 Dec 2026: Only 40 PCS is available for it there.');
  await expect(qty(page, 'BRACKET FRONT PO-1, 22 Dec 2026')).toHaveValue('70');
  await expect(page.getByText('Not enough FG.')).toBeVisible();
  expect(posts[0]!.key).toBe(posts[1]!.key);
  await qty(page, 'BRACKET FRONT PO-1, 22 Dec 2026').fill('40');
  reply(problem(409, 'IDEMPOTENCY_KEY_REUSED', 'Idempotency key reused'));
  await ship();
  await expect(page.getByRole('main').getByRole('alert')).toContainText('An earlier try was already posted.');
});

test('a lot typed as zero is left out, and its delivery with it', async ({ page }) => {
  const { posts } = await setup(page, { customers: [A], lines: LINES.slice(0, 2) });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(URL_A);
  await page.getByRole('button', { name: 'Lots of BRACKET FRONT PO-2, 23 Dec 2026' }).click();
  await page.getByRole('textbox', { name: 'Quantity from L2612-0001 at FG-01' }).fill('0');
  await page.getByRole('textbox', { name: 'Quantity from L2612-0002 at FG-01' }).fill('0');
  await expect(page.getByText('1 delivery, 80 PCS')).toBeVisible();
  await page.getByRole('main').getByRole('button', { name: 'Ship', exact: true }).click();
  await page.getByRole('alertdialog', { name: 'Ship 1 delivery to OEM-A?' }).getByRole('button', { name: 'Ship' }).click();
  await expect(page.getByText('SHP-P1-2026-0007 shipped')).toBeVisible();
  expect(posts[0]!.body.lines).toEqual([{ scheduleLineId: ID(1), stock: [{ stockLineId: ID(101), qty: '80' }] }]);
});

test('two days of one part on the same PO are told apart by their day', async ({ page }) => {
  await setup(page, { customers: [A], lines: [LINES[0], { ...LINES[1]!, customerPoNo: 'PO-1' }] });
  await page.goto(URL_A);
  await expect(qty(page, 'BRACKET FRONT PO-1, 22 Dec 2026')).toHaveValue('80');
  await expect(qty(page, 'BRACKET FRONT PO-1, 23 Dec 2026')).toHaveValue('30');
  await expect(page.getByRole('button', { name: 'Lots of BRACKET FRONT PO-1, 23 Dec 2026' })).toHaveCount(1);
});

test('goes straight to the only customer; staged goods leave first; a reader ships nothing', async ({ page }) => {
  const held = [{ stockLineId: ID(201), staged: true, locationCode: 'STG-01', lotNo: 'L2612-0009', qty: '20' }];
  await setup(page, {
    customers: [A],
    lines: [line(1, 'BRACKET FRONT', 1, '2026-12-23', '30', held)],
    permissions: ['delivery.shipment.view', 'core.audit.view'],
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/delivery/ship?date=2026-12-23');
  await expect(page).toHaveURL(new RegExp(`customer=${A.id}`));
  await page.getByRole('button', { name: 'Lots of BRACKET FRONT PO-1, 23 Dec 2026' }).click();
  const lots = page.getByRole('list', { name: 'Lots of BRACKET FRONT PO-1, 23 Dec 2026' }).getByRole('listitem');
  await expect(lots).toHaveCount(3);
  await expect(lots.first()).toContainText('L2612-0009 · STG-01 (staged) · 20 there');
  await expect(page.getByRole('textbox')).toHaveCount(0);
  await expect(page.getByRole('main').getByRole('button', { name: 'Ship', exact: true })).toHaveCount(0);
});

for (const width of [1920, 1440, 1024, 768, 390, 375]) {
  test(`Kirim in Indonesian without sideways page scroll @${width}`, async ({ page }) => {
    const { posts } = await setup(page, { locale: 'id', customers: [A] });
    await page.setViewportSize({ width, height: 800 });
    await page.goto(URL_A);
    await expect(page.getByRole('heading', { level: 1, name: 'Kirim' })).toBeVisible();
    const first = page.getByRole('textbox', { name: 'Kirim BRACKET FRONT PO-1, 22 Dec 2026', exact: true });
    await expect(first).toHaveValue('80');
    await page.getByRole('button', { name: 'Lot BRACKET FRONT PO-1, 22 Dec 2026' }).click();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    await axe(page);
    if (width >= 768) return;
    await page.getByRole('main').getByRole('button', { name: 'Kirim', exact: true }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Kirim' }).click();
    await expect(page.getByText(/SHP-P1-2026-0007/).first()).toBeVisible();
    expect(posts).toHaveLength(1);
  });
}
