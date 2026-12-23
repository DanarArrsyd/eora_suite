import AxeBuilder from '@axe-core/playwright';
import { expect, mockApi, SESSION, test, type Page } from './fixtures';

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => v.id)).toEqual([]);
}

/** A21 PR-2 (D-171, doc 57): daily menus first, every other page under Advanced, addresses unchanged. */
test('home opens the eight daily menus; the rest is one step away under Advanced', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/');
  await expect(page).toHaveURL(/\/daily$/);
  await expect(page.getByRole('heading', { level: 1, name: 'Daily Work' })).toBeVisible();
  const daily = page.getByRole('navigation', { name: 'Daily Work menu' });
  const names = ['Part Stock', 'Kanban', 'SPK', 'Incoming Material', 'Production', 'QC', 'Repair', 'Ship'];
  await expect(daily.getByRole('button', { expanded: true })).toHaveText(names);
  await axe(page);

  await page.getByRole('navigation', { name: 'Modules' }).getByRole('link', { name: 'Advanced' }).click();
  await expect(page).toHaveURL(/\/advanced$/);
  const advanced = page.getByRole('navigation', { name: 'Advanced menu' });
  await expect(advanced.getByRole('button', { expanded: false })).not.toHaveCount(0);
  await axe(page);
});

test('an old module address still lists the pages of that module the user has', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/inventory');
  await expect(page.getByRole('heading', { level: 1, name: 'Inventory' })).toBeVisible();
  const main = page.getByRole('main');
  await expect(main.getByRole('link', { name: 'Part Stock' })).toHaveAttribute('href', '/inventory/part-stock');
  await expect(main.getByRole('link', { name: 'Reversals' })).toHaveAttribute('href', '/inventory/reversals');
});

test('a role without daily menus lands on its own section', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['core.users_roles.view', 'core.users_roles.create'] } });
  await page.goto('/');
  await expect(page).toHaveURL(/\/admin$/);
  await expect(page.getByRole('main').getByRole('link', { name: 'Users' })).toBeVisible();
});

test('Indonesian: Kerja Harian and Lanjutan, on a phone too', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, user: { ...SESSION.user, locale: 'id' } } });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/daily');
  await expect(page.getByRole('heading', { level: 1, name: 'Kerja Harian' })).toBeVisible();
  await page.getByRole('button', { name: 'Menu', exact: true }).click();
  const sheet = page.getByRole('dialog', { name: 'EORA Suite' });
  await expect(sheet.getByRole('button', { name: 'Material Masuk' })).toBeVisible();
  await expect(sheet.getByRole('button', { name: 'Kirim' })).toBeVisible();
  await sheet.getByRole('link', { name: 'Stok Part' }).click();
  await expect(page).toHaveURL(/\/inventory\/part-stock$/);
});
