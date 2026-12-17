import AxeBuilder from '@axe-core/playwright';
import { expect, mockApi, SESSION, test, type Page } from './fixtures';

/* A18 (doc 55 D-166): tick rows or select all, act on them together, read what was done per row — against a mocked API. */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const APPROVER = { ...SESSION, permissions: ['master.routing.view', 'master.routing.create', 'master.routing.submit', 'master.routing.approve'] };
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-17T02:00:00Z', timezone: 'Asia/Jakarta' };
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;

const version = (n: number, status: string) => ({
  id: ID(n),
  itemId: ID(100 + n),
  itemCode: `BRK-${n}`,
  itemName: `Bracket ${n}`,
  itemType: 'FINISHED',
  versionNo: 1,
  status,
  effectiveFrom: '2026-12-21',
  effectiveTo: null,
  inUse: false,
  lineCount: 1,
  code: `BRK-${n}`,
  version: 2,
});
const ROWS = [version(1, 'SUBMITTED'), version(2, 'SUBMITTED'), version(3, 'APPROVED')];
const target = (n: number, status: string) => ({ id: ID(n), version: 2, status, rowId: ID(n), label: `BRK-${n} version 1` });

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('select all, approve: rows of another status are left out, each row answers, failed rows stay ticked', async ({ page }) => {
  const sent: { body: unknown; key: string | undefined; selection: string[] } = { body: null, key: undefined, selection: [] };
  await mockApi(page, '/auth/me', { status: 200, json: APPROVER });
  await mockApi(page, '/query/planning.bom_versions?*', { status: 200, json: { data: ROWS, meta: { ...META, total: 3 } } });
  await page.route('**/api/v1/bulk/planning.bom_versions/selection?*', (route) => {
    sent.selection.push(new URL(route.request().url()).search);
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ data: [target(1, 'SUBMITTED'), target(2, 'SUBMITTED'), target(3, 'APPROVED')], meta: { total: 3, limit: 500 } }),
    });
  });
  await page.route('**/api/v1/bulk/planning.bom_versions/actions/approve', (route) => {
    sent.body = route.request().postDataJSON();
    sent.key = route.request().headers()['idempotency-key'];
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        data: {
          action: 'approve',
          done: 1,
          failed: 1,
          replayed: false,
          results: [
            { id: ID(1), ok: true, status: 'APPROVED' },
            { id: ID(2), ok: false, code: 'SOD_VIOLATION', message: 'A BOM version is approved by someone who did not prepare or edit it.' },
          ],
        },
      }),
    });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/master/boms');
  await expect(page.getByText('Tick rows to act on several BOM versions at once.')).toBeVisible();
  await axe(page);

  await page.getByRole('button', { name: 'Select all 3 BOM versions' }).click();
  await expect(page.getByRole('region', { name: 'Bulk actions' }).getByText('All 3 matching BOM versions selected')).toBeVisible();
  await page.getByRole('region', { name: 'Bulk actions' }).getByRole('button', { name: 'Approve', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Approve: 2 BOM versions?' });
  await expect(dialog).toContainText('1 selected row is left out');
  await axe(page);
  await dialog.getByRole('button', { name: 'Approve 2' }).click();

  await expect(page.getByText('Approve: 1 done, 1 not done, 1 left out (not applicable)')).toBeVisible();
  await expect(page.getByText('1 not done: A BOM version is approved by someone who did not prepare or edit it.')).toBeVisible();
  await expect(page.getByText('BRK-2 version 1')).toBeVisible();
  expect(sent.body).toEqual({
    rows: [
      { id: ID(1), version: 2 },
      { id: ID(2), version: 2 },
    ],
  });
  expect(sent.key).toMatch(/^bulk-[0-9a-f-]{36}$/);
  // select all reads the list's own filters, not the ticked ids
  expect(sent.selection[0]).not.toContain('filter%5Bid%5D');
  // the row that failed stays ticked to fix it
  await expect(page.getByRole('checkbox', { name: /Select BRK-2/ })).toBeChecked();
  await expect(page.getByRole('checkbox', { name: /Select BRK-1/ })).not.toBeChecked();
});

test('a reasoned action asks one reason for every row; a planner without the approval sees only Submit', async ({ page }) => {
  let body: unknown = null;
  await mockApi(page, '/auth/me', { status: 200, json: APPROVER });
  await mockApi(page, '/query/planning.bom_versions?*', { status: 200, json: { data: ROWS, meta: { ...META, total: 3 } } });
  await mockApi(page, '/bulk/planning.bom_versions/selection?*', { status: 200, json: { data: [target(1, 'SUBMITTED')], meta: { total: 1, limit: 500 } } });
  await page.route('**/api/v1/bulk/planning.bom_versions/actions/reject', (route) => {
    body = route.request().postDataJSON();
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ data: { action: 'reject', done: 1, failed: 0, replayed: false, results: [{ id: ID(1), ok: true, status: 'REJECTED' }] } }),
    });
  });
  await page.goto('/master/boms');
  await page.getByRole('checkbox', { name: /Select BRK-1/ }).check();
  await page.getByRole('region', { name: 'Bulk actions' }).getByRole('button', { name: 'Reject' }).click();
  const dialog = page.getByRole('dialog', { name: 'Reject: 1 BOM?' });
  await dialog.getByRole('button', { name: 'Reject 1' }).click();
  await expect(dialog.getByText('Give the reason in at least 3 characters.')).toBeVisible();
  await dialog.getByLabel(/^Reason/).fill('Wrong coil grade');
  await dialog.getByRole('button', { name: 'Reject 1' }).click();
  await expect(page.getByText('Reject: 1 done')).toBeVisible();
  expect(body).toEqual({ rows: [{ id: ID(1), version: 2 }], reason: 'Wrong coil grade' });

  await mockApi(page, '/auth/me', {
    status: 200,
    json: { ...SESSION, permissions: ['master.routing.view', 'master.routing.create', 'master.routing.submit'] },
  });
  await page.goto('/master/boms');
  await page.getByRole('checkbox', { name: /Select BRK-1/ }).check();
  const bar = page.getByRole('region', { name: 'Bulk actions' });
  await expect(bar.getByRole('button', { name: 'Submit for approval' })).toBeVisible();
  await expect(bar.getByRole('button', { name: 'Approve', exact: true })).toHaveCount(0);
});

test('changing the search after Select all leaves it: nothing stays chosen for the new list', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: APPROVER });
  await mockApi(page, '/query/planning.bom_versions?*', { status: 200, json: { data: ROWS, meta: { ...META, total: 3 } } });
  await page.goto('/master/boms');
  await page.getByRole('button', { name: 'Select all 3 BOM versions' }).click();
  await expect(page.getByRole('region', { name: 'Bulk actions' }).getByText('All 3 matching BOM versions selected')).toBeVisible();
  await page.getByRole('searchbox').first().fill('BRK-1');
  await expect(page.getByText('Tick rows to act on several BOM versions at once.')).toBeVisible();
  await page.getByRole('checkbox', { name: /Select BRK-1/ }).check();
  await expect(page.getByRole('region', { name: 'Bulk actions' }).getByText('1 row selected on this page')).toBeVisible();
});
