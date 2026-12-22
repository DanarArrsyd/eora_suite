import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, SESSION, test, type Page } from './fixtures';

/* A17 (doc 54 W-11): Quality → FG Back to Repair against a mocked API. */

const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-23T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const ME = (permissions: string[], userId = ID(9)) => ({ status: 200, json: { ...SESSION, user: { ...SESSION.user, id: userId }, permissions } });
const line = (n: number, lotNo: string, availableQty: string) => ({
  id: ID(n),
  code: 'BRK-A100',
  version: 1,
  plantId: ID(2),
  plantCode: 'P1',
  locationCode: 'FG-01',
  itemCode: 'BRK-A100',
  itemName: 'Bracket front A100',
  lotNo,
  availableQty,
  uomCode: 'PCS',
  uomDecimals: 0,
});
const REQUEST = {
  id: ID(7),
  code: null,
  version: 1,
  status: 'SUBMITTED',
  plantCode: 'P1',
  effectiveDate: '2026-12-23',
  reasonCode: 'VISUAL',
  note: 'Dented corner',
  itemCode: 'BRK-A100',
  itemName: 'Bracket front A100',
  lotNo: 'L2612-0001',
  ownerCode: null,
  locationCode: 'FG-01',
  repairLocationCode: 'REPAIR-01',
  qty: '20',
  uomCode: 'PCS',
  requestedById: ID(8),
  requestedByName: 'Inspector',
  submittedAt: '2026-12-23T01:00:00Z',
  decidedByName: null,
  decidedAt: null,
  rejectReason: null,
};

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('an inspector asks to pull free FG back to repair; allocated goods are not offered', async ({ page }) => {
  const sent: { body: unknown; key: string | undefined }[] = [];
  await mockApi(page, '/auth/me', ME(['quality.fg_recall.view', 'quality.fg_recall.create', 'inventory.stock.view', 'master.org.view'], ID(8)));
  await mockApi(page, '/query/inventory.stock?*', page1([line(1, 'L2612-0001', '30'), line(2, 'L2612-0002', '0')]));
  await mockApi(
    page,
    '/query/core.locations?*',
    page1([
      { id: ID(31), code: 'NG-01', name: 'NG area' },
      { id: ID(32), code: 'REPAIR-01', name: 'Repair area' },
    ]),
  );
  await mockApi(page, '/query/quality.fg_recalls?*', page1([REQUEST]));
  await page.route('**/api/v1/quality/fg-recalls', (route) => {
    sent.push({ body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({ data: { documentId: ID(7), status: 'SUBMITTED', replayed: false } }),
    });
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/quality/fg-recalls?new=1');
  await page.getByRole('combobox', { name: 'FG stock' }).click();
  await expect(page.getByRole('option')).toHaveCount(1);
  await page.getByRole('option', { name: /L2612-0001 · P1 \/ FG-01 · 30 PCS free/ }).click();
  await expect(page.getByRole('combobox', { name: 'Repair area' })).toContainText('REPAIR-01');
  await page.getByRole('textbox', { name: 'Quantity (PCS)' }).fill('31');
  await page.getByRole('button', { name: 'Request repair' }).click();
  await expect(page.getByText('Only 30 PCS is free there; deliveries hold the rest.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Quantity (PCS)' }).fill('20');
  await choose(page, page.getByRole('combobox', { name: 'Reason' }), 'Visual (scratch, dent)');
  await axe(page);
  await page.getByRole('button', { name: 'Request repair' }).click();
  expect(sent).toHaveLength(0);
  await page.getByRole('alertdialog', { name: 'Move 20 PCS of BRK-A100 to repair?' }).getByRole('button', { name: 'Request repair' }).click();
  await expect(page).toHaveURL(new RegExp(`request=${ID(7)}`));
  await expect(page.getByText('You made this request')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Approve' })).toHaveCount(0);
  expect(sent).toEqual([
    { body: { stockLineId: ID(1), qty: '20', reasonCode: 'VISUAL', note: null, reworkLocationId: null }, key: expect.stringMatching(/^frc-/) },
  ]);
});

test('a quality supervisor approves it on its page', async ({ page }) => {
  let row: Record<string, unknown> = REQUEST;
  const keys: (string | undefined)[] = [];
  await mockApi(page, '/auth/me', ME(['quality.fg_recall.view', 'quality.fg_recall.approve']));
  await page.route('**/api/v1/query/quality.fg_recalls?*', (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(page1([row]).json) }),
  );
  await mockApi(page, '/approvals/fg_recall/*', {
    status: 200,
    json: {
      data: {
        waiting: true,
        requestedBy: 'Inspector',
        requestedAt: '2026-12-23T01:00:00Z',
        roles: [{ code: 'QCS', name: 'Quality Supervisor' }],
        approvers: [],
      },
    },
  });
  await page.route(`**/api/v1/quality/fg-recalls/${ID(7)}/approve`, (route) => {
    keys.push(route.request().headers()['idempotency-key']);
    row = { ...REQUEST, status: 'POSTED', code: 'FRC-P1-2026-0001', decidedByName: 'Quality Supervisor', decidedAt: '2026-12-23T02:00:00Z' };
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({ data: { documentId: ID(7), docNo: 'FRC-P1-2026-0001', replayed: false } }),
    });
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/quality/fg-recalls');
  await expect(page.getByRole('heading', { level: 1, name: 'FG Back to Repair' })).toBeVisible();
  await axe(page);
  await page.goto(`/quality/fg-recalls?request=${ID(7)}`);
  await expect(page.getByText('Dented corner')).toBeVisible();
  await axe(page);
  await page.getByRole('button', { name: 'Approve' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'FRC-P1-2026-0001' })).toBeVisible();
  await expect(page.getByText('Request approved: the goods are in the repair area')).toBeVisible();
  expect(keys[0]).toMatch(/^frc-approve-/);
});
