import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, SESSION, test, type Page } from './fixtures';

/* A10 PR-4 (doc 45 §3.5, D-152 R-6): Materials → Return to Sender against a mocked API. */

const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-12T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const ME = (permissions: string[], userId = ID(9)) => ({ status: 200, json: { ...SESSION, user: { ...SESSION.user, id: userId }, permissions } });
const line = (n: number, itemCode: string, lotNo: string | null) => ({
  id: ID(n),
  plantCode: 'P1',
  locationCode: 'RM-A01',
  itemCode,
  lotNo,
  stockStatus: 'BLOCKED',
  qty: '10',
  uomCode: 'PCS',
  uomDecimals: 0,
  version: 1,
});
const REQUEST = {
  id: ID(7),
  code: null,
  version: 1,
  status: 'SUBMITTED',
  plantCode: 'P1',
  effectiveDate: '2026-12-12',
  senderKind: 'customer',
  senderCode: 'DPM',
  senderName: 'Material owner',
  receiptCode: 'RCV-P1-2026-0001',
  reasonCode: 'DENT',
  note: null,
  itemCode: 'SHEET-A',
  itemName: 'Sheet A',
  lotNo: 'RM-DPM-121226-001',
  supplierLotNo: null,
  locationCode: 'RM-A01',
  stockStatus: 'BLOCKED',
  qty: '4',
  uomCode: 'PCS',
  requestedById: ID(8),
  requestedByName: 'Materials PIC',
  submittedAt: '2026-12-12T01:00:00Z',
  decidedByName: null,
  decidedAt: null,
  rejectReason: null,
};

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('the lot decides who it goes back to; stock without a receipt asks for the supplier', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(['materials.return_to_sender.view', 'materials.return_to_sender.create', 'inventory.stock.view', 'master.part.view']));
  await mockApi(page, '/query/inventory.stock?*', page1([line(1, 'SHEET-A', 'RM-DPM-121226-001'), line(2, 'OIL-1', null)]));
  await mockApi(page, '/query/core.suppliers?*', page1([{ id: ID(5), code: 'SUP-2', name: 'Oil supplier' }]));
  await mockApi(page, '/query/materials.returns_to_sender?*', page1([REQUEST]));
  await page.route('**/api/v1/inventory/returns-to-sender/origin?*', (route) =>
    route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        data: route.request().url().includes(ID(1))
          ? { to: { kind: 'customer', id: ID(3), code: 'DPM', name: 'Material owner' }, receiptDocNo: 'RCV-P1-2026-0001' }
          : { to: null, receiptDocNo: null },
      }),
    }),
  );
  const sent: { body: unknown; key: string | undefined }[] = [];
  await page.route('**/api/v1/inventory/returns-to-sender', (route) => {
    sent.push({ body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({ data: { documentId: ID(7), status: 'SUBMITTED', replayed: false } }),
    });
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/materials/return-to-sender?new=1');
  await choose(page, page.getByRole('combobox', { name: 'Stock line' }), 'OIL-1 · no lot · P1 / RM-A01 · Blocked · 10 PCS');
  await expect(page.getByRole('combobox', { name: 'Returned to' })).toBeVisible();
  await choose(page, page.getByRole('combobox', { name: 'Stock line' }), 'SHEET-A · RM-DPM-121226-001 · P1 / RM-A01 · Blocked · 10 PCS');
  await expect(page.getByRole('combobox', { name: 'Returned to' })).toHaveCount(0);
  await expect(page.getByText('DPM · Material owner')).toBeVisible();
  await expect(page.getByText('RCV-P1-2026-0001')).toBeVisible();
  await page.getByRole('textbox', { name: 'Quantity (PCS)' }).fill('11');
  await page.getByRole('button', { name: 'Request return' }).click();
  await expect(page.getByText('Only 10 PCS is on hand there.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Quantity (PCS)' }).fill('4');
  await choose(page, page.getByRole('combobox', { name: 'Reason' }), 'Dent / deformed');
  await axe(page);
  await page.getByRole('button', { name: 'Request return' }).click();
  expect(sent).toHaveLength(0);
  await page.getByRole('alertdialog', { name: 'Return 4 PCS of SHEET-A to DPM?' }).getByRole('button', { name: 'Request return' }).click();
  await expect(page).toHaveURL(new RegExp(`request=${ID(7)}`));
  expect(sent[0]!.key).toMatch(/^rts-/);
  expect(sent[0]!.body).toEqual({ stockLineId: ID(1), qty: '4', reasonCode: 'DENT', note: null, supplierId: null });
});

