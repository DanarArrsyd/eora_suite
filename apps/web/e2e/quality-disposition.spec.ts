import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, SESSION, test, type Page } from './fixtures';

/* M4 step 5 (doc 33 §1.5, D-113): Quality → Pending QC Queue and Dispositions against a mocked API. */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-11-13T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const ME = (permissions: string[], id = SESSION.user.id) => ({ status: 200, json: { ...SESSION, user: { ...SESSION.user, id }, permissions } });
const QCI = ['quality.inspection.view', 'quality.inspection.post', 'quality.inspection.submit'];
const QCS = ['quality.inspection.view', 'quality.disposition_release.approve'];

const line = (status: string, qty: string, location = 'QC-IN', type = 'QC_AREA') => ({
  id: ID(1),
  code: 'BRK-A100',
  version: 1,
  plantId: ID(2),
  plantCode: 'P1',
  locationId: ID(3),
  locationCode: location,
  locationType: type,
  itemId: ID(4),
  itemCode: 'BRK-A100',
  itemName: 'Bracket front A100',
  itemType: 'FINISHED',
  lotId: ID(5),
  lotNo: 'L2611-0001',
  stockStatus: status,
  qty,
  uomCode: 'PCS',
  uomDecimals: 0,
  updatedAt: '2026-11-13T07:37:00Z',
});

const ORIGINS = (customerReturnQty = '0', repairedQty = '0', productionQty = '0') => ({
  status: 200,
  json: { data: { customerReturnQty, repairedQty, productionQty } },
});

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('pending QC: the inspector releases, holds and rejects parts of a lot; the rest keeps waiting', async ({ page }) => {
  const writes: { body: unknown; key: string | undefined }[] = [];
  await mockApi(page, '/auth/me', ME(QCI));
  await mockApi(page, '/query/inventory.stock?*', page1([line('PENDING_QC', '950')]));
  await mockApi(page, `/quality/stock-lines/${ID(1)}/origins`, ORIGINS());
  await page.route('**/api/v1/quality/dispositions', (route) => {
    writes.push({ body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({ data: { documentId: ID(50), docNo: 'QCD-P1-2026-0001', replayed: false, lotId: ID(5), lotNo: 'L2611-0001' } }),
    });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/quality/pending-qc');
  await expect(page.getByRole('heading', { level: 1, name: 'Pending QC Queue' })).toBeVisible();
  await expect(page.locator('#main').getByText('Mock data')).toHaveCount(0);
  await page.getByRole('button', { name: 'Open BRK-A100 L2611-0001 Pending QC at QC-IN' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'BRK-A100 · L2611-0001' })).toBeVisible();

  // nothing entered, a hold without its reason, more than waits: refused here, nothing sent
  await page.getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText('Enter the quantity of at least one decision.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Release (PCS)' }).fill('900');
  await page.getByRole('textbox', { name: 'Hold (PCS)' }).fill('20');
  await page.getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText('Hold: choose the reason.')).toBeVisible();
  await choose(page, page.getByRole('combobox', { name: 'Hold reason' }), 'Dimension out of tolerance');
  await page.getByRole('textbox', { name: 'Hold note' }).fill('OK');
  await page.getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText('Hold: write a note of at least 3 characters, or leave it empty.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Hold note' }).fill('Hole 0.2 mm off');
  await page.getByRole('textbox', { name: 'Reject (PCS)' }).fill('40');
  await choose(page, page.getByRole('combobox', { name: 'Reject reason' }), 'Crack');
  await page.getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText('Only 950 PCS waits here.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Reject (PCS)' }).fill('10');
  await axe(page);
  await page.getByRole('button', { name: 'Post decision' }).click();
  await page
    .getByRole('alertdialog', { name: /^Post release 900, hold 20, reject 10 PCS for .+\?$/ })
    .getByRole('button', { name: 'Post decision' })
    .click();
  await expect(page.getByText('QCD-P1-2026-0001 posted')).toBeVisible();
  expect(writes).toHaveLength(1);
  expect(writes[0]!.key).toBeTruthy();
  expect(writes[0]!.body).toEqual({
    stockLineId: ID(1),
    note: null,
    ngLocationId: null,
    lines: [
      { outcome: 'RELEASE', qty: '900', reasonCode: null, note: null },
      { outcome: 'HOLD', qty: '20', reasonCode: 'DIMENSION', note: 'Hole 0.2 mm off' },
      { outcome: 'REJECT', qty: '10', reasonCode: 'CRACK', note: null },
    ],
  });
});

