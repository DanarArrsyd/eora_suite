import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, SESSION, test, type Page } from './fixtures';

/* A10 PR-1 (doc 45 §3.1–§3.4a, D-152): Delivery → Customer Returns against a mocked API. */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-12T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const DLV = ['delivery.customer_return.view', 'delivery.customer_return.post', 'delivery.replacement.create', 'delivery.shipment.view', 'master.org.view'];

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

const detail = (obligation: Record<string, unknown> = {}) => ({
  id: ID(90),
  code: 'CRT-P1-2026-0001',
  status: 'POSTED',
  plantCode: 'P1',
  customerCode: 'OEM-A',
  customerName: 'Sample OEM customer A',
  shipmentCode: 'SHP-P1-2026-0001',
  itemCode: 'BRK-A100',
  itemName: 'Bracket front A100',
  uomCode: 'PCS',
  reasonCode: 'RUST',
  reasonNote: null,
  customerDocNo: 'RET-77',
  note: null,
  postedAt: '2026-12-12T03:00:00Z',
  postedByName: 'Delivery',
  lines: [{ lotId: ID(30), lotNo: 'FG-OEM-A-121226-0001', locationCode: 'QC-01', qty: '5' }],
  obligation: {
    id: ID(91),
    status: 'OPEN',
    qty: '5',
    replacedQty: '0',
    needDate: '2026-12-12',
    version: 1,
    cancelReason: null,
    cancelRequestedById: null,
    cancelRequestedByName: null,
    cancelRequestedAt: null,
    cancelDecidedByName: null,
    cancelDecidedAt: null,
    ...obligation,
  },
});

test('receive a return: shipment, item and lot, at most what is still returnable, then the return page', async ({ page }) => {
  const writes: { body: unknown; key: string | undefined }[] = [];
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: DLV } });
  await mockApi(page, '/query/core.customers?*', page1([{ id: ID(70), code: 'OEM-A', name: 'Sample OEM customer A', status: 'ACTIVE', version: 1 }]));
  await mockApi(
    page,
    '/query/delivery.shipments?*',
    page1([{ id: ID(80), code: 'SHP-P1-2026-0001', postedAt: '2026-12-10T03:00:00Z', shipped: null, version: 1 }]),
  );
  await mockApi(page, `/delivery/shipments/${ID(80)}/returnable`, {
    status: 200,
    json: {
      data: {
        shipmentId: ID(80),
        code: 'SHP-P1-2026-0001',
        lines: [
          {
            itemId: ID(20),
            itemCode: 'BRK-A100',
            itemName: 'Bracket front A100',
            lotId: ID(30),
            lotNo: 'FG-OEM-A-121226-0001',
            uomCode: 'PCS',
            uomDecimals: 0,
            shippedQty: '90',
            returnedQty: '0',
            returnableQty: '90',
          },
        ],
      },
    },
  });
  await page.route('**/api/v1/delivery/customer-returns', (route) => {
    writes.push({ body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({ data: { documentId: ID(90), docNo: 'CRT-P1-2026-0001', replayed: false } }),
    });
  });
  await mockApi(page, `/delivery/customer-returns/${ID(90)}`, { status: 200, json: { data: detail() } });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/delivery/customer-returns?new=1');
  await expect(page.getByRole('heading', { level: 1, name: 'Receive return' })).toBeVisible();
  await choose(page, page.getByRole('combobox', { name: 'Customer' }), 'OEM-A · Sample OEM customer A');
  await choose(page, page.getByRole('combobox', { name: 'Shipment' }), /^SHP-P1-2026-0001/);
  await choose(page, page.getByRole('combobox', { name: 'Item' }), 'BRK-A100 · Bracket front A100');
  const lot = page.getByRole('textbox', { name: 'Returned of lot FG-OEM-A-121226-0001 (PCS)' });
  await lot.fill('91');
  await choose(page, page.getByRole('combobox', { name: 'Reason' }), 'Rust');
  await page.getByRole('button', { name: 'Receive return' }).click();
  await expect(page.getByText('FG-OEM-A-121226-0001: at most 90 PCS can still come back from this shipment.')).toBeVisible();
  await lot.fill('5');
  await page.getByRole('textbox', { name: 'Customer document' }).fill('RET-77');
  await axe(page);
  await page.getByRole('button', { name: 'Receive return' }).click();
  await page
    .getByRole('alertdialog', { name: /^Receive 5 PCS of BRK-A100 back on hold\?$/ })
    .getByRole('button', { name: 'Receive return' })
    .click();
  await expect(page.getByRole('heading', { level: 1, name: 'CRT-P1-2026-0001' })).toBeVisible();
  expect(writes).toHaveLength(1);
  expect(writes[0]!.key).toBeTruthy();
  expect(writes[0]!.body).toEqual({
    shipmentId: ID(80),
    itemId: ID(20),
    reasonCode: 'RUST',
    reasonNote: null,
    customerDocNo: 'RET-77',
    needDate: null,
    lines: [{ lotId: ID(30), qty: '5' }],
  });
});