test('a sender that could not be read is read again from the form', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(['materials.return_to_sender.view', 'materials.return_to_sender.create', 'inventory.stock.view']));
  await mockApi(page, '/query/inventory.stock?*', page1([line(1, 'SHEET-A', 'RM-DPM-121226-001')]));
  let reads = 0;
  await page.route('**/api/v1/inventory/returns-to-sender/origin?*', (route) =>
    ++reads === 1
      ? route.abort()
      : route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({ data: { to: { kind: 'customer', id: ID(3), code: 'DPM', name: 'Material owner' }, receiptDocNo: null } }),
        }),
  );
  await page.goto('/materials/return-to-sender?new=1');
  await choose(page, page.getByRole('combobox', { name: 'Stock line' }), 'SHEET-A · RM-DPM-121226-001 · P1 / RM-A01 · Blocked · 10 PCS');
  await expect(page.getByText('The sender could not be read', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByText('DPM · Material owner')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Try again' })).toHaveCount(0);
});

test('stock that has no sender is refused with the reason, without a retry', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(['materials.return_to_sender.view', 'materials.return_to_sender.create', 'inventory.stock.view']));
  await mockApi(page, '/query/inventory.stock?*', page1([line(1, 'SHEET-A', 'LOT-1')]));
  await page.route('**/api/v1/inventory/returns-to-sender/origin?*', (route) =>
    route.fulfill({
      status: 422,
      contentType: 'application/problem+json',
      body: JSON.stringify({
        type: 'about:blank',
        title: 'Validation failed',
        status: 422,
        code: 'VALIDATION_FAILED',
        errors: { stockLineId: ['This lot was made here: it has no sender.'] },
      }),
    }),
  );
  await page.goto('/materials/return-to-sender?new=1');
  await choose(page, page.getByRole('combobox', { name: 'Stock line' }), 'SHEET-A · LOT-1 · P1 / RM-A01 · Blocked · 10 PCS');
  await expect(page.getByText('This stock cannot be returned', { exact: true })).toBeVisible();
  await expect(page.getByText('This lot was made here: it has no sender.')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Try again' })).toHaveCount(0);
});

test('returns to sender list, and inventory control approves a request on its page', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(['materials.return_to_sender.view', 'materials.return_to_sender.approve']));
  await mockApi(page, '/query/materials.returns_to_sender?*', page1([REQUEST]));
  await mockApi(page, '/approvals/return_to_sender/*', {
    status: 200,
    json: { data: { waiting: true, requestedBy: 'Materials PIC', requestedAt: REQUEST.submittedAt, roles: [], approvers: [] } },
  });
  const approvals: (string | undefined)[] = [];
  await page.route(`**/api/v1/inventory/returns-to-sender/${REQUEST.id}/approve`, (route) => {
    approvals.push(route.request().headers()['idempotency-key']);
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({
        data: { documentId: REQUEST.id, docNo: 'RTS-P1-2026-0001', productionDate: '2026-12-12', replayed: false, lotId: null, lotNo: null },
      }),
    });
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/materials/return-to-sender');
  await expect(page.getByRole('heading', { level: 1, name: 'Return to Sender' })).toBeVisible();
  await expect(page.getByRole('row', { name: /SHEET-A/ })).toContainText('DPM');
  await axe(page);
  await page.goto(`/materials/return-to-sender?request=${REQUEST.id}`);
  await expect(page.getByText('Returned to (owner)')).toBeVisible();
  await axe(page);
  await page
    .getByRole('button', { name: /^Approve/ })
    .first()
    .click();
  const dialog = page.getByRole('alertdialog');
  if (await dialog.isVisible().catch(() => false)) await dialog.getByRole('button', { name: /Approve/ }).click();
  await expect.poll(() => approvals.length).toBe(1);
  expect(approvals[0]).toMatch(/^rts-approve-/);
});
