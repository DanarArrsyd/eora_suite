import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, SESSION, test, type Page } from './fixtures';

/* A15 (doc 49, D-162): Production → Unplanned Output against a mocked API. */

const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-23T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const ME = (permissions: string[], userId = ID(9)) => ({ status: 200, json: { ...SESSION, user: { ...SESSION.user, id: userId }, permissions } });
const OPR = ['production.unplanned.view', 'production.unplanned.report', 'production.run.view'];
const NONE = {
  workCenters: [{ id: ID(1), code: 'PRS-01', name: 'Press 1', plantId: ID(2), plantCode: 'P1' }],
  machines: [],
  materials: [],
  parts: [],
  scrapItems: [],
};
const material = (n: number, code: string, lot: string | null, qty: string, uom: string, decimals: number, owner: string | null = null) => ({
  workOrderId: ID(20),
  workOrderCode: 'WO-P1-2026-0001',
  itemId: ID(n),
  itemCode: code,
  itemName: code,
  lotId: lot ? ID(n + 100) : null,
  lotNo: lot,
  ownerCustomerId: owner,
  ownerCode: owner ? 'OEM-A' : null,
  qty,
  uomCode: uom,
  uomDecimals: decimals,
});
const PART = {
  id: ID(4),
  code: 'BRK-A100',
  name: 'Bracket front A100',
  uomCode: 'PCS',
  uomDecimals: 0,
  pairedItemCode: null,
  materialItemIds: [ID(10), ID(11)],
  reportable: true,
  workCenterCodes: ['PRS-01'],
  processes: ['Forming'],
};
const OPTIONS = {
  ...NONE,
  machines: [{ id: ID(3), code: 'M-1', name: 'Press 110T' }],
  materials: [
    material(10, 'COIL-9', 'RM-001', '60', 'KG', 3),
    material(11, 'NUT-9', null, '200', 'PCS', 0),
    { ...material(10, 'COIL-9', 'RM-CUST', '30', 'KG', 3, ID(30)), lotId: ID(130) },
    material(12, 'COIL-X', 'RM-009', '5', 'KG', 3),
  ],
  parts: [
    PART,
    { ...PART, id: ID(5), code: 'NUT-RH', name: 'Nut plate RH', pairedItemCode: 'NUT-LH', materialItemIds: [ID(10)] },
    { ...PART, id: ID(6), code: 'BRK-D400', name: 'Bracket D400', processes: ['Blanking', 'Bending'] },
    {
      ...PART,
      id: ID(12),
      code: 'BRK-E500',
      name: 'Bracket E500',
      reportable: false,
      workCenterCodes: ['PRS-01', 'WLD-NUT'],
      processes: ['Forming', 'Nut welding'],
    },
  ],
  scrapItems: [{ id: ID(40), code: 'SCRAP-SPCC', name: 'SPCC scrap', uomCode: 'KG', uomDecimals: 3 }],
};
const REPORT = {
  id: ID(7),
  reportNo: 'UPO-P1-2026-0001',
  plantCode: 'P1',
  workOrderId: ID(21),
  woNo: 'WO-P1-2026-0009',
  workOrderStatus: 'PRODUCTION_COMPLETE',
  itemCode: 'BRK-A100',
  itemName: 'Bracket front A100',
  workCenterCode: 'PRS-01',
  machineCode: null,
  runId: ID(22),
  runNo: 'RUN-P1-2026-0004',
  postingDocNo: 'PRD-P1-2026-0004',
  postingStatus: 'POSTED',
  reasonCode: 'MATERIAL_REMNANT',
  note: null,
  productionDate: '2026-12-23',
  reviewDueDate: '2026-12-26',
  overdue: false,
  reportedBy: ID(8),
  reportedByName: 'Operator Line 1',
  reportedAt: '2026-12-23T01:00:00Z',
  reviewStatus: 'PENDING',
  reviewedByName: null,
  reviewedAt: null,
  reviewNote: null,
  finishedStatement: null as string | null,
  output: [
    { category: 'OUTPUT_GOOD', itemCode: 'BRK-A100', itemName: 'Bracket front A100', lotNo: 'L2612-0004', qty: '20', uomCode: 'PCS' },
    { category: 'OUTPUT_NG_REJECT', itemCode: 'BRK-A100', itemName: 'Bracket front A100', lotNo: 'L2612-0004', qty: '1', uomCode: 'PCS' },
  ],
  material: [{ itemCode: 'COIL-9', itemName: 'COIL-9', lotNo: 'RM-001', qty: '10', uomCode: 'KG', workOrderCode: 'WO-P1-2026-0001' }],
  scrap: [],
  correctionDocNo: null,
  version: 1,
};
const ROW = {
  id: ID(7),
  code: 'UPO-P1-2026-0001',
  version: 1,
  reviewStatus: 'PENDING',
  overdue: true,
  plantCode: 'P1',
  productionDate: '2026-12-18',
  reviewDueDate: '2026-12-21',
  reasonCode: 'MATERIAL_REMNANT',
  note: null,
  itemCode: 'BRK-A100',
  itemName: 'Bracket front A100',
  workCenterCode: 'PRS-01',
  workOrderCode: 'WO-P1-2026-0009',
  qty: '21',
  uomCode: 'PCS',
  reportedByName: 'Operator Line 1',
  reportedAt: '2026-12-18T01:00:00Z',
};