test('a plant that receives at once: the inspector sees that a release goes into FG, and the receipt it made (D-171)', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(QCI));
  await mockApi(page, '/query/inventory.stock?*', page1([line('PENDING_QC', '950')]));
  await mockApi(page, `/quality/stock-lines/${ID(1)}/origins`, {
    status: 200,
    json: { data: { customerReturnQty: '0', repairedQty: '0', productionQty: '950', releaseToFg: true } },
  });
  await mockApi(page, '/quality/dispositions', {
    status: 201,
    json: { data: { documentId: ID(50), docNo: 'QCD-P1-2026-0001', replayed: false, fgReceiptId: ID(51), fgReceiptNo: 'FGR-P1-2026-0009' } },
  });
  await page.goto(`/quality/pending-qc?line=${ID(1)}`);
  await expect(page.getByText('goes into FG stock')).toBeVisible();
  await expect(page.getByText('stays at the QC area, released')).toHaveCount(0);
  await page.getByRole('textbox', { name: 'Release (PCS)' }).fill('950');
  await page.getByRole('button', { name: 'Post decision' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText('QCD-P1-2026-0001 posted; the released pieces are in FG stock (FGR-P1-2026-0009)')).toBeVisible();
});

test('deciding all that waits still says what was posted, although the lot left the queue (UAT T-1)', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(QCI));
  await mockApi(page, '/query/inventory.stock?*', page1([line('PENDING_QC', '950')]));
  await mockApi(page, `/quality/stock-lines/${ID(1)}/origins`, {
    status: 200,
    json: { data: { customerReturnQty: '0', repairedQty: '0', productionQty: '950', releaseToFg: true } },
  });
  await page.goto(`/quality/pending-qc?line=${ID(1)}`);
  await page.getByRole('textbox', { name: 'Release (PCS)' }).fill('950');
  await page.route('**/api/v1/quality/dispositions', async (route) => {
    // the server has no such stock line any more
    await mockApi(page, '/query/inventory.stock?*', page1([]));
    await mockApi(page, `/quality/stock-lines/${ID(1)}/origins`, { status: 404 });
    await route.fulfill({
      status: 201,
      json: { data: { documentId: ID(50), docNo: 'QCD-P1-2026-0001', replayed: false, fgReceiptId: ID(51), fgReceiptNo: 'FGR-P1-2026-0009' } },
    });
  });
  await page.getByRole('button', { name: 'Post decision' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText(/^Nothing waits here any more/)).toBeVisible();
  await expect(page.getByText('QCD-P1-2026-0001 posted; the released pieces are in FG stock (FGR-P1-2026-0009)')).toBeVisible();
  await axe(page);
});

test('a release never promises a place the server did not tell, and says when it still waits for the FG receipt', async ({ page }) => {
  let origins: { status: number; json?: unknown } = { status: 500 };
  await mockApi(page, '/auth/me', ME(QCI));
  await mockApi(page, '/query/inventory.stock?*', page1([line('PENDING_QC', '950')]));
  await mockApi(page, `/quality/stock-lines/${ID(1)}/origins`, () => origins);
  await mockApi(page, '/quality/dispositions', {
    status: 201,
    json: { data: { documentId: ID(50), docNo: 'QCD-P1-2026-0001', replayed: false, fgReceiptNo: null } },
  });
  await page.goto(`/quality/pending-qc?line=${ID(1)}`);
  await expect(page.getByText('where it goes is not known yet')).toBeVisible();
  await expect(page.getByText(/nor where a release goes/)).toBeVisible({ timeout: 20_000 });
  origins = ORIGINS('0', '0', '950');
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByText('stays at the QC area until the FG receipt')).toBeVisible();
  await page.getByRole('textbox', { name: 'Release (PCS)' }).fill('60');
  await page.getByRole('button', { name: 'Post decision' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText('QCD-P1-2026-0001 posted; the released pieces wait at the QC area for the FG receipt')).toBeVisible();
});