test('a return page: the replacement owed; delivery asks to cancel it, a second person decides', async ({ page }) => {
  const writes: { url: string; body: unknown; match: string | undefined }[] = [];
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: DLV } });
  await mockApi(page, `/delivery/customer-returns/${ID(90)}`, { status: 200, json: { data: detail() } });
  await page.route('**/api/v1/delivery/replacement-obligations/**', (route) => {
    writes.push({ url: route.request().url(), body: route.request().postDataJSON(), match: route.request().headers()['if-match'] });
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: detail().obligation }) });
  });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(`/delivery/customer-returns?return=${ID(90)}`);
  await expect(page.getByRole('heading', { level: 1, name: 'CRT-P1-2026-0001' })).toBeVisible();
  await expect(page.getByRole('table', { name: 'Returned lots' })).toContainText('FG-OEM-A-121226-0001');
  await expect(page.getByText('Open', { exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Cancel obligation' })).toHaveCount(0);
  await page.getByRole('textbox', { name: 'Reason to cancel' }).fill('Credit note instead');
  await axe(page);
  await page.getByRole('button', { name: 'Ask to cancel' }).click();
  await page.getByRole('alertdialog', { name: 'Ask to cancel the replacement of CRT-P1-2026-0001?' }).getByRole('button', { name: 'Ask to cancel' }).click();
  await expect.poll(() => writes.length).toBe(1);
  expect(writes[0]!.url).toContain(`/replacement-obligations/${ID(91)}/actions/request-cancel`);
  expect(writes[0]!.body).toEqual({ reason: 'Credit note instead' });
  expect(writes[0]!.match).toBe('"1"');
});

test('the approver decides a cancellation asked by someone else; the requester cannot', async ({ page }) => {
  const asked = {
    cancelRequestedById: ID(99),
    cancelRequestedByName: 'Delivery',
    cancelReason: 'Credit note instead',
    cancelRequestedAt: '2026-12-12T04:00:00Z',
    version: 2,
  };
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: [...DLV, 'delivery.replacement.approve'] } });
  await mockApi(page, `/delivery/customer-returns/${ID(90)}`, { status: 200, json: { data: detail(asked) } });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/delivery/customer-returns?return=${ID(90)}`);
  await expect(page.getByRole('button', { name: 'Cancel obligation' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Refuse cancellation' })).toBeDisabled();
  await expect(page.getByRole('button', { name: 'Ask to cancel' })).toHaveCount(0);
});

test('customer returns list: return, shipment, item and what the replacement stands at', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: DLV } });
  await mockApi(
    page,
    '/query/delivery.customer_returns?*',
    page1([
      {
        id: ID(90),
        code: 'CRT-P1-2026-0001',
        version: 1,
        status: 'POSTED',
        plantCode: 'P1',
        customerCode: 'OEM-A',
        customerName: 'Sample OEM customer A',
        shipmentCode: 'SHP-P1-2026-0001',
        itemCode: 'BRK-A100',
        itemName: 'Bracket front A100',
        qty: '5',
        uomCode: 'PCS',
        reasonCode: 'RUST',
        reasonNote: null,
        customerDocNo: null,
        obligationStatus: 'OPEN',
        needDate: '2026-12-12',
        postedByName: 'Delivery',
        postedAt: '2026-12-12T03:00:00Z',
      },
    ]),
  );
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/delivery/customer-returns');
  await expect(page.getByRole('heading', { level: 1, name: 'Customer Returns' })).toBeVisible();
  const row = page.getByRole('row', { name: /CRT-P1-2026-0001/ });
  await expect(row).toContainText('SHP-P1-2026-0001');
  await expect(row).toContainText('Rust');
  await expect(row).toContainText('Open');
  await axe(page);
});

test('a replacement is allocated like a schedule line, from its return page', async ({ page }) => {
  const writes: unknown[] = [];
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: [...DLV, 'delivery.shipment.create'] } });
  await mockApi(page, `/delivery/customer-returns/${ID(90)}`, { status: 200, json: { data: detail() } });
  await mockApi(page, `/delivery/replacement-obligations/${ID(91)}/proposal`, {
    status: 200,
    json: {
      data: { toAllocate: '5', uomCode: 'PCS', lines: [{ stockLineId: ID(50), locationCode: 'FG-A01', lotNo: 'L-NEW', availableQty: '40', proposedQty: '5' }] },
    },
  });
  await mockApi(page, `/delivery/replacement-obligations/${ID(91)}`, {
    status: 200,
    json: {
      data: {
        id: ID(91),
        status: 'OPEN',
        cancelAsked: false,
        plantId: ID(2),
        plantCode: 'P1',
        returnId: ID(90),
        returnCode: 'CRT-P1-2026-0001',
        customerCode: 'OEM-A',
        customerName: 'Sample OEM customer A',
        itemId: ID(20),
        itemCode: 'BRK-A100',
        itemName: 'Bracket front A100',
        needDate: '2026-12-12',
        requiredQty: '5',
        uomCode: 'PCS',
        uomDecimals: 0,
        allocatedQty: '0',
        stagedQty: '0',
        deliveredQty: '0',
        toAllocateQty: '5',
        allocations: [],
        staged: [],
      },
    },
  });
  await page.route('**/api/v1/delivery/allocations', (route) => {
    writes.push(route.request().postDataJSON());
    return route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: { allocationIds: [ID(60)], replayed: false } }) });
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/delivery/customer-returns?return=${ID(90)}`);
  await page.getByRole('button', { name: 'Allocate & pick' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Replacement CRT-P1-2026-0001' })).toBeVisible();
  await expect(page.getByRole('textbox', { name: 'Allocate from FG-A01 L-NEW (PCS)' })).toHaveValue('5');
  await axe(page);
  await page.getByRole('button', { name: 'Allocate', exact: true }).click();
  await page.getByRole('alertdialog', { name: 'Allocate 1 lot to Replacement CRT-P1-2026-0001?' }).getByRole('button', { name: 'Allocate' }).click();
  await expect.poll(() => writes).toEqual([{ replacementObligationId: ID(91), lines: [{ stockLineId: ID(50), qty: '5' }] }]);
});