async function axe(page: Page, within = 'html') {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).include(within).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

async function mockOptions(page: Page) {
  await page.route('**/api/v1/production/unplanned-reports/options*', (route) =>
    route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ data: route.request().url().includes('workCenterId') ? OPTIONS : NONE }),
    }),
  );
}

test('an operator reports output on a phone: measured material, pieces, then the reason for too many pieces', async ({ page }) => {
  const sent: { body: Record<string, unknown>; key: string | undefined }[] = [];
  await mockApi(page, '/auth/me', ME(OPR, ID(8)));
  await mockOptions(page);
  await mockApi(page, `/production/unplanned-reports/${ID(7)}`, { status: 200, json: { data: REPORT } });
  await page.route('**/api/v1/production/unplanned-reports', (route) => {
    sent.push({ body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
    return sent.length === 1
      ? route.fulfill({
          status: 422,
          contentType: 'application/problem+json',
          body: JSON.stringify({
            type: 'https://errors.eora.app/VALIDATION_FAILED',
            title: 'Validation failed',
            status: 422,
            code: 'VALIDATION_FAILED',
            errors: { overReportReason: ['More pieces than the material allows: give the reason.'] },
          }),
        })
      : route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: REPORT }) });
  });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/production/unplanned-output?new=1');
  const report = page.getByRole('button', { name: 'Report output' });
  await report.click();
  await expect(page.getByText('Choose the work center.')).toBeVisible();
  await choose(page, page.getByRole('combobox', { name: 'Work center' }), 'PRS-01 · Press 1 · P1');
  await choose(page, page.getByRole('combobox', { name: 'Part' }), 'BRK-A100 · Bracket front A100');
  await choose(page, page.getByRole('combobox', { name: 'Why without a work order' }), 'Leftover material');
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('20');
  await page.getByRole('textbox', { name: 'NG reject (PCS)' }).fill('1');

  // only the material of the part is offered
  await page.getByRole('combobox', { name: 'Material and lot 1' }).click();
  await expect(page.getByRole('option')).toHaveCount(3);
  await page.getByRole('option', { name: /^COIL-9 · RM-001 · 60(\.000)? KG from WO-P1-2026-0001$/ }).click();
  await choose(page, page.getByRole('combobox', { name: 'How measured 1' }), 'Weighed what was used');
  await page.getByRole('textbox', { name: 'Used 1 (KG)' }).fill('61');
  await report.click();
  await expect(page.getByText(/COIL-9 RM-001: only 60(\.000)? KG of WO-P1-2026-0001 is here\./)).toBeVisible();
  await page.getByRole('textbox', { name: 'Used 1 (KG)' }).fill('10');
  await page.getByRole('textbox', { name: 'Evidence 1' }).fill('Scale S-01');
  await page.getByRole('button', { name: 'Add material' }).click();
  await choose(page, page.getByRole('combobox', { name: 'Material and lot 2' }), 'NUT-9 · no lot · 200 PCS from WO-P1-2026-0001');
  await choose(page, page.getByRole('combobox', { name: 'How measured 2' }), 'Counted what is left');
  await page.getByRole('textbox', { name: 'Left 2 (PCS)' }).fill('150');
  await page.getByRole('textbox', { name: 'Evidence 2' }).fill('By hand');
  await page.getByRole('checkbox', { name: 'There was no scrap' }).check();
  // a customer's coil never goes together with company nuts
  await choose(page, page.getByRole('combobox', { name: 'Material and lot 1' }), /RM-CUST .* owner OEM-A$/);
  await report.click();
  await expect(page.getByText('Material of different owners cannot go into one report.', { exact: false })).toBeInViewport();
  await choose(page, page.getByRole('combobox', { name: 'Material and lot 1' }), /^COIL-9 · RM-001/);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await axe(page);
  await report.click();
  const dialog = page.getByRole('alertdialog', { name: 'Report Good 20, NG reject 1 PCS of BRK-A100?' });
  await dialog.getByRole('button', { name: 'Report output' }).click();
  await expect(page.getByText('More pieces than the material allows: give the reason.')).toBeInViewport();
  await page.getByRole('textbox', { name: 'Why more pieces than the material allows' }).fill('Thinner coil than the master');
  await report.click();
  await dialog.getByRole('button', { name: 'Report output' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'UPO-P1-2026-0001' })).toBeVisible();
  await expect(page.getByText('Planning or another production leader reviews your report.')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Accept' })).toHaveCount(0);
  expect(sent[0]!.key).toMatch(/^upo-/);
  expect(sent[1]!.body).toEqual({
    workCenterId: ID(1),
    machineId: null,
    itemId: ID(4),
    reasonCode: 'MATERIAL_REMNANT',
    note: null,
    productionCustomerId: null,
    consumptions: [
      { sourceWorkOrderId: ID(20), itemId: ID(10), lotId: ID(110), method: 'WEIGHED_CONSUMED', qty: '10', evidence: 'Scale S-01' },
      { sourceWorkOrderId: ID(20), itemId: ID(11), lotId: null, method: 'COUNTED_REMAINING', qty: '150', evidence: 'By hand' },
    ],
    goodQty: '20',
    ngReworkQty: null,
    ngRejectQty: '1',
    scrap: [],
    noScrap: true,
    overReportReason: 'Thinner coil than the master',
  });
});