test('a held quantity: rework or reject in policy; its release is asked of a second person', async ({ page }) => {
  const asked: unknown[] = [];
  await mockApi(page, '/auth/me', ME(QCI));
  await mockApi(page, '/query/inventory.stock?*', page1([line('HOLD', '20')]));
  await mockApi(page, `/quality/stock-lines/${ID(1)}/origins`, ORIGINS());
  await page.route('**/api/v1/quality/release-requests', (route) => {
    asked.push(route.request().postDataJSON());
    return route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: { documentId: ID(60), status: 'SUBMITTED' } }) });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/quality/pending-qc?line=${ID(1)}`);
  await expect(page.getByRole('heading', { level: 1, name: 'BRK-A100 · L2611-0001' })).toBeVisible();
  await expect(page.getByRole('textbox', { name: 'Release (PCS)' })).toHaveCount(1);
  await expect(page.getByRole('textbox', { name: 'Reject (PCS)' })).toBeVisible();
  await expect(page.getByRole('textbox', { name: 'Rework (PCS)' })).toBeVisible();
  await expect(page.getByRole('textbox', { name: 'Hold (PCS)' })).toHaveCount(0);
  await page.getByRole('textbox', { name: 'Release (PCS)' }).fill('20');
  await page.getByRole('button', { name: 'Ask release' }).click();
  await expect(page.getByText('Give the reason.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Reason' }).fill('Customer accepted the deviation');
  await axe(page);
  await page.getByRole('button', { name: 'Ask release' }).click();
  await page
    .getByRole('alertdialog', { name: /^Ask to release .+\?$/ })
    .getByRole('button', { name: 'Ask release' })
    .click();
  await expect(page.getByText('Release asked; it waits for a second person (Dispositions)')).toBeVisible();
  expect(asked).toEqual([{ stockLineId: ID(1), qty: '20', reason: 'Customer accepted the deviation', qcLocationId: null }]);
});

test('goods back from the customer after repair: their release is asked; rework and reject choose their area', async ({ page }) => {
  const writes: unknown[] = [];
  await mockApi(page, '/auth/me', ME([...QCI, 'master.org.view']));
  await mockApi(page, '/query/inventory.stock?*', page1([line('PENDING_QC', '20')]));
  await mockApi(page, `/quality/stock-lines/${ID(1)}/origins`, {
    status: 200,
    json: { data: { customerReturnQty: '4', repairedQty: '5', productionQty: '11' } },
  });
  await mockApi(
    page,
    '/query/core.locations?*',
    page1([
      { id: ID(31), code: 'NG-01', name: 'NG area' },
      { id: ID(32), code: 'REPAIR-01', name: 'Repair area' },
      { id: ID(33), code: 'REPAIR-02', name: 'Second repair area' },
    ]),
  );
  await page.route('**/api/v1/quality/dispositions', (route) => {
    writes.push(route.request().postDataJSON());
    return route.fulfill({ json: { data: { docNo: 'QCD-P1-2026-0002', replayed: false } } });
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/quality/pending-qc?line=${ID(1)}`);
  await expect(page.getByText('4 PCS came back from the customer, 5 PCS came back from repair, 11 PCS from production.', { exact: false })).toBeVisible();
  await expect(page.getByText('Ask the release of returned goods')).toBeVisible();
  await page.getByRole('textbox', { name: 'Release (PCS)' }).first().fill('4');
  await page.getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText('These goods came back from the customer: ask for their release below.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Release (PCS)' }).first().fill('');
  await page.getByRole('textbox', { name: 'Rework (PCS)' }).fill('3');
  await choose(page, page.getByRole('combobox', { name: 'Rework reason' }), 'Burr');
  await expect(page.getByRole('combobox', { name: 'Rework goes to' })).toContainText('REPAIR-01');
  await choose(page, page.getByRole('combobox', { name: 'Rework goes to' }), 'REPAIR-02 · Second repair area');
  await page.getByRole('textbox', { name: 'Reject (PCS)' }).fill('1');
  await choose(page, page.getByRole('combobox', { name: 'Reject reason' }), 'Crack');
  await expect(page.getByRole('combobox', { name: 'Rejected goes to' })).toContainText('NG-01');
  await axe(page);
  await page.getByRole('button', { name: 'Post decision' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText('QCD-P1-2026-0002 posted')).toBeVisible();
  expect(writes).toEqual([expect.objectContaining({ reworkLocationId: ID(33), ngLocationId: null })]);
});

