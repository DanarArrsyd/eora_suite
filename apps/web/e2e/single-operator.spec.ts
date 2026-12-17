import AxeBuilder from '@axe-core/playwright';
import { expect, mockApi, SESSION, test, type Page } from './fixtures';

/* A19 (doc 55, D-167): Administration → Single-Operator Mode and Self-Approvals against a mocked API. */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-17T02:00:00Z', timezone: 'Asia/Jakarta' };
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;

const MODE = (over: Record<string, unknown> = {}) => ({
  enabled: false,
  changedAt: null,
  changedBy: null,
  reason: null,
  canChange: true,
  otherCheckers: 1,
  ...over,
});

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('the Supervisor switches single-operator mode on with a reason and is reminded someone else can check', async ({ page }) => {
  let current = MODE();
  const sent: unknown[] = [];
  await page.route('**/api/v1/core/single-operator-mode', (route) => {
    if (route.request().method() === 'PUT') {
      sent.push(route.request().postDataJSON());
      current = MODE({ enabled: true, changedAt: '2026-12-17T07:12:00Z', changedBy: 'Review User', reason: 'Owner works alone' });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: current }) });
  });
  await page.goto('/admin/single-operator-mode');
  await expect(page.getByRole('heading', { level: 1, name: 'Single-Operator Mode' })).toBeVisible();
  await expect(page.getByText('Off', { exact: true })).toBeVisible();
  await axe(page);

  // a reason is needed
  await page.getByRole('button', { name: 'Switch on' }).click();
  await expect(page.getByText('Give the reason in at least 3 characters.')).toBeVisible();
  expect(sent).toEqual([]);

  await page.getByLabel(/^Reason/).fill('Owner works alone');
  await page.getByRole('button', { name: 'Switch on' }).click();
  await expect(page.getByText('Single-operator mode is on. You can now approve your own work; each such approval is marked self-approved.')).toBeVisible();
  expect(sent).toEqual([{ enabled: true, reason: 'Owner works alone' }]);
  await expect(page.getByText('On', { exact: true })).toBeVisible();
  await expect(page.getByText('Someone else can check your work now')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Switch off' })).toBeVisible();
  await axe(page);
});

test('anyone else reads the state without a switch or a reminder about their own work', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['core.users_roles.view', 'core.users_roles.post'] } });
  await mockApi(page, '/core/single-operator-mode', { status: 200, json: { data: MODE({ enabled: true, canChange: false, otherCheckers: 2 }) } });
  await page.goto('/admin/single-operator-mode');
  await expect(page.getByText('Only a Supervisor of the whole company switches single-operator mode.')).toBeVisible();
  await expect(page.getByRole('button', { name: /Switch (on|off)/ })).toHaveCount(0);
  await expect(page.getByText('Someone else can check your work now')).toHaveCount(0);
});

test('self-approvals list the record, its status now and who decided; a row opens its record', async ({ page }) => {
  const row = {
    id: ID(1),
    code: 'ADJ-P1-2026-0001',
    version: 1,
    subjectType: 'inventory_document',
    subjectId: ID(2),
    subjectLabel: 'ADJ-P1-2026-0001',
    subjectDetail: 'STOCK_ADJUSTMENT',
    subjectStatus: 'POSTED',
    link: `/inventory/adjustments?request=${ID(2)}`,
    actorName: 'Review User',
    at: '2026-12-17T07:13:00Z',
  };
  await page.route('**/api/v1/query/core.self_approvals?*', (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [row], meta: { ...META, total: 1 } }) }),
  );
  // the record it opens: answered empty, only the address is checked here
  await mockApi(page, '/query/inventory.adjustments?*', { status: 200, json: { data: [], meta: META } });
  await page.goto('/admin/self-approvals');
  await expect(page.getByRole('heading', { level: 1, name: 'Self-Approvals' })).toBeVisible();
  const table = page.getByRole('table');
  await expect(table.getByText('Stock adjustment')).toBeVisible();
  await expect(table.getByText('ADJ-P1-2026-0001')).toBeVisible();
  await expect(table.getByText('Posted')).toBeVisible();
  await axe(page);
  await table.getByRole('button', { name: /Open/ }).first().click();
  await expect(page).toHaveURL(new RegExp(`/inventory/adjustments\\?request=${ID(2)}`));
});