test('a part made in pairs asks for the pieces of both parts', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(OPR));
  await mockOptions(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/production/unplanned-output?new=1');
  await choose(page, page.getByRole('combobox', { name: 'Work center' }), 'PRS-01 · Press 1 · P1');
  await choose(page, page.getByRole('combobox', { name: 'Part' }), 'NUT-RH · Nut plate RH (with NUT-LH)');
  await expect(page.getByRole('textbox', { name: 'NUT-LH good (PCS)' })).toBeVisible();
  await axe(page);
  await choose(page, page.getByRole('combobox', { name: 'Part' }), 'BRK-A100 · Bracket front A100');
  await expect(page.getByRole('textbox', { name: 'NUT-LH good (PCS)' })).toHaveCount(0);
});

test('a part made at several lines cannot be chosen; several processes at one line need the statement, which the reviewer sees', async ({ page }) => {
  const sent: Record<string, unknown>[] = [];
  await mockApi(page, '/auth/me', ME(OPR, ID(8)));
  await mockOptions(page);
  await mockApi(page, `/production/unplanned-reports/${ID(7)}`, {
    status: 200,
    json: { data: { ...REPORT, itemCode: 'BRK-D400', finishedStatement: 'Blanking, Bending' } },
  });
  await page.route('**/api/v1/production/unplanned-reports', (route) => {
    sent.push(route.request().postDataJSON());
    return route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: REPORT }) });
  });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/production/unplanned-output?new=1');
  await choose(page, page.getByRole('combobox', { name: 'Work center' }), 'PRS-01 · Press 1 · P1');
  await page.getByRole('combobox', { name: 'Part' }).click();
  const blocked = page.getByRole('option', { name: /BRK-E500/ });
  await expect(blocked).toHaveAttribute('aria-disabled', 'true');
  await expect(blocked).toContainText('Made at several lines (PRS-01, WLD-NUT). Ask planning for a work order.');
  // the reason wraps inside the screen of a phone
  const box = (await blocked.boundingBox())!;
  expect(box.x).toBeGreaterThanOrEqual(0);
  expect(box.x + box.width).toBeLessThanOrEqual(390);
  // the page behind an open list is hidden from assistive technology by the shared Select
  await axe(page, '[role=listbox]');
  await page.getByRole('option', { name: /BRK-D400/ }).click();
  await choose(page, page.getByRole('combobox', { name: 'Why without a work order' }), 'Leftover material');
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('20');
  await choose(page, page.getByRole('combobox', { name: 'Material and lot 1' }), /^COIL-9 · RM-001/);
  await choose(page, page.getByRole('combobox', { name: 'How measured 1' }), 'Weighed what was used');
  await page.getByRole('textbox', { name: 'Used 1 (KG)' }).fill('10');
  await page.getByRole('textbox', { name: 'Evidence 1' }).fill('Scale S-01');
  const report = page.getByRole('button', { name: 'Report output' });
  await report.click();
  await expect(page.getByText('Confirm that all processes are finished: Blanking, Bending.', { exact: false })).toBeInViewport();
  expect(sent).toHaveLength(0);
  const statement = page.getByRole('checkbox', { name: 'All processes are finished: Blanking, Bending' });
  await statement.check();
  // another part never inherits the statement
  await choose(page, page.getByRole('combobox', { name: 'Part' }), 'BRK-A100 · Bracket front A100');
  await expect(statement).toHaveCount(0);
  await choose(page, page.getByRole('combobox', { name: 'Part' }), 'BRK-D400 · Bracket D400');
  await expect(statement).not.toBeChecked();
  await statement.check();
  await choose(page, page.getByRole('combobox', { name: 'Material and lot 1' }), /^COIL-9 · RM-001/);
  await choose(page, page.getByRole('combobox', { name: 'How measured 1' }), 'Weighed what was used');
  await page.getByRole('textbox', { name: 'Used 1 (KG)' }).fill('10');
  await page.getByRole('textbox', { name: 'Evidence 1' }).fill('Scale S-01');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await axe(page);
  await report.click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Report output' }).click();
  await expect(page.getByText('Blanking, Bending. The reporter states that all are finished.')).toBeVisible();
  expect(sent).toHaveLength(1);
  expect(sent[0]).toMatchObject({ itemId: ID(6), finishedProcesses: ['Blanking', 'Bending'] });
});