test('a plant without a repair area: rework follows the area of the rejected goods, and a cleared outcome sends no area', async ({ page }) => {
  const writes: unknown[] = [];
  await mockApi(page, '/auth/me', ME([...QCI, 'master.org.view']));
  await mockApi(page, '/query/inventory.stock?*', page1([line('PENDING_QC', '20')]));
  await mockApi(page, `/quality/stock-lines/${ID(1)}/origins`, ORIGINS('0', '0', '20'));
  await mockApi(
    page,
    '/query/core.locations?*',
    page1([
      { id: ID(31), code: 'NG-01', name: 'NG area' },
      { id: ID(34), code: 'NG-02', name: 'Second NG area' },
    ]),
  );
  await page.route('**/api/v1/quality/dispositions', (route) => {
    writes.push(route.request().postDataJSON());
    return route.fulfill({ json: { data: { docNo: `QCD-P1-2026-000${writes.length}`, replayed: false } } });
  });
  await page.goto(`/quality/pending-qc?line=${ID(1)}`);
  await page.getByRole('textbox', { name: 'Rework (PCS)' }).fill('8');
  await choose(page, page.getByRole('combobox', { name: 'Rework reason' }), 'Burr');
  await expect(page.getByRole('combobox', { name: 'Rework goes to' })).toContainText('NG-01');
  await page.getByRole('textbox', { name: 'Reject (PCS)' }).fill('2');
  await choose(page, page.getByRole('combobox', { name: 'Reject reason' }), 'Crack');
  await choose(page, page.getByRole('combobox', { name: 'Rejected goes to' }), 'NG-02 · Second NG area');
  await expect(page.getByRole('combobox', { name: 'Rework goes to' })).toContainText('NG-02');
  await choose(page, page.getByRole('combobox', { name: 'Rework goes to' }), 'NG-01 · NG area');
  await page.getByRole('button', { name: 'Post decision' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText('QCD-P1-2026-0001 posted')).toBeVisible();
  expect(writes[0]).toEqual(expect.objectContaining({ reworkLocationId: ID(31), ngLocationId: ID(34) }));

  await page.getByRole('textbox', { name: 'Rework (PCS)' }).fill('1');
  await choose(page, page.getByRole('combobox', { name: 'Rework reason' }), 'Burr');
  await page.getByRole('textbox', { name: 'Reject (PCS)' }).fill('1');
  await choose(page, page.getByRole('combobox', { name: 'Rejected goes to' }), 'NG-02 · Second NG area');
  await page.getByRole('textbox', { name: 'Reject (PCS)' }).fill('');
  await expect(page.getByRole('combobox', { name: 'Rework goes to' })).toContainText('NG-01');
  await page.getByRole('button', { name: 'Post decision' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText('QCD-P1-2026-0002 posted')).toBeVisible();
  expect(writes[1]).toEqual(expect.objectContaining({ ngLocationId: null }));
  expect(writes[1]).not.toHaveProperty('reworkLocationId');
});

test('QC releases a semi-finished lot to the selected materials location', async ({ page }) => {
  const writes: unknown[] = [];
  await mockApi(page, '/auth/me', ME([...QCI, 'master.org.view']));
  await mockApi(page, '/query/inventory.stock?*', page1([{ ...line('PENDING_QC', '650'), itemType: 'SEMI_FINISHED' }]));
  await mockApi(page, `/quality/stock-lines/${ID(1)}/origins`, ORIGINS());
  await mockApi(page, '/query/core.locations?*', page1([{ id: ID(52), code: 'SF-01', name: 'Blank shelf' }]));
  await page.route('**/api/v1/quality/dispositions', (route) => {
    writes.push(route.request().postDataJSON());
    return route.fulfill({ json: { data: { docNo: 'QCD-P1-2026-0001', replayed: false } } });
  });
  await page.goto(`/quality/pending-qc?line=${ID(1)}`);
  await page.getByRole('textbox', { name: 'Release (PCS)' }).fill('650');
  await page.getByRole('button', { name: 'Post decision' }).click();
  await expect(page.getByText('Choose the destination for the released semi-finished lot.')).toBeVisible();
  await choose(page, page.getByRole('combobox', { name: 'Semi-finished destination' }), 'SF-01 · Blank shelf');
  await page.getByRole('button', { name: 'Post decision' }).click();
  await page
    .getByRole('alertdialog', { name: /^Post release 650 [A-Z]+ for .+\?$/ })
    .getByRole('button', { name: 'Post decision' })
    .click();
  await expect(page.getByText('QCD-P1-2026-0001 posted')).toBeVisible();
  expect(writes).toEqual([expect.objectContaining({ semiFinishedLocationId: ID(52) })]);
});

test('dispositions: the supervisor approves a release asked by the inspector', async ({ page }) => {
  const approvals: (string | undefined)[] = [];
  const request = {
    id: ID(60),
    code: 'Release request',
    docNo: null,
    version: 1,
    status: 'SUBMITTED',
    outOfPolicy: true,
    plantCode: 'P1',
    itemCode: 'BRK-A100',
    itemName: 'Bracket front A100',
    lotNo: 'L2611-0001',
    fromStatus: 'HOLD',
    releasedQty: '20',
    holdQty: '0',
    reworkQty: '0',
    rejectQty: '0',
    uomCode: 'PCS',
    note: 'Customer accepted the deviation',
    requestedById: ID(70),
    requestedByName: 'Inspector',
    decidedByName: null,
    rejectReason: null,
    at: '2026-11-13T08:00:00Z',
  };
  let current: Record<string, unknown> = request;
  await mockApi(page, '/auth/me', ME(QCS, ID(71)));
  await page.route('**/api/v1/query/quality.dispositions?*', (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [current], meta: { ...META, total: 1 } }) }),
  );
  await page.route('**/api/v1/quality/release-requests/*/approve', (route) => {
    approvals.push(route.request().headers()['idempotency-key']);
    current = { ...request, status: 'POSTED', docNo: 'QCD-P1-2026-0002', decidedByName: 'Supervisor' };
    return route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: { documentId: ID(60), docNo: 'QCD-P1-2026-0002' } }) });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/quality/inspection-lots');
  await expect(page.getByRole('heading', { level: 1, name: 'Dispositions' })).toBeVisible();
  await expect(page.getByRole('table')).toContainText('Release 20');
  await page.getByRole('button', { name: 'Open Release request BRK-A100 L2611-0001' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'BRK-A100 release request' })).toBeVisible();
  await axe(page);
  await page.getByRole('button', { name: 'Approve' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'QCD-P1-2026-0002' })).toBeVisible();
  expect(approvals).toHaveLength(1);
  expect(approvals[0]).toBeTruthy();
});

