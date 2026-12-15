import AxeBuilder from '@axe-core/playwright';
import { expect, mockApi, problem, SESSION, test, type Page } from './fixtures';

/* M7 A11 (D-153, doc 07): EORA can be installed, shows a page without a connection and keeps no business data on the device. */

test.use({ serviceWorkers: 'allow' });

/** Paths in every cache of the origin. */
const cached = (page: Page) =>
  page.evaluate(async () => {
    const names = await caches.keys();
    const all = await Promise.all(names.map(async (n) => (await (await caches.open(n)).keys()).map((r) => new URL(r.url).pathname)));
    return all.flat().sort();
  });
const controlled = (page: Page) => expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);

test('Chrome can install EORA: its own name and icons, opened without the address bar', async ({ page, request }) => {
  await mockApi(page, '/auth/me', problem(401, 'UNAUTHENTICATED', 'Sign in'));
  await page.goto('/login');
  await controlled(page);
  const manifest = await (await request.get('/manifest.webmanifest')).json();
  expect(manifest).toMatchObject({ name: 'EORA Suite', short_name: 'EORA', display: 'standalone', start_url: '/', scope: '/', theme_color: '#172554' });
  for (const icon of manifest.icons) {
    const r = await request.get(icon.src);
    expect([r.status(), r.headers()['content-type']]).toEqual([200, 'image/png']);
  }
  const cdp = await page.context().newCDPSession(page);
  expect((await cdp.send('Page.getAppManifest')).errors).toEqual([]);
  const { installabilityErrors } = await cdp.send('Page.getInstallabilityErrors');
  // a Playwright profile counts as incognito, where Chrome installs nothing
  expect(installabilityErrors.map((e) => e.errorId).filter((e) => e !== 'in-incognito')).toEqual([]);
});

test('a page loaded without a connection says so, and opens by itself when it is back', async ({ page, context }) => {
  await mockApi(page, '/auth/me', problem(401, 'UNAUTHENTICATED', 'Sign in'));
  await page.goto('/login');
  await controlled(page);
  await context.setOffline(true);
  await page.goto('/login?next=%2Fppic');
  await expect(page.getByRole('heading', { level: 1, name: 'No connection' })).toBeVisible();
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => v.id)).toEqual([]);
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'No connection' })).toBeVisible();
  await context.setOffline(false);
  await expect(page.getByRole('heading', { level: 1, name: 'No connection' })).toHaveCount(0, { timeout: 15_000 });
  await expect(page).toHaveURL(/\/login\?next=%2Fppic$/);
});

test('the open workspace says that its figures may be old while there is no connection', async ({ page, context }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/ppic');
  await controlled(page);
  const note = page.getByText('No connection. Figures on this page may be out of date.');
  await expect(note).toHaveCount(0);
  await context.setOffline(true);
  await expect(note).toBeVisible();
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => v.id)).toEqual([]);
  await context.setOffline(false);
  await expect(note).toHaveCount(0);
});

test('the device keeps only the build files and the offline page; after sign-out only the offline page', async ({ page }) => {
  let signedOut = false;
  await mockApi(page, '/auth/me', () => (signedOut ? problem(401, 'UNAUTHENTICATED', 'Sign in') : { status: 200, json: SESSION }));
  await mockApi(page, '/auth/logout', () => {
    signedOut = true;
    return { status: 204 };
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/ppic');
  await controlled(page);
  await page.reload();
  await expect(page.locator('#main')).toBeVisible();
  await expect.poll(async () => (await cached(page)).some((p) => p.startsWith('/_next/static/'))).toBe(true);
  expect((await cached(page)).filter((p) => p !== '/offline.html' && !p.startsWith('/_next/static/'))).toEqual([]);

  // signing out empties the cache; the sign-in page then keeps the build files it uses itself, so a marker shows the emptying
  await page.evaluate(async () => {
    const own = (await caches.keys()).find((n) => n.startsWith('eora-'))!;
    await (await caches.open(own)).put('/_next/static/marker.js', new Response('x'));
  });
  await page.getByRole('button', { name: /Account menu/ }).click();
  await page.getByRole('menuitem', { name: 'Sign out' }).click();
  await expect(page).toHaveURL(/\/login/);
  await expect.poll(async () => (await cached(page)).includes('/_next/static/marker.js')).toBe(false);
  expect(await cached(page)).toContain('/offline.html');

  // the sign-in page may still load a build file of its own after the click: wait until it has, or that file lands in the
  // cache after it was emptied (it would be allowed there, but this step checks the emptying itself)
  await page.waitForLoadState('networkidle');
  await page.evaluate(async () => (await navigator.serviceWorker.getRegistration())!.active!.postMessage({ type: 'signed-out' }));
  await expect.poll(() => cached(page)).toEqual(['/offline.html']);
});

test.describe('updates', () => {
  // Playwright debugs the service worker, and Chrome now and then (about 1 in 40) keeps a debugged one although the new one
  // asked to take over. Without a debugger it took over 200 times out of 200 (measured 2026-12-13).
  test.describe.configure({ retries: 2 });

  test('a new build deletes the files of the older one and touches no other cache', async ({ page }) => {
    await mockApi(page, '/auth/me', problem(401, 'UNAUTHENTICATED', 'Sign in'));
    await page.goto('/login');
    await controlled(page);
    await page.evaluate(async () => {
      await caches.open('eora-older');
      await caches.open('not-ours');
      await navigator.serviceWorker.register('/sw.js?v=newer');
    });
    await expect.poll(() => page.evaluate(async () => (await caches.keys()).sort()), { timeout: 10_000 }).toEqual(['eora-newer', 'not-ours']);
  });
});
