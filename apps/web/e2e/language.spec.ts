import AxeBuilder from '@axe-core/playwright';
import { expect, mockApi, problem, SESSION, test, type Page } from './fixtures';

/** A14 (doc 56, D-161, D-170): English and Indonesian, per account; before sign-in, per device. */
const inLanguage = (locale: 'en' | 'id' | null) => ({ ...SESSION, user: { ...SESSION.user, locale } });
const signedOut = (page: Page) => mockApi(page, '/auth/me', problem(401, 'UNAUTHENTICATED', 'Authentication required'));

async function expectNoOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
}

test('an account in Indonesian gets the frame, menus, lists and statuses in Indonesian, with the same figures', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: inLanguage('id') });
  await page.goto('/materials');
  await expect(page.locator('html')).toHaveAttribute('lang', 'id');
  await expect(page.getByRole('heading', { level: 1, name: 'Bahan' })).toBeVisible();
  await expect(page.locator('#main').getByRole('link', { name: 'Penerimaan Bahan Baku' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Langsung ke isi halaman' })).toBeAttached();

  // a page is found by the name colleagues still use
  await page.keyboard.press('Control+k');
  await page.getByRole('combobox', { name: 'Cari' }).fill('material issue');
  await expect(page.getByRole('option').first()).toContainText('Pengeluaran Bahan');
  await page.keyboard.press('Escape');

  await page.goto('/system/notifications');
  await expect(page.getByRole('heading', { level: 1, name: 'Notifikasi' })).toBeVisible();
  // dates keep one format in both languages (D-161)
  await expect(page.locator('#main time').first()).toHaveText('09 Oct, 09:15 WIB');
  expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
});

test('the account menu changes the language at once and stores it with the account', async ({ page }) => {
  let stored: unknown;
  await page.route('**/api/v1/auth/locale', (route) => {
    stored = route.request().postDataJSON();
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(inLanguage('id')) });
  });
  await page.goto('/materials');
  await page.getByRole('button', { name: /Account menu/ }).click();
  await expect(page.getByRole('menuitemradio', { name: 'English' })).toBeChecked();
  await page.getByRole('menuitemradio', { name: 'Indonesia' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Bahan' })).toBeVisible();
  expect(stored).toEqual({ locale: 'id' });
});

test('a language that could not be stored is not shown as chosen', async ({ page }) => {
  await mockApi(page, '/auth/locale', problem(503, 'RETRYABLE_CONFLICT', 'Conflicting change in progress'));
  await page.goto('/materials');
  await page.getByRole('button', { name: /Account menu/ }).click();
  await page.getByRole('menuitemradio', { name: 'Indonesia' }).click();
  await expect(page.getByText('The language could not be changed. Try again.', { exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { level: 1, name: 'Materials' })).toBeVisible();
});

test('before sign-in the device decides, and the account takes over afterwards', async ({ page }) => {
  await signedOut(page);
  await page.goto('/login');
  await expect(page.getByRole('heading', { name: 'Sign in' })).toBeVisible();
  await page.getByRole('button', { name: 'Indonesia' }).click();
  await expect(page.getByRole('heading', { name: 'Login' })).toBeVisible();
  await page.reload();
  await expect(page.getByRole('heading', { name: 'Login' })).toBeVisible();
  // the messages of the form follow too
  await page.getByRole('button', { name: 'Login', exact: true }).click();
  await expect(page.getByText('Isi password Anda.').first()).toBeVisible();
  expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);

  await mockApi(page, '/auth/login', { status: 200, json: inLanguage('en') });
  await page.getByLabel('Email').fill('review.user@example.test');
  await page.getByLabel('Password').fill('a-long-test-password');
  await mockApi(page, '/auth/me', { status: 200, json: inLanguage('en') });
  await page.getByRole('button', { name: 'Login', exact: true }).click();
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');
});

test('a signed-in user who changes the language on the two-step page keeps it (stored, not only on the device)', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: inLanguage('id') });
  await mockApi(page, '/auth/mfa', { status: 200, json: { data: { enrolled: true, required: true, enrolledAt: null, recoveryCodesLeft: 8 } } });
  let stored: unknown;
  await page.route('**/api/v1/auth/locale', (route) => {
    stored = route.request().postDataJSON();
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(inLanguage('en')) });
  });
  await page.goto('/mfa');
  await expect(page.getByRole('heading', { name: 'Login dua langkah aktif' })).toBeVisible();
  await page.getByRole('button', { name: 'English' }).click();
  await expect(page.getByRole('heading', { name: 'Two-step sign-in is on' })).toBeVisible();
  expect(stored).toEqual({ locale: 'en' });
});

test('the bell and a refused request speak Indonesian; a message without a key stays English', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: inLanguage('id') });
  const row = { severity: 'INFO', actionRequired: false, deepLink: null, createdAt: '2026-10-09T02:15:00Z', readAt: null };
  await mockApi(page, '/inbox', {
    status: 200,
    json: {
      data: [
        {
          ...row,
          id: '00000000-0000-7000-8000-00000000d001',
          kind: 'approval.rejected',
          title: 'Rejected: ADJ-1',
          body: 'Budi rejected your stock adjustment. Reason: Salah rak',
          message: { key: 'inbox.rejectedBecause', params: { document: 'ADJ-1', person: 'Budi', kind: 'stock_adjustment', reason: 'Salah rak' } },
        },
        { ...row, id: '00000000-0000-7000-8000-00000000d002', kind: 'system.older', title: 'An older message', body: 'Kept as it was written.', message: null },
      ],
      meta: { unread: 2, actionRequired: 0 },
    },
  });
  await page.goto('/system/notifications');
  await expect(page.getByText('Budi menolak koreksi stok Anda. Alasan: Salah rak')).toBeVisible();
  await expect(page.getByText('Kept as it was written.')).toBeVisible();

  await signedOut(page);
  await mockApi(
    page,
    '/auth/login',
    problem(503, 'RETRYABLE_CONFLICT', 'Conflicting change in progress', {
      detail: 'Another change to the same records was in progress. Nothing was changed; please retry.',
      message: { key: 'problem.retry', params: {} },
      reference: 'ab12-cd34',
    }),
  );
  await page.goto('/login');
  await page.getByLabel('Email').fill('review.user@example.test');
  await page.getByLabel('Password').fill('a-long-test-password');
  await page.getByRole('button', { name: 'Login', exact: true }).click();
  await expect(page.getByText('Data yang sama sedang diubah orang lain. Tidak ada yang berubah; coba lagi. Referensi ab12-cd34.')).toBeVisible();
});

test.describe('a browser in Indonesian', () => {
  test.use({ locale: 'id-ID' });

  test('opens the sign-in page in Indonesian, also on a phone', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await signedOut(page);
    await page.goto('/login');
    await expect(page.getByRole('heading', { name: 'Login' })).toBeVisible();
    await expectNoOverflow(page);
  });

  test('a phone shows the longer Indonesian names without sideways scrolling', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    // no choice and no default yet: the device's language
    await mockApi(page, '/auth/me', { status: 200, json: inLanguage(null) });
    await page.goto('/quality');
    await expect(page.getByRole('heading', { level: 1, name: 'Kualitas' })).toBeVisible();
    await expectNoOverflow(page);
    await page.getByRole('button', { name: 'Menu', exact: true }).click();
    await expect(page.getByRole('dialog').getByRole('link', { name: 'Antrean QC' })).toBeVisible();
  });
});