test('a routing changed while the form was open: the form reads it again and asks for the statement', async ({ page }) => {
  let parts = [PART];
  await mockApi(page, '/auth/me', ME(OPR, ID(8)));
  await page.route('**/api/v1/production/unplanned-reports/options*', (route) =>
    route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ data: route.request().url().includes('workCenterId') ? { ...OPTIONS, parts } : NONE }),
    }),
  );
  await mockApi(page, '/production/unplanned-reports', {
    status: 422,
    json: {
      type: 'https://errors.eora.app/VALIDATION_FAILED',
      title: 'Validation failed',
      status: 422,
      code: 'VALIDATION_FAILED',
      errors: { finishedProcesses: ['Report only pieces with every process of BRK-A100 finished, and confirm it: Forming, Bending.'] },
    },
  });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/production/unplanned-output?new=1');
  await choose(page, page.getByRole('combobox', { name: 'Work center' }), 'PRS-01 · Press 1 · P1');
  await choose(page, page.getByRole('combobox', { name: 'Part' }), 'BRK-A100 · Bracket front A100');
  await choose(page, page.getByRole('combobox', { name: 'Why without a work order' }), 'Trial or sample');
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('5');
  await choose(page, page.getByRole('combobox', { name: 'Material and lot 1' }), /^COIL-9 · RM-001/);
  await choose(page, page.getByRole('combobox', { name: 'How measured 1' }), 'Weighed what was used');
  await page.getByRole('textbox', { name: 'Used 1 (KG)' }).fill('2');
  await page.getByRole('textbox', { name: 'Evidence 1' }).fill('Scale S-01');
  parts = [{ ...PART, processes: ['Forming', 'Bending'] }];
  const report = page.getByRole('button', { name: 'Report output' });
  await report.click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Report output' }).click();
  await expect(page.getByText('Report only pieces with every process of BRK-A100 finished', { exact: false })).toBeInViewport();
  await expect(page.getByRole('checkbox', { name: 'All processes are finished: Forming, Bending' })).not.toBeChecked();
  // what was typed stays
  await expect(page.getByRole('textbox', { name: 'Used 1 (KG)' })).toHaveValue('2');
  // then the part moves to a second line: it stays chosen, and the form says why it cannot be reported
  parts = [{ ...PART, reportable: false, workCenterCodes: ['PRS-01', 'WLD-NUT'], processes: ['Forming', 'Bending'] }];
  await page.getByRole('checkbox', { name: 'All processes are finished: Forming, Bending' }).check();
  await report.click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Report output' }).click();
  await expect(page.getByRole('checkbox', { name: 'All processes are finished: Forming, Bending' })).not.toBeChecked();
  await expect(async () => {
    await report.click();
    await expect(page.getByText('Made at several lines (PRS-01, WLD-NUT). Ask planning for a work order.')).toBeVisible({ timeout: 500 });
  }).toPass({ timeout: 5000 });
});

