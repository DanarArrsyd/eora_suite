import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, problem, SESSION, test, type Page } from './fixtures';

/* A22 (D-173 (7), doc 58 P-16): Production → Count Differences against a mocked API. */

const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-25T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const VIEW = ['production.run.view', 'production.posting.create'];
const ROW = {
  id: ID(1),
  version: 3,
  code: 'PRD-P1-2026-0005',
  date: '2026-12-24',
  plantId: ID(2),
  plantCode: 'P1',
  itemId: ID(3),
  itemCode: 'DMO001',
  itemName: 'BRACKET FRONT',
  processName: 'Bending',
  workCenterCode: 'BND-01',
  workOrderId: ID(4),
  workOrderCode: 'WO-P1-2026-0001',
  documentCode: 'PRD-P1-2026-0005',
  lotNo: 'L2612-0009',
  qty: '50',
  uomCode: 'PCS',
  cause: null as string | null,
  causeMissing: true,
  note: null as string | null,
  countedByName: 'Production lead',
  causeByName: null as string | null,
};

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}
async function setup(page: Page, permissions: string[], locale = 'en') {
  const state = { row: ROW, sent: [] as { match: string | undefined; body: unknown }[], answer: { status: 200, json: { data: {} } as unknown } };
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, user: { ...SESSION.user, locale }, permissions } });
  await mockApi(page, '/query/production.count_differences?*', () => page1([state.row]));
  await page.route('**/api/v1/production/count-differences/**', (route) => {
    state.sent.push({ match: route.request().headers()['if-match'], body: route.request().postDataJSON() });
    return route.fulfill({
      status: state.answer.status,
      contentType: state.answer.status < 300 ? 'application/json' : 'application/problem+json',
      body: JSON.stringify(state.answer.json),
    });
  });
  return state;
}

test('a difference shows its date and no reason yet; the leader fills it in, the quantity stays', async ({ page }) => {
  const s = await setup(page, [...VIEW, 'production.posting.post']);
  await page.setViewportSize({ width: 1440, height: 900 });
  const asked = page.waitForRequest((r) => decodeURIComponent(r.url()).includes('filter[causeMissing]=true'));
  await page.goto('/production/count-differences');
  await expect(page.getByRole('heading', { level: 1, name: 'Count Differences' })).toBeVisible();
  // from the menu: only what still needs a reason
  await expect(page).toHaveURL(/f\.causeMissing=true/);
  await asked;
  await expect(page.getByRole('button', { name: 'Clear all' })).toBeVisible();
  const table = page.getByRole('table', { name: 'Count Differences' });
  await expect(table).toContainText('Bending');
  await expect(table).toContainText('50 PCS');
  await expect(table).toContainText('Not filled in yet');
  await expect(table.getByRole('columnheader', { name: 'Date' })).toBeVisible();
  await expect(table.getByRole('columnheader', { name: /age/i })).toHaveCount(0);
  await axe(page);
  await page.getByRole('button', { name: /^Fill in the reason/ }).click();
  const drawer = page.getByRole('dialog');
  await choose(page, drawer.getByRole('combobox', { name: 'Reason' }), 'NG not recorded');
  await drawer.getByRole('textbox', { name: 'Note' }).fill('Red bin');
  await axe(page);
  s.answer = problem(412, 'VERSION_CONFLICT', 'Someone else changed this record.');
  await drawer.getByRole('button', { name: 'Fill in the reason' }).click();
  await expect(drawer).toBeVisible();
  await expect.poll(() => s.sent).toEqual([{ match: '"3"', body: { cause: 'NG_NOT_RECORDED', note: 'Red bin' } }]);
});

test('Indonesian on a phone; a reader sees the list and fills in nothing', async ({ page }) => {
  await setup(page, VIEW, 'id');
  await page.setViewportSize({ width: 375, height: 800 });
  await page.goto('/production/count-differences');
  await expect(page.getByRole('heading', { level: 1, name: 'Selisih Hitung' })).toBeVisible();
  await expect(page.getByText('BRACKET FRONT').first()).toBeVisible();
  await expect(page.getByText('24 Dec 2026').first()).toBeVisible();
  await expect(page.getByText('Belum diisi').first()).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await axe(page);
  // the action is there, and says who may use it
  await page.getByRole('button', { name: /^Isi alasan/ }).click();
  await expect(page.getByText('Production leader yang mengisi alasannya.').first()).toBeVisible();
});
