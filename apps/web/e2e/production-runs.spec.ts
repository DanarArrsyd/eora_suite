import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, SESSION, test, type Page } from './fixtures';

/* M4 step 4 (doc 33 §1.4, D-111): Production → Production Runs against a mocked API. */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-11-13T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const ME = (permissions: string[]) => ({ status: 200, json: { ...SESSION, permissions } });
const PRL = ['production.run.view', 'production.run.post', 'production.posting.view', 'production.posting.post', 'planning.wo.view'];

const RUN = {
  id: ID(1),
  code: 'RUN-P1-2026-0001',
  version: 1,
  status: 'OPEN',
  plantId: ID(2),
  plantCode: 'P1',
  workOrderId: ID(3),
  workOrderCode: 'WO-P1-2026-0002',
  workOrderStatus: 'IN_PROGRESS',
  itemId: ID(4),
  itemCode: 'BRK-A100',
  itemName: 'Bracket front A100',
  itemType: 'FINISHED',
  uomCode: 'PCS',
  uomDecimals: 0,
  inspectionRequired: true,
  workCenterCode: 'PRS-200',
  machineCode: null,
  goodQty: '0',
  ngReworkQty: '0',
  ngRejectQty: '0',
  postings: 0,
  note: null,
  openedByName: 'Production lead',
  openedAt: '2026-11-13T07:37:00Z',
  closedAt: null,
  closedByName: null,
  cancelReason: null,
  plantToday: '2026-11-13',
  atWorkCenter: [
    { itemId: ID(20), itemCode: 'COIL-SPCC-12', itemName: 'SPCC coil', lotId: ID(30), lotNo: 'L2611-0001', qty: '335.5', uomCode: 'KG', uomDecimals: 3 },
    { itemId: ID(21), itemCode: 'NUT-M8', itemName: 'Weld nut M8', lotId: null, lotNo: null, qty: '2000', uomCode: 'PCS', uomDecimals: 0 },
  ],
};

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('production runs: the leader posts measured consumption, output and scrap on the run', async ({ page }) => {
  const writes: { body: unknown; key: string | undefined }[] = [];
  await mockApi(page, '/auth/me', ME(PRL));
  await mockApi(page, '/query/production.postings?*', page1([]));
  await mockApi(
    page,
    '/query/core.items?*',
    page1([{ id: ID(40), code: 'SCRAP-SPCC', name: 'SPCC scrap', baseUomCode: 'KG', baseUomDecimals: 3, status: 'ACTIVE', version: 1 }]),
  );
  await page.route('**/api/v1/production/runs/**', (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: RUN }) }),
  );
  await page.route('**/api/v1/production/postings', (route) => {
    writes.push({ body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({
        data: { documentId: ID(50), docNo: 'PRD-P1-2026-0001', productionDate: '2026-11-13', replayed: false, lotId: ID(51), lotNo: 'L2611-0001' },
      }),
    });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/production/runs?run=${ID(1)}`);
  await expect(page.getByRole('heading', { level: 1, name: 'RUN-P1-2026-0001' })).toBeVisible();
  await expect(page.locator('#main').getByText('Mock data')).toHaveCount(0);
  await expect(page.getByRole('table', { name: 'Material of WO-P1-2026-0002 at PRS-200' })).toContainText('335.500 KG');

  // nothing entered yet: the form says what is missing, and sends nothing
  await page.getByRole('button', { name: 'Post production', exact: true }).click();
  await expect(page.getByText('Enter what was consumed: at least one material line, measured.')).toBeVisible();

  await page.getByRole('button', { name: 'Add consumed material' }).click();
  await choose(page, page.getByRole('combobox', { name: 'Material and lot 1' }), 'COIL-SPCC-12 · L2611-0001 · 335.500 KG here');
  await choose(page, page.getByRole('combobox', { name: 'How measured 1' }), 'Weighed what is left');
  await page.getByRole('textbox', { name: 'Left 1 (KG)' }).fill('400');
  await page.getByRole('textbox', { name: 'Evidence 1' }).fill('Scale S-01');
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('950');
  await page.getByRole('button', { name: 'Post production', exact: true }).click();
  await expect(page.getByText('COIL-SPCC-12 L2611-0001: what is left must be less than the 335.500 KG here.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Left 1 (KG)' }).fill('15');
  await page.getByRole('textbox', { name: 'NG rework (PCS)' }).fill('20');
  await page.getByRole('button', { name: 'Add scrap' }).click();
  await choose(page, page.getByRole('combobox', { name: 'Scrap item 1' }), 'SCRAP-SPCC · SPCC scrap');
  await page.getByRole('textbox', { name: 'Weight 1 (KG)' }).fill('12');
  await choose(page, page.getByRole('combobox', { name: 'Reason 1' }), 'Skeleton / web');
  await axe(page);
  await page.getByRole('button', { name: 'Post production', exact: true }).click();
  await page
    .getByRole('alertdialog', { name: /^Post good .+ for .+\?$/ })
    .getByRole('button', { name: 'Post production' })
    .click();
  await expect(page.getByText('PRD-P1-2026-0001 posted, output lot L2611-0001')).toBeVisible();
  expect(writes).toHaveLength(1);
  expect(writes[0]!.key).toBeTruthy();
  expect(writes[0]!.body).toEqual({
    runId: ID(1),
    consumptions: [{ itemId: ID(20), lotId: ID(30), method: 'WEIGHED_REMAINING', qty: '15', evidence: 'Scale S-01' }],
    goodQty: '950',
    ngReworkQty: '20',
    ngRejectQty: null,
    scrap: [{ itemId: ID(40), qty: '12', reasonCode: 'SKELETON', note: null }],
    correctsPostingId: null,
    note: null,
  });
});

test('production runs: material not measured is consumed in full with a reason; the posting shows as provisional with its case', async ({ page }) => {
  const writes: unknown[] = [];
  await mockApi(page, '/auth/me', ME(PRL));
  await mockApi(
    page,
    '/query/production.postings?*',
    page1([
      {
        id: ID(60),
        code: 'PRD-P1-2026-0002',
        version: 1,
        status: 'POSTED',
        plantCode: 'P1',
        runId: ID(1),
        runCode: RUN.code,
        workOrderCode: RUN.workOrderCode,
        itemCode: RUN.itemCode,
        uomCode: 'PCS',
        workCenterCode: 'PRS-200',
        productionDate: '2026-11-13',
        shiftCode: null,
        goodQty: '100',
        ngReworkQty: '0',
        ngRejectQty: '0',
        scrapSummary: null,
        outputLotNo: 'L2611-0002',
        provisional: true,
        reconCaseCode: 'RC-P1-2026-0001',
        correctsCode: null,
        postedByName: 'Production lead',
        postedAt: '2026-11-13T08:00:00Z',
      },
    ]),
  );
  await mockApi(page, '/query/core.items?*', page1([]));
  await page.route('**/api/v1/production/runs/**', (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: RUN }) }),
  );
  await page.route('**/api/v1/production/postings', (route) => {
    writes.push(route.request().postDataJSON());
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({
        data: { documentId: ID(50), docNo: 'PRD-P1-2026-0003', productionDate: '2026-11-13', replayed: false, lotId: ID(51), lotNo: 'L2611-0003' },
      }),
    });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/production/runs?run=${ID(1)}`);
  await expect(page.getByRole('heading', { level: 1, name: 'RUN-P1-2026-0001' })).toBeVisible();
  await expect(page.getByText('Provisional · RC-P1-2026-0001')).toBeVisible();

  await page.getByRole('button', { name: 'Add consumed material' }).click();
  await choose(page, page.getByRole('combobox', { name: 'Material and lot 1' }), 'COIL-SPCC-12 · L2611-0001 · 335.500 KG here');
  await choose(page, page.getByRole('combobox', { name: 'How measured 1' }), 'Not measured: all of it');
  // all of the lot at the work center counts as used; nothing to type
  await expect(page.getByRole('textbox', { name: 'Used (all) 1 (KG)' })).toHaveValue('335.5');
  await expect(page.getByText('The posting stays provisional and opens a reconciliation case.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('900');
  await page.getByRole('button', { name: 'Post production', exact: true }).click();
  await expect(page.getByText('COIL-SPCC-12 L2611-0001: say why it was not measured.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Reason 1' }).fill('Scale broken this shift');
  await axe(page);
  await page.getByRole('button', { name: 'Post production', exact: true }).click();
  await page
    .getByRole('alertdialog', { name: /^Post good .+ for .+\?$/ })
    .getByRole('button', { name: 'Post production' })
    .click();
  await expect(page.getByText('PRD-P1-2026-0003 posted, output lot L2611-0003')).toBeVisible();
  expect(writes[0]).toMatchObject({
    consumptions: [{ itemId: ID(20), lotId: ID(30), method: 'UNMEASURED_BY_DIFFERENCE', evidence: 'Scale broken this shift' }],
    goodQty: '900',
  });
  expect((writes[0] as { consumptions: Record<string, unknown>[] }).consumptions[0]).not.toHaveProperty('qty');
});

test('production runs: more pieces than the material allows ask for a reason; indicators show per posting', async ({ page }) => {
  const writes: Record<string, unknown>[] = [];
  await mockApi(page, '/auth/me', ME(PRL));
  await mockApi(
    page,
    '/query/production.postings?*',
    page1([
      {
        id: ID(60),
        code: 'PRD-P1-2026-0004',
        version: 1,
        status: 'POSTED',
        plantCode: 'P1',
        runId: ID(1),
        runCode: RUN.code,
        workOrderCode: RUN.workOrderCode,
        itemCode: RUN.itemCode,
        uomCode: 'PCS',
        workCenterCode: 'PRS-200',
        productionDate: '2026-11-13',
        shiftCode: null,
        goodQty: '1620',
        ngReworkQty: '12',
        ngRejectQty: '9',
        scrapSummary: '128.9 KG',
        outputLotNo: 'L2611-0004',
        provisional: false,
        reconCaseCode: null,
        theoreticalQty: '1688',
        gyv: '47',
        gyvPct: '2.78',
        gyvStatus: 'PROVISIONAL',
        pvs: '-17',
        pvsStatus: 'PROVISIONAL',
        umvKg: null,
        umvPct: null,
        umvStatus: 'NOT_CALCULABLE',
        varianceMissing: 'net weight of BRK-A100',
        overReported: false,
        correctsCode: null,
        postedByName: 'Production lead',
        postedAt: '2026-11-13T08:00:00Z',
      },
    ]),
  );
  await mockApi(page, '/query/core.items?*', page1([]));
  await page.route('**/api/v1/production/runs/**', (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: RUN }) }),
  );
  await page.route('**/api/v1/production/postings', (route) => {
    const body = route.request().postDataJSON() as Record<string, unknown>;
    writes.push(body);
    if (!body.overReportReason) {
      return route.fulfill({
        status: 422,
        contentType: 'application/json',
        body: JSON.stringify({
          type: 'https://errors.eora.app/VALIDATION_FAILED',
          title: 'Validation failed',
          status: 422,
          code: 'VALIDATION_FAILED',
          errors: { overReportReason: ['2000 pcs reported, but the consumed material allows 1688 pcs. Say why, or correct the quantities.'] },
        }),
      });
    }
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({
        data: { documentId: ID(50), docNo: 'PRD-P1-2026-0005', productionDate: '2026-11-13', replayed: false, lotId: ID(51), lotNo: 'L2611-0005' },
      }),
    });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/production/runs?run=${ID(1)}`);
  const table = page.getByRole('table', { name: `Postings of ${RUN.code}` });
  await expect(table).toContainText('1,688 PCS');
  await expect(table).toContainText('+47 PCS');
  await expect(table).toContainText('2.78% · provisional');
  await expect(table).toContainText('Not calculable');
  await expect(table).toContainText('Missing: net weight of BRK-A100');

  await page.getByRole('button', { name: 'Add consumed material' }).click();
  await choose(page, page.getByRole('combobox', { name: 'Material and lot 1' }), 'COIL-SPCC-12 · L2611-0001 · 335.500 KG here');
  await choose(page, page.getByRole('combobox', { name: 'How measured 1' }), 'Weighed what is left');
  await page.getByRole('textbox', { name: 'Left 1 (KG)' }).fill('0');
  await page.getByRole('textbox', { name: 'Evidence 1' }).fill('Scale S-01');
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('2000');
  await page.getByRole('checkbox', { name: /No scrap from this run/ }).check();
  await page.getByRole('button', { name: 'Post production', exact: true }).click();
  await page
    .getByRole('alertdialog', { name: /^Post good .+ for .+\?$/ })
    .getByRole('button', { name: 'Post production' })
    .click();
  await expect(page.getByText('2000 pcs reported, but the consumed material allows 1688 pcs.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Why more pieces than the material allows' }).fill('Counter reset mid-shift');
  await axe(page);
  await page.getByRole('button', { name: 'Post production', exact: true }).click();
  await page
    .getByRole('alertdialog', { name: /^Post good .+ for .+\?$/ })
    .getByRole('button', { name: 'Post production' })
    .click();
  await expect(page.getByText('PRD-P1-2026-0005 posted, output lot L2611-0005')).toBeVisible();
  expect(writes[0]).toMatchObject({ noScrap: true });
  expect(writes[0]).not.toHaveProperty('overReportReason');
  expect(writes[1]).toMatchObject({ noScrap: true, overReportReason: 'Counter reset mid-shift', goodQty: '2000' });
});

for (const paired of [false, true]) {
  test(`semi-finished production records ${paired ? 'separate paired lots' : 'the output lot'} at a selected materials location`, async ({ page }) => {
    const writes: unknown[] = [];
    await mockApi(page, '/auth/me', ME([...PRL, 'master.org.view']));
    await mockApi(page, '/query/production.postings?*', page1([]));
    await mockApi(page, '/query/core.items?*', page1([]));
    await mockApi(page, '/query/core.locations?*', page1([{ id: ID(52), code: 'SF-01', name: 'Blank shelf' }]));
    await mockApi(page, `/production/runs/${RUN.id}`, {
      status: 200,
      json: {
        data: {
          ...RUN,
          itemType: 'SEMI_FINISHED',
          inspectionRequired: false,
          pairedOutput: paired ? { itemCode: 'BLANK-LH', itemName: 'Blank left', inspectionRequired: false } : null,
        },
      },
    });
    await page.route('**/api/v1/production/postings', (route) => {
      writes.push(route.request().postDataJSON());
      return route.fulfill({
        json: {
          data: {
            docNo: 'PRD-P1-2026-0001',
            lotNo: paired ? null : 'L2611-0001',
            replayed: false,
            outputLots: paired
              ? [
                  { itemCode: RUN.itemCode, lotNo: 'L2611-0001' },
                  { itemCode: 'BLANK-LH', lotNo: 'L2611-0002' },
                ]
              : [],
          },
        },
      });
    });

    await page.goto(`/production/runs?run=${RUN.id}`);
    await page.getByRole('button', { name: 'Add consumed material' }).click();
    await choose(page, page.getByRole('combobox', { name: 'Material and lot 1' }), 'COIL-SPCC-12 · L2611-0001 · 335.500 KG here');
    await choose(page, page.getByRole('combobox', { name: 'How measured 1' }), 'Weighed what is left');
    await page.getByRole('textbox', { name: 'Left 1 (KG)' }).fill('15');
    await page.getByRole('textbox', { name: 'Evidence 1' }).fill('Scale S-01');
    await page.getByRole('textbox', { name: 'Good (PCS)', exact: true }).fill(paired ? '350' : '650');
    if (paired) {
      await page.getByRole('textbox', { name: 'Second output good (PCS)' }).fill('340');
      await page.getByRole('textbox', { name: 'Second output NG reject (PCS)' }).fill('10');
    }
    await page.getByRole('button', { name: 'Post production', exact: true }).click();
    await expect(page.getByText('Choose where the semi-finished lot was put.')).toBeVisible();
    await choose(page, page.getByRole('combobox', { name: 'Semi-finished destination' }), 'SF-01 · Blank shelf');
    await page.getByRole('button', { name: 'Post production', exact: true }).click();
    await page
      .getByRole('alertdialog', { name: /^Post good .+ for .+\?$/ })
      .getByRole('button', { name: 'Post production' })
      .click();
    await expect(
      page.getByText(
        paired ? `PRD-P1-2026-0001 posted, output lots ${RUN.itemCode} · L2611-0001, BLANK-LH · L2611-0002` : 'PRD-P1-2026-0001 posted, output lot L2611-0001',
      ),
    ).toBeVisible();
    expect(writes).toEqual([
      expect.objectContaining(
        paired
          ? { goodQty: '350', pairedGoodQty: '340', pairedNgRejectQty: '10', semiFinishedLocationId: ID(52) }
          : { goodQty: '650', semiFinishedLocationId: ID(52) },
      ),
    ]);
  });
}

test('two processes at one work center: the run asks which one (A22)', async ({ page }) => {
  const writes: unknown[] = [];
  await mockApi(page, '/auth/me', ME(PRL));
  await mockApi(
    page,
    '/query/planning.work_orders?*',
    page1([{ id: ID(3), code: RUN.workOrderCode, itemCode: RUN.itemCode, itemName: RUN.itemName, qty: '1000', uomCode: 'PCS' }]),
  );
  const stage = (no: number, processName: string) => ({ id: ID(60 + no), no, processName, workCenterId: ID(30), plannedQty: '1000' });
  await page.route('**/api/v1/planning/work-orders/**', (route) =>
    route.fulfill({
      status: 200,
      json: {
        data: {
          id: ID(3),
          code: RUN.workOrderCode,
          itemCode: RUN.itemCode,
          itemName: RUN.itemName,
          qty: '1000',
          uomCode: 'PCS',
          workCenters: [{ id: ID(30), code: 'PRS-200', name: 'Press 200T', opSeq: 10 }],
          stages: [stage(1, 'Blanking'), stage(2, 'Bending')],
        },
      },
    }),
  );
  await page.route('**/api/v1/production/runs', (route) => {
    writes.push(route.request().postDataJSON());
    return route.fulfill({ status: 201, json: { data: { id: ID(1) } } });
  });
  await page.route('**/api/v1/production/runs/**', (route) =>
    route.fulfill({
      status: 200,
      json: { data: { ...RUN, stage: { no: 2, processName: 'Bending', last: false, outputItemCode: 'BRK-A100-BEND', outputItemName: 'Bracket (BEND)' } } },
    }),
  );
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/production/runs?open=1&wo=${ID(3)}`);
  await expect(page.getByText('Several processes run at this work center. Choose the one to run.')).toBeVisible();
  const open = page.getByRole('button', { name: 'Open run' });
  await expect(open).toBeDisabled();
  await choose(page, page.getByRole('combobox', { name: 'Process' }), '2. Bending · 1,000 PCS');
  await axe(page);
  await open.click();
  await expect(page.getByRole('heading', { level: 1, name: RUN.code })).toBeVisible();
  await expect(page.getByText('The line of the next process, at once')).toBeVisible();
  expect(writes).toEqual([{ workOrderId: ID(3), workCenterId: ID(30), machineId: null, note: null, stageId: ID(62) }]);
});