test('a lost answer after a change says to check the list; a corrected report shows what stands now', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(OPR, ID(8)));
  await mockOptions(page);
  await mockApi(page, '/production/unplanned-reports', {
    status: 409,
    json: {
      type: 'https://errors.eora.app/IDEMPOTENCY_KEY_REUSED',
      title: 'Idempotency key reused',
      status: 409,
      code: 'IDEMPOTENCY_KEY_REUSED',
      detail: 'Send a new key.',
    },
  });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/production/unplanned-output?new=1');
  await choose(page, page.getByRole('combobox', { name: 'Work center' }), 'PRS-01 · Press 1 · P1');
  await choose(page, page.getByRole('combobox', { name: 'Part' }), 'BRK-A100 · Bracket front A100');
  await choose(page, page.getByRole('combobox', { name: 'Why without a work order' }), 'Trial or sample');
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('5');
  await choose(page, page.getByRole('combobox', { name: 'Material and lot 1' }), /^COIL-9 · RM-001/);
  await choose(page, page.getByRole('combobox', { name: 'How measured 1' }), 'Weighed what was used');
  await page.getByRole('textbox', { name: 'Used 1 (KG)' }).fill('2');
  await page.getByRole('textbox', { name: 'Evidence 1' }).fill('Scale S-01');
  await page.getByRole('button', { name: 'Report output' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Report output' }).click();
  await expect(page.getByText('An earlier try of this report may already be posted. Check the list before you report it again.')).toBeInViewport();
  await expect(page.getByRole('button', { name: 'Open the list' })).toBeVisible();

  await mockApi(page, `/production/unplanned-reports/${ID(7)}`, {
    status: 200,
    json: {
      data: {
        ...REPORT,
        reviewStatus: 'CORRECTION_NEEDED',
        reviewNote: 'Good is 18',
        postingStatus: 'REVERSED',
        correctionDocNo: 'PRD-P1-2026-0006',
        workOrderStatus: 'CLOSED',
      },
    },
  });
  await page.goto(`/production/unplanned-output?report=${ID(7)}`);
  await expect(page.getByText('Corrected by PRD-P1-2026-0006', { exact: true })).toBeVisible();
  await expect(page.getByText('Ask for the reversal of', { exact: false })).toHaveCount(0);
});

test('planning finds overdue reports, accepts one or asks for a correction', async ({ page }) => {
  let report: Record<string, unknown> = { ...REPORT, overdue: true };
  const reviews: { body: unknown; match: string | undefined }[] = [];
  const lists: string[] = [];
  await mockApi(page, '/auth/me', ME(['production.unplanned.view', 'production.unplanned.review', 'production.run.view']));
  await page.route('**/api/v1/query/production.unplanned_reports?*', (route) => {
    lists.push(decodeURIComponent(route.request().url()));
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(page1([ROW]).json) });
  });
  await page.route(`**/api/v1/production/unplanned-reports/${ID(7)}`, (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: report }) }),
  );
  await page.route(`**/api/v1/production/unplanned-reports/${ID(7)}/actions/review`, (route) => {
    reviews.push({ body: route.request().postDataJSON(), match: route.request().headers()['if-match'] });
    report = {
      ...REPORT,
      version: 2,
      reviewStatus: 'CORRECTION_NEEDED',
      reviewedByName: 'Planner',
      reviewedAt: '2026-12-23T03:00:00Z',
      reviewNote: 'Good is 18, two were NG',
    };
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: report }) });
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  // the link of the Control Tower finding
  await page.goto('/production/unplanned-output?f.overdue=true');
  await expect(page.getByRole('heading', { level: 1, name: 'Unplanned Output' })).toBeVisible();
  await expect(page.getByText('Review overdue')).toBeVisible();
  expect(lists.at(-1)).toContain('filter[overdue]=true');
  await expect(page.getByRole('button', { name: 'Report unplanned output' })).toBeDisabled();
  await axe(page);
  await page.getByRole('button', { name: 'Open UPO-P1-2026-0001 BRK-A100' }).click();
  await expect(page.getByText('COIL-9 · RM-001, issued to WO-P1-2026-0001')).toBeVisible();
  await axe(page);
  await page.getByRole('button', { name: 'Accept' }).click();
  await expect(page.getByRole('alertdialog', { name: 'Accept UPO-P1-2026-0001?' })).toContainText('This closes WO-P1-2026-0009.');
  await page.keyboard.press('Escape');
  await page.getByRole('button', { name: 'Correction needed' }).click();
  const dialog = page.getByRole('alertdialog', { name: 'Ask for a correction of UPO-P1-2026-0001?' });
  await dialog.getByRole('textbox', { name: 'What needs correcting' }).fill('Good is 18, two were NG');
  await dialog.getByRole('button', { name: 'Correction needed' }).click();
  await expect(page.getByText('Correction needed: Good is 18, two were NG')).toBeVisible();
  await expect(page.getByText('Ask for the reversal of PRD-P1-2026-0004 in Inventory, Reversals.', { exact: false })).toBeVisible();
  expect(reviews).toEqual([{ body: { decision: 'CORRECTION_NEEDED', note: 'Good is 18, two were NG' }, match: '"1"' }]);
});