test('dispositions: the supervisor decides the reversal of a posted disposition (D-113)', async ({ page }) => {
  const approvals: string[] = [];
  const posted = {
    id: ID(80),
    code: 'QCD-P1-2026-0001',
    docNo: 'QCD-P1-2026-0001',
    version: 1,
    status: 'POSTED',
    outOfPolicy: false,
    plantCode: 'P1',
    itemCode: 'BRK-A100',
    itemName: 'Bracket front A100',
    lotNo: 'L2611-0001',
    fromStatus: 'PENDING_QC',
    releasedQty: '0',
    holdQty: '10',
    reworkQty: '0',
    rejectQty: '0',
    uomCode: 'PCS',
    note: null,
    requestedById: null,
    requestedByName: null,
    decidedByName: 'Inspector',
    rejectReason: null,
    at: '2026-11-13T08:00:00Z',
    reasons: 'Hold: Visual (scratch, dent) — Scratch on flange',
    reversalId: ID(81),
    reversalReason: 'Held the wrong quantity',
    reversalRequestedById: ID(72),
    reversalRequestedByName: 'Inventory controller',
  };
  let current: Record<string, unknown> = posted;
  await mockApi(page, '/auth/me', ME(QCS, ID(71)));
  await page.route('**/api/v1/query/quality.dispositions?*', (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [current], meta: { ...META, total: 1 } }) }),
  );
  await page.route('**/api/v1/inventory/reversals/*/approve', (route) => {
    approvals.push(route.request().url());
    current = { ...posted, status: 'REVERSED', reversalId: null };
    return route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: { documentId: ID(81), docNo: 'REV-P1-2026-0001' } }) });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/quality/inspection-lots?request=${ID(80)}`);
  await expect(page.getByRole('heading', { level: 1, name: 'QCD-P1-2026-0001' })).toBeVisible();
  await expect(page.getByText('Held the wrong quantity (Inventory controller)')).toBeVisible();
  await expect(page.getByText('Hold: Visual (scratch, dent) — Scratch on flange')).toBeVisible();
  await axe(page);
  await page.getByRole('button', { name: 'Approve' }).click();
  await expect(page.getByText('Reversed', { exact: true })).toBeVisible();
  expect(approvals).toEqual([expect.stringContaining(`/inventory/reversals/${ID(81)}/approve`)]);
});
