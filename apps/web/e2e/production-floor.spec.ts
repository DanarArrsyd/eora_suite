import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, problem, SESSION, test, type Page } from './fixtures';

/** A21 PR-5 (D-171, doc 57 §6): Production from the SPK line. The server is mocked; ProductionFloorTest covers the list. */
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-23T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ status: 200, json: { data: rows, meta: { ...META, total: rows.length } } });
const MAT = ['production.run.view', 'materials.issue.view', 'materials.issue.create', 'materials.issue.post', 'planning.wo.view', 'inventory.stock.view'];
// the leader may post an issue but not create one, so taking material is the warehouse's
const PRL = [
  'materials.issue.view',
  'materials.issue.post',
  'production.run.view',
  'production.run.post',
  'production.posting.view',
  'production.posting.post',
  'planning.wo.view',
];
const SUP = [...new Set([...MAT, ...PRL])];

const coil = (atLineQty: string) => ({
  itemId: ID(20),
  itemCode: 'COIL-12',
  itemName: 'SPCC 1.2 x 300 x C',
  requiredQty: '384',
  uomCode: 'KG',
  issuedQty: atLineQty,
  atLineQty,
  baseUomCode: 'KG',
});
const LINE = {
  id: ID(1),
  spkCode: 'SPK-DMO-231226-0001',
  spkStatus: 'RELEASED',
  productionDate: '2026-12-23',
  workCenterId: ID(30),
  workCenterCode: 'PRS-01',
  workCenterName: 'Press line 1',
  machineCode: 'M-200',
  machineName: 'Press 200 t',
  shiftCode: 'S1',
  processName: 'Blanking',
  priority: 1,
  note: null,
  workOrderId: ID(3),
  workOrderCode: 'WO-P1-2026-0002',
  workOrderStatus: 'RELEASED',
  itemCode: 'DMO001',
  itemName: 'BRACKET FRONT',
  partNo: '11111-22J00',
  pairedItemCode: null,
  pairedItemName: null,
  uomCode: 'PCS',
  plannedQty: '1200',
  progress: { doneQty: '0', remainingQty: '1200', openRunId: null as string | null, openRunCode: null as string | null },
  materialOwner: null,
  materials: [coil('0')],
};
const OTHER = {
  ...LINE,
  id: ID(2),
  itemName: 'STAY CENTER',
  partNo: '11111-23J00',
  machineCode: 'M-110',
  workCenterId: ID(31),
  workCenterCode: 'PRS-02',
  workCenterName: 'Press line 2',
  productionDate: '2026-12-22',
  progress: { doneQty: '300', remainingQty: '0', openRunId: null, openRunCode: null },
  materials: [],
};
const WO = {
  id: LINE.workOrderId,
  code: LINE.workOrderCode,
  status: 'RELEASED',
  customerCode: null,
  plantId: SESSION.activePlantId,
  plantCode: 'P1',
  itemCode: LINE.itemCode,
  itemName: LINE.itemName,
  qty: '1200',
  uomCode: 'PCS',
  dueDate: '2026-12-24',
  materials: [{ lineNo: 10, atProductionQty: '0', ...coil('0') }],
  workCenters: [{ id: ID(30), code: 'PRS-01', name: 'Press line 1', opSeq: 10 }],
};
const lot = (n: number, lotNo: string, availableQty: string) => ({
  id: ID(n),
  itemId: ID(20),
  locationId: ID(50),
  locationCode: 'RM-A01',
  lotId: ID(n + 20),
  lotNo,
  availableQty,
  uomCode: 'KG',
  uomDecimals: 3,
});
const RUN = {
  id: ID(9),
  code: 'RUN-P1-2026-0007',
  version: 1,
  status: 'OPEN',
  plantId: SESSION.activePlantId,
  plantCode: 'P1',
  workOrderId: WO.id,
  workOrderCode: WO.code,
  itemType: 'FINISHED',
  itemCode: LINE.itemCode,
  itemName: LINE.itemName,
  uomCode: 'PCS',
  uomDecimals: 0,
  inspectionRequired: true,
  goodQty: '0',
  ngReworkQty: '0',
  ngRejectQty: '0',
  postings: 0,
  pairedOutput: null as null | { itemCode: string; itemName: string; inspectionRequired: boolean },
  atWorkCenter: [
    { itemId: ID(20), itemCode: 'COIL-12', itemName: 'SPCC 1.2 x 300 x C', lotId: ID(60), lotNo: 'L2612-0001', qty: '200', uomCode: 'KG', uomDecimals: 3 },
    { itemId: ID(20), itemCode: 'COIL-12', itemName: 'SPCC 1.2 x 300 x C', lotId: ID(61), lotNo: 'L2612-0002', qty: '184', uomCode: 'KG', uomDecimals: 3 },
  ],
};
const running = { ...LINE, progress: { ...LINE.progress, openRunId: RUN.id, openRunCode: RUN.code }, materials: [coil('384')] };

type Answer = { status: number; json?: unknown };
async function setup(page: Page, permissions: string[], { lines = [LINE, OTHER] as unknown[], run = RUN as unknown, locale = 'en' } = {}) {
  const state = {
    lines,
    run,
    asked: [] as string[],
    posts: [] as { path: string; key: string | undefined; body: unknown }[],
    answers: {} as Record<string, Answer>,
    startedAs: null as unknown[] | null,
  };
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, user: { ...SESSION.user, locale }, permissions } });
  await page.route(/\/api\/v1\/production\/floor\?/, (route) => {
    state.asked.push(new URL(route.request().url()).searchParams.get('date') ?? '-');
    return route.fulfill({ status: 200, json: { data: { plantToday: '2026-12-23', date: '2026-12-23', lines: state.lines } } });
  });
  await mockApi(page, `/planning/work-orders/${WO.id}`, { status: 200, json: { data: WO } });
  await mockApi(page, '/query/inventory.stock?*', page1([lot(40, 'L2612-0001', '200'), lot(41, 'L2612-0002', '500')]));
  await mockApi(
    page,
    '/query/core.items?*',
    page1([{ id: ID(70), code: 'SCRAP-SPCC', name: 'SPCC scrap', baseUomCode: 'KG', baseUomDecimals: 3, status: 'ACTIVE', version: 1 }]),
  );
  await mockApi(page, '/query/production.count_differences?*', page1([]));
  await page.route(`**/api/v1/production/runs/${RUN.id}`, (route) => route.fulfill({ status: 200, json: { data: state.run } }));
  for (const [path, json] of [
    ['inventory/material-issues', { documentId: ID(80), docNo: 'ISS-P1-2026-0004', productionDate: '2026-12-23', replayed: false }],
    ['production/runs', RUN],
    ['production/postings', { documentId: ID(81), docNo: 'PRD-P1-2026-0005', productionDate: '2026-12-23', replayed: false, lotNo: 'FG-DMO-231226-0001' }],
    [`production/runs/${RUN.id}/actions/close`, { ...RUN, status: 'CLOSED' }],
  ] as const) {
    await page.route(`**/api/v1/${path}`, (route) => {
      state.posts.push({ path, key: route.request().headers()['idempotency-key'], body: route.request().postDataJSON() });
      if (path === 'production/runs' && state.startedAs) state.lines = state.startedAs;
      const a = state.answers[path] ?? { status: 201, json: { data: json } };
      return route.fulfill({
        status: a.status,
        json: a.json ?? {},
        headers: { 'content-type': a.status < 300 ? 'application/json' : 'application/problem+json' },
      });
    });
  }
  return state;
}
async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}
const AT = `/production/floor?line=${LINE.id}`;
const left = (page: Page, no: string) => page.getByRole('textbox', { name: `Left of SPCC 1.2 x 300 x C ${no} (KG)` });

test('the lines of the day per work center, each with the next step of the reader', async ({ page }) => {
  const s = await setup(page, MAT);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/production/floor');
  const first = page.getByRole('table', { name: 'SPK lines of PRS-01' });
  await expect(first).toContainText('BRACKET FRONT');
  await expect(first).toContainText('Needs material');
  await expect(page.getByRole('table', { name: 'SPK lines of PRS-02' })).toContainText('from 22 Dec 2026');
  expect(s.asked[0]).toBe('-');
  await axe(page);
  await first.getByRole('button', { name: 'Take material BRACKET FRONT M-200' }).click();
  await expect(page).toHaveURL(new RegExp(`line=${LINE.id}`));
  await expect(page.getByRole('heading', { level: 1, name: 'BRACKET FRONT' })).toBeVisible();
});

test('the operations of one work order on one machine are told apart by their process (UAT T-2)', async ({ page }) => {
  await setup(page, MAT, { lines: [LINE, { ...LINE, id: ID(12), processName: 'Forming', shiftCode: 'S2' }] });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/production/floor');
  const table = page.getByRole('table', { name: 'SPK lines of PRS-01' });
  await expect(table.getByRole('row', { name: /BRACKET FRONT/ })).toHaveCount(2);
  await expect(table.getByRole('row', { name: /BRACKET FRONT/ }).nth(0)).toContainText('Blanking');
  await table.getByRole('button', { name: 'Take material BRACKET FRONT M-200 Forming S2' }).click();
  await expect(page).toHaveURL(new RegExp(`line=${ID(12)}`));
});

test('the warehouse takes the proposed oldest lots to the line in one confirmation', async ({ page }) => {
  const s = await setup(page, MAT);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(AT);
  // 384 needed: all of the older lot and the rest from the next
  await expect(page.getByRole('textbox', { name: 'COIL-12 quantity 1 (KG)' })).toHaveValue('200');
  await expect(page.getByRole('textbox', { name: 'COIL-12 quantity 2 (KG)' })).toHaveValue('184');
  await axe(page);
  await page.getByRole('button', { name: 'Take material' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Take material' }).click();
  await expect(page.getByText('ISS-P1-2026-0004 issued to PRS-01')).toBeVisible();
  expect(s.posts).toHaveLength(1);
  expect(s.posts[0]!.key).toMatch(/^iss-/);
  expect(s.posts[0]!.body).toEqual({
    workOrderId: WO.id,
    workCenterId: ID(30),
    note: null,
    lines: [
      { itemId: ID(20), lotId: ID(60), fromLocationId: ID(50), qty: '200' },
      { itemId: ID(20), lotId: ID(61), fromLocationId: ID(50), qty: '184' },
    ],
  });
  // the material warehouse neither starts nor reports
  await expect(page.getByText('A production leader starts the run.')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Start' })).toHaveCount(0);
});

test('the leader starts, enters what is left and the pieces, and finishes', async ({ page }) => {
  const s = await setup(page, SUP, { lines: [{ ...LINE, materials: [coil('384')] }] });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(AT);
  await expect(page.getByText('Start the run first.')).toBeVisible();
  s.startedAs = [running];
  await page.getByRole('button', { name: 'Start' }).click();
  await expect(page.getByText('RUN-P1-2026-0007 is running.')).toBeVisible();
  expect(s.posts[0]).toMatchObject({ path: 'production/runs', body: { spkLineId: LINE.id } });

  const save = page.getByRole('button', { name: 'Save result' });
  await save.click();
  await expect(page.getByText('Enter what is left.')).toHaveCount(2);
  await left(page, 'L2612-0001').fill('250');
  await expect(page.getByText('More than what is here.')).toBeVisible();
  // the first coil is used up to 15 kg, the second was not touched
  await left(page, 'L2612-0001').fill('15');
  await left(page, 'L2612-0002').fill('184');
  await save.click();
  await expect(page.getByText('Enter the scale or counter you measured with.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Scale or counter' }).fill('Scale S-01');
  await save.click();
  await expect(page.getByText('Enter what was made: good, NG or scrap.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('560');
  await page.getByRole('textbox', { name: 'NG to repair (PCS)' }).fill('12');
  await page.getByRole('checkbox', { name: /^No scrap/ }).check();
  await axe(page);
  await save.click();
  s.run = { ...RUN, postings: 1, goodQty: '560', ngReworkQty: '12' };
  await page.getByRole('alertdialog', { name: 'Post good 560, NG 12 PCS for RUN-P1-2026-0007?' }).getByRole('button', { name: 'Save result' }).click();
  await expect(page.getByText('PRD-P1-2026-0005 posted, output lot FG-DMO-231226-0001')).toBeVisible();
  expect(s.posts[1]!.key).toMatch(/^prd-/);
  expect(s.posts[1]!.body).toEqual({
    runId: RUN.id,
    consumptions: [{ itemId: ID(20), lotId: ID(60), method: 'WEIGHED_REMAINING', qty: '15', evidence: 'Scale S-01' }],
    goodQty: '560',
    ngReworkQty: '12',
    ngRejectQty: null,
    scrap: [],
    note: null,
    noScrap: true,
  });

  // one result per shift: the run is finished, not filled in twice
  await expect(save).toHaveCount(0);
  await page.getByRole('button', { name: 'Finish' }).click();
  await page.getByRole('alertdialog', { name: 'Finish RUN-P1-2026-0007?' }).getByRole('button', { name: 'Finish' }).click();
  await expect(page.getByText('RUN-P1-2026-0007 finished')).toBeVisible();
  expect(s.posts[2]!.path).toContain('/actions/close');
});

test('a lost answer freezes the entry; trying again sends the same request with the same key', async ({ page }) => {
  const s = await setup(page, PRL, { lines: [running] });
  s.answers['production/postings'] = { status: 502 };
  await page.goto(AT);
  await left(page, 'L2612-0001').fill('0');
  await page.getByRole('checkbox', { name: /L2612-0002 not measured/ }).check();
  await expect(page.getByText('Not measured', { exact: true })).toBeVisible();
  await page.getByRole('textbox', { name: 'Why SPCC 1.2 x 300 x C L2612-0002 was not measured' }).fill('Scale broken');
  await page.getByRole('textbox', { name: 'Scale or counter' }).fill('Scale S-01');
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('900');
  const send = async () => {
    await page.getByRole('button', { name: 'Save result' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Save result' }).click();
  };
  // it was posted: the material is gone from the line when the page reads it again
  s.run = { ...RUN, atWorkCenter: [], postings: 1, goodQty: '900' };
  await send();
  await expect(page.getByText(/The server did not answer/)).toBeVisible();
  await expect(page.getByRole('button', { name: 'Finish' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Try again' })).toBeFocused();
  // more pieces than the material allows is a refusal: nothing was posted, the entry may change (BR-OUT-07)
  s.run = RUN;
  s.answers['production/postings'] = problem(422, 'VALIDATION_FAILED', 'Check the request', { errors: { overReportReason: ['More than 880 pieces.'] } });
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByText('More than 880 pieces.')).toBeVisible();
  expect(s.posts[1]).toEqual(s.posts[0]);
  expect((s.posts[0]!.body as { consumptions: unknown[] }).consumptions[1]).toEqual({
    itemId: ID(20),
    lotId: ID(61),
    method: 'UNMEASURED_BY_DIFFERENCE',
    evidence: 'Scale broken',
  });
  await page.getByRole('textbox', { name: 'Why more pieces than the material allows' }).fill('Thin coil');
  delete s.answers['production/postings'];
  await send();
  await expect(page.getByText(/PRD-P1-2026-0005 posted/)).toBeVisible();
  expect(s.posts[2]!.body).toMatchObject({ overReportReason: 'Thin coil' });
});

test('taking material: a lost answer is tried again as it was sent, whatever the stock says meanwhile', async ({ page }) => {
  const s = await setup(page, MAT);
  s.answers['inventory/material-issues'] = { status: 502 };
  await page.goto(AT);
  await expect(page.getByRole('textbox', { name: 'COIL-12 quantity 1 (KG)' })).toHaveValue('200');
  // posted: the first coil left its rack and the work order needs no more
  await mockApi(page, '/query/inventory.stock?*', page1([]));
  await mockApi(page, `/planning/work-orders/${WO.id}`, {
    status: 200,
    json: { data: { ...WO, materials: [{ lineNo: 10, atProductionQty: '384', ...coil('384') }] } },
  });
  await page.getByRole('button', { name: 'Take material' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Take material' }).click();
  await expect(page.getByText(/The server did not answer/)).toBeVisible();
  await expect(page.getByRole('button', { name: 'Take material' })).toBeDisabled();
  s.answers['inventory/material-issues'] = { status: 200, json: { data: { documentId: ID(80), docNo: 'ISS-P1-2026-0004', replayed: true } } };
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByText('ISS-P1-2026-0004 was already issued; nothing new was posted')).toBeVisible();
  expect(s.posts).toHaveLength(2);
  expect(s.posts[1]).toEqual(s.posts[0]);
});

test('company material is not proposed for a customer that supplies its own (D-141)', async ({ page }) => {
  await setup(page, MAT, { lines: [{ ...LINE, materialOwner: 'CUSTOMER' }] });
  await page.goto(AT);
  await expect(page.getByText(/^No lot is proposed/)).toBeVisible();
  await expect(page.getByRole('textbox', { name: /COIL-12 quantity/ })).toHaveCount(0);
  await page.getByRole('button', { name: 'Add COIL-12 lot' }).click();
  await expect(page.getByRole('textbox', { name: 'COIL-12 quantity 1 (KG)' })).toBeVisible();
});

test('nothing is proposed when company material is at the line of a customer that supplies its own (D-172)', async ({ page }) => {
  await setup(page, MAT, { lines: [{ ...LINE, materialOwner: 'NONE' }] });
  await page.goto(AT);
  await expect(page.getByText(/^No lot is proposed: company material is at the line/)).toBeVisible();
  await expect(page.getByRole('textbox', { name: /COIL-12 quantity/ })).toHaveCount(0);
});

test('the leader has no button to take material, and an old page never starts a second run', async ({ page }) => {
  const s = await setup(page, PRL, { lines: [LINE] });
  await page.goto('/production/floor');
  await page.getByRole('button', { name: 'Open BRACKET FRONT M-200' }).click();
  await expect(page.getByText('The material warehouse takes it to the line.')).toBeVisible();
  const start = page.getByRole('button', { name: 'Start' });
  await expect(start).toBeVisible();
  s.lines = [running]; // someone else started it
  await start.click();
  await expect(page.getByText('RUN-P1-2026-0007 was already started on this line')).toBeVisible();
  expect(s.posts).toHaveLength(0);
});

test('finishing the run of an earlier day says so, although the line leaves the list', async ({ page }) => {
  const s = await setup(page, PRL, { lines: [running], run: { ...RUN, postings: 1, goodQty: '5' } });
  await page.goto(AT);
  await page.getByRole('button', { name: 'Finish' }).click();
  s.lines = [];
  await page.getByRole('alertdialog').getByRole('button', { name: 'Finish' }).click();
  await expect(page.getByText('RUN-P1-2026-0007 finished')).toBeVisible();
  await expect(page.getByText('This line is no longer on the list of the day')).toBeVisible();
  await expect(page.getByText('RUN-P1-2026-0007 finished')).toBeVisible();
});

test('two parts made together are entered apart', async ({ page }) => {
  const s = await setup(page, PRL, {
    lines: [{ ...running, pairedItemCode: 'DMO002', pairedItemName: 'BRACKET FRONT LH' }],
    run: { ...RUN, atWorkCenter: RUN.atWorkCenter.slice(0, 1), pairedOutput: { itemCode: 'DMO002', itemName: 'BRACKET FRONT LH', inspectionRequired: true } },
  });
  await page.goto(AT);
  await expect(page.getByRole('heading', { level: 1, name: 'BRACKET FRONT + BRACKET FRONT LH' })).toBeVisible();
  await left(page, 'L2612-0001').fill('20');
  await page.getByRole('textbox', { name: 'Scale or counter' }).fill('S');
  await page.getByRole('textbox', { name: 'Good (PCS)', exact: true }).fill('10');
  await page.getByRole('textbox', { name: 'Second output good (PCS)' }).fill('9');
  await page.getByRole('button', { name: 'Save result' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Save result' }).click();
  await expect(page.getByText(/PRD-P1-2026-0005 posted/)).toBeVisible();
  expect(s.posts[0]!.body).toMatchObject({ goodQty: '10', pairedGoodQty: '9' });
});

test('Indonesian on a phone; an operator reads, no permission is told', async ({ page }) => {
  await setup(page, ['production.run.view', 'production.run.create'], { lines: [running], locale: 'id' });
  await page.setViewportSize({ width: 375, height: 800 });
  await page.goto('/production/floor');
  await expect(page.getByRole('heading', { level: 1, name: 'Produksi' })).toBeVisible();
  await axe(page);
  await page.getByRole('button', { name: 'Buka BRACKET FRONT M-200' }).click();
  await expect(page.getByText('Production leader yang mengisi hasil.')).toBeVisible();
  for (const width of [375, 390, 768, 1024, 1440, 1920]) {
    await page.setViewportSize({ width, height: 800 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), `${width}`).toBeLessThanOrEqual(0);
  }
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['delivery.shipment.view'] } });
  await page.goto('/production/floor');
  await expect(page.getByText('Production is not available for your roles')).toBeVisible();
});

/* A22 (D-173, doc 58 §4.1, §4.5): a work order with several processes. */
const blank = (atLineQty: string) => ({ processName: 'Blanking', itemId: ID(25), itemCode: 'DMO001-BLANK', itemName: 'BRACKET FRONT (BLANK)', atLineQty });
const BEND = {
  ...LINE,
  id: ID(5),
  processName: 'Bending',
  plannedQty: '1000',
  progress: { ...LINE.progress, remainingQty: '1000', counted: true, reportedBy: null },
  ownMaterials: true,
  before: blank('0'),
  materials: [] as unknown[],
};
const leftoverBlank = {
  ...coil('0'),
  itemId: ID(25),
  itemCode: 'DMO001-BLANK',
  itemName: 'BRACKET FRONT (BLANK)',
  requiredQty: '200',
  uomCode: 'PCS',
  baseUomCode: 'PCS',
  leftover: true,
};
const BEND_RUN = {
  ...RUN,
  stage: { no: 2, processName: 'Bending', last: true, outputItemCode: null, outputItemName: null },
  atWorkCenter: [
    {
      itemId: ID(25),
      itemCode: 'DMO001-BLANK',
      itemName: 'BRACKET FRONT (BLANK)',
      lotId: ID(65),
      lotNo: 'L2612-0009',
      qty: '1000',
      uomCode: 'PCS',
      uomDecimals: 0,
      fromBefore: true,
    },
  ],
};
const bending = { ...BEND, before: blank('1000'), progress: { ...BEND.progress, openRunId: RUN.id, openRunCode: RUN.code } };
const AT_BEND = `/production/floor?line=${BEND.id}`;
const blanksLeft = (page: Page) => page.getByRole('textbox', { name: 'Left of BRACKET FRONT (BLANK) L2612-0009 (PCS)' });

test('a process waits for the one before it, and one that is not counted says where it is reported', async ({ page }) => {
  const along = {
    ...BEND,
    id: ID(6),
    processName: 'Trimming',
    before: null,
    progress: { ...BEND.progress, counted: false, reportedBy: { opSeq: 30, processName: 'Bending' } },
  };
  const s = await setup(page, SUP, { lines: [BEND, along] });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/production/floor');
  const table = page.getByRole('table', { name: 'SPK lines of PRS-01' });
  await expect(table).toContainText('Waiting for Blanking');
  await expect(table).toContainText('Reported at Bending');
  await axe(page);
  await page.goto(AT_BEND);
  await expect(page.getByText(/^Nothing from Blanking is at the line now/)).toBeVisible();
  await expect(page.getByRole('button', { name: 'Start' })).toBeDisabled();
  await page.goto(`/production/floor?line=${along.id}`);
  await expect(page.getByText(/^The pieces of this process are counted at Bending/)).toBeVisible();
  await expect(page.getByRole('button', { name: 'Start' })).toHaveCount(0);
  // blanks at the line: it can start, although it fetches nothing
  s.lines = [{ ...BEND, before: blank('1000') }];
  await page.goto(AT_BEND);
  await expect(page.getByText('BRACKET FRONT (BLANK), 1,000 PCS here')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Start' })).toBeEnabled();
});

test('a process also needs its own material: without the nut it is not ready, although the blanks are there (D-175)', async ({ page }) => {
  const nut = (atLineQty: string) => ({
    ...coil(atLineQty),
    itemId: ID(21),
    itemCode: 'NUT-M8',
    itemName: 'Weld nut M8',
    requiredQty: '2000',
    uomCode: 'PCS',
    baseUomCode: 'PCS',
  });
  const s = await setup(page, PRL, { lines: [{ ...BEND, before: blank('1000'), materials: [nut('0')] }] });
  await page.goto('/production/floor');
  const table = page.getByRole('table', { name: 'SPK lines of PRS-01' });
  await expect(table).toContainText('Needs material');
  await page.goto(AT_BEND);
  await expect(page.getByText('Not at the line yet: Weld nut M8. Take it first.')).toBeVisible();
  // the first process too: the coil is there, the nut is not
  s.lines = [{ ...BEND, before: null, materials: [coil('384'), nut('0')] }];
  await page.goto('/production/floor');
  await expect(table).toContainText('Needs material');
  await page.goto(AT_BEND);
  await expect(page.getByText('Not at the line yet: Weld nut M8. Take it first.')).toBeVisible();
  s.lines = [{ ...BEND, before: blank('1000'), materials: [nut('2000')] }];
  await page.goto('/production/floor');
  await expect(table).toContainText('Ready to start');
});

test('a line of a closed work order offers nothing more, although pieces were left to make (V-8)', async ({ page }) => {
  await setup(page, SUP, { lines: [{ ...BEND, workOrderStatus: 'CLOSED', before: blank('0'), materials: [leftoverBlank] }] });
  await page.goto('/production/floor');
  const table = page.getByRole('table', { name: 'SPK lines of PRS-01' });
  await expect(table).toContainText('Work order closed');
  await expect(table.getByRole('button', { name: /^Take material/ })).toHaveCount(0);
  // the button stays clear of the lines above and below it (D-176)
  const [button, row] = [table.getByRole('button', { name: /^Open/ }), table.locator('tbody tr').first()];
  await expect(button).toHaveJSProperty('offsetHeight', 28);
  await expect(row).toHaveJSProperty('offsetHeight', 40);
  await page.goto(AT_BEND);
  await expect(page.getByText(/takes no more material or results/)).toBeVisible();
  await expect(page.getByRole('button', { name: /^(Start|Take material)/ })).toHaveCount(0);
});

test('a line of a cancelled work order says so; company material a customer job cannot enter holds nothing up (D-175)', async ({ page }) => {
  const nut = { ...coil('0'), itemId: ID(21), itemCode: 'NUT-M8', itemName: 'Weld nut M8', uomCode: 'PCS', baseUomCode: 'PCS' };
  const s = await setup(page, PRL, { lines: [{ ...BEND, workOrderStatus: 'CANCELLED', before: blank('0') }] });
  await page.goto('/production/floor');
  const table = page.getByRole('table', { name: 'SPK lines of PRS-01' });
  await expect(table).toContainText('Work order cancelled');
  const job = { ...BEND, before: blank('1000'), materialOwner: 'CUSTOMER' };
  s.lines = [{ ...job, materials: [{ ...nut, neededForResult: false }] }];
  await page.goto('/production/floor');
  await expect(table).toContainText('Ready to start');
  // the customer has nuts of its own in the rack: they are needed
  s.lines = [{ ...job, materials: [{ ...nut, neededForResult: true }] }];
  await page.goto('/production/floor');
  await expect(table).toContainText('Needs material');
});

test('leftover blanks are proposed at the process that uses them, the coil is not', async ({ page }) => {
  const s = await setup(page, MAT, { lines: [{ ...BEND, materials: [leftoverBlank] }] });
  await mockApi(page, '/query/inventory.stock?*', page1([{ ...lot(45, 'L2611-0004', '200'), itemId: ID(25), uomCode: 'PCS', uomDecimals: 0 }]));
  await page.goto(AT_BEND);
  await expect(page.getByRole('textbox', { name: 'DMO001-BLANK quantity 1 (PCS)' })).toHaveValue('200');
  await expect(page.getByText('COIL-12')).toHaveCount(0);
  await page.getByRole('button', { name: 'Take material' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Take material' }).click();
  await expect(page.getByText('ISS-P1-2026-0004 issued to PRS-01')).toBeVisible();
  expect(s.posts[0]!.body).toMatchObject({ lines: [{ itemId: ID(25), lotId: ID(65), qty: '200' }] });
});

test('50 blanks nobody accounted for are shown while typing and saved, with a reason or without (4.5)', async ({ page }) => {
  const s = await setup(page, PRL, { lines: [bending], run: BEND_RUN });
  await page.goto(AT_BEND);
  // pieces are counted: no scale, and nothing left unmeasured
  await expect(page.getByRole('textbox', { name: 'Scale or counter' })).toHaveCount(0);
  await expect(page.getByRole('checkbox', { name: /not measured/ })).toHaveCount(0);
  await blanksLeft(page).fill('150');
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('790');
  await expect(page.getByText('60 PCS not accounted for')).toBeVisible();
  await page.getByRole('textbox', { name: 'NG reject (PCS)' }).fill('10');
  await expect(page.getByText('50 PCS not accounted for')).toBeVisible();
  await expect(page.getByText('850 PCS used, 800 PCS good + NG. The reason may follow later.')).toBeVisible();
  await axe(page);
  // a note needs a reason
  await page.getByRole('textbox', { name: 'Note on the difference' }).fill('Red bin');
  await page.getByRole('button', { name: 'Save result' }).click();
  await expect(page.getByText('Choose a reason for the note, or clear the note.').first()).toBeVisible();
  await expect(page.getByRole('combobox', { name: 'Reason' })).toHaveAttribute('aria-invalid', 'true');
  await page.getByRole('textbox', { name: 'Note on the difference' }).fill('');
  const send = async () => {
    await page.getByRole('button', { name: 'Save result' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Save result' }).click();
  };
  s.answers['production/postings'] = { status: 502 };
  await send();
  await expect(page.getByText(/The server did not answer/)).toBeVisible();
  s.answers['production/postings'] = {
    status: 201,
    json: { data: { documentId: ID(81), docNo: 'PRD-P1-2026-0005', replayed: false, lotNo: 'FG-1', difference: { id: ID(90), qty: '50', cause: null } } },
  };
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByText('PRD-P1-2026-0005 posted, output lot FG-1. A difference of 50 PCS was recorded.')).toBeVisible();
  expect(s.posts[1]).toEqual(s.posts[0]);
  expect(s.posts[0]!.body).toMatchObject({
    consumptions: [{ itemId: ID(25), lotId: ID(65), method: 'COUNTED_REMAINING', qty: '150', evidence: 'Counted' }],
    goodQty: '790',
    ngRejectQty: '10',
  });
  expect(s.posts[0]!.body).not.toHaveProperty('differenceCause');
});

test('a reason chosen at once goes with the result; more made than used is stopped before it is sent', async ({ page }) => {
  const s = await setup(page, PRL, {
    lines: [bending],
    run: { ...BEND_RUN, stage: { no: 2, processName: 'Bending', last: false, outputItemCode: 'DMO001-BEND', outputItemName: 'BRACKET FRONT (BEND)' } },
  });
  await page.goto(AT_BEND);
  await blanksLeft(page).fill('150');
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('900');
  await page.getByRole('button', { name: 'Save result' }).click();
  await expect(page.getByText(/^900 PCS made, but only 850 PCS of the previous process was used/)).toBeVisible();
  expect(s.posts).toHaveLength(0);
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('800');
  await choose(page, page.getByRole('combobox', { name: 'Reason' }), 'Trial or setup');
  await page.getByRole('button', { name: 'Save result' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Save result' }).click();
  await expect(
    page.getByText(
      /800 PCS good went to the line of the next process as BRACKET FRONT \(BEND\)\. A difference|to the line of the next process as BRACKET FRONT \(BEND\)\.$/,
    ),
  ).toBeVisible();
  expect(s.posts[0]!.body).toMatchObject({ goodQty: '800', differenceCause: 'SETUP' });
});

test('the leader counts what is left and sends it back; the request then waits for the warehouse', async ({ page }) => {
  const s = await setup(page, [...PRL, 'materials.return.submit', 'materials.return.view'], {
    lines: [{ ...BEND, before: blank('200'), progress: { ...BEND.progress, doneQty: '800', remainingQty: '200' } }],
  });
  await mockApi(
    page,
    '/query/inventory.material_at_production?*',
    page1([
      { id: ID(95), itemId: ID(25), itemName: 'BRACKET FRONT (BLANK)', lotId: ID(65), lotNo: 'L2612-0009', workCenterId: ID(30), qty: '200', uomCode: 'PCS' },
    ]),
  );
  await mockApi(page, '/query/materials.returns?*', page1([]));
  await page.route('**/api/v1/inventory/material-returns', (route) => {
    s.posts.push({ path: 'returns', key: route.request().headers()['idempotency-key'], body: route.request().postDataJSON() });
    return route.fulfill({ status: 201, json: { data: { documentId: ID(96), replayed: false, status: 'SUBMITTED' } } });
  });
  await page.setViewportSize({ width: 375, height: 800 });
  await page.goto(AT_BEND);
  const counted = page.getByRole('textbox', { name: 'Counted (PCS) BRACKET FRONT (BLANK) L2612-0009' });
  await counted.fill('250');
  await page.getByRole('button', { name: 'Return to the warehouse' }).click();
  await expect(page.getByText('More than what is here.')).toBeVisible();
  await expect(counted).toBeFocused();
  await expect(counted).toHaveAttribute('aria-invalid', 'true');
  await counted.fill('150');
  await expect(page.getByText(/^50 PCS less than expected/)).toBeVisible();
  await axe(page);
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
  await mockApi(page, '/query/materials.returns?*', page1([{ id: ID(96), lotNo: 'L2612-0009', askedQty: '150', uomCode: 'PCS' }]));
  await page.getByRole('button', { name: 'Return to the warehouse' }).click();
  await page.getByRole('alertdialog', { name: 'Return 150 PCS to the warehouse?' }).getByRole('button', { name: 'Return to the warehouse' }).click();
  await expect(page.getByText('Return of 150 PCS is waiting for the warehouse.')).toBeVisible();
  // the form is gone: the focus goes on at the message
  await expect(page.getByRole('status').filter({ hasText: 'Return of 150 PCS requested' }).first()).toBeFocused();
  expect(s.posts[0]!.body).toEqual({ workOrderId: WO.id, workCenterId: ID(30), itemId: ID(25), lotId: ID(65), qty: '150', nothingLeft: true, note: null });
});

test('open differences are told on the list, only while there are any', async ({ page }) => {
  await setup(page, PRL);
  await mockApi(page, '/query/production.count_differences?*', { status: 200, json: { data: [{ id: ID(97) }], meta: { ...META, total: 3 } } });
  await page.goto('/production/floor');
  await expect(page.getByText('3 count differences without a reason')).toBeVisible();
  await expect(page.getByRole('link', { name: 'See differences' })).toHaveAttribute(
    'href',
    `/production/count-differences?f.causeMissing=true&f.plantId=${SESSION.activePlantId}`,
  );
});

test('from Blanking to Bending of one work order: the stock of the leftovers is read, not the one of the coil', async ({ page }) => {
  const first = { ...BEND, id: ID(7), processName: 'Blanking', before: null, materials: [coil('0')] };
  await setup(page, MAT, { lines: [first, { ...BEND, materials: [leftoverBlank] }] });
  await page.route('**/api/v1/query/inventory.stock?*', (route) => {
    const blanks = decodeURIComponent(route.request().url()).includes(ID(25));
    return route.fulfill(
      page1([blanks ? { ...lot(45, 'L2611-0004', '200'), itemId: ID(25), uomCode: 'PCS', uomDecimals: 0 } : lot(44, 'L2611-0001', '500')]) as {
        status: number;
        json: unknown;
      },
    );
  });
  await page.goto(`/production/floor?line=${first.id}`);
  await expect(page.getByRole('textbox', { name: /quantity 1/ })).toBeVisible();
  await page.getByRole('link', { name: 'All lines' }).click();
  await page
    .getByRole('button', { name: /Bending/ })
    .or(page.getByRole('row', { name: /Bending/ }).getByRole('button'))
    .first()
    .click();
  await expect(page.getByRole('textbox', { name: 'DMO001-BLANK quantity 1 (PCS)' })).toHaveValue('200');
});

test('a return whose answer never came keeps its key, also when the page cannot refresh', async ({ page }) => {
  const s = await setup(page, [...PRL, 'materials.return.submit', 'materials.return.view'], {
    lines: [{ ...BEND, before: blank('200'), progress: { ...BEND.progress, doneQty: '800', remainingQty: '200' } }],
  });
  let down = false;
  const rows = page1([
    { id: ID(95), itemId: ID(25), itemName: 'BRACKET FRONT (BLANK)', lotId: ID(65), lotNo: 'L2612-0009', workCenterId: ID(30), qty: '200', uomCode: 'PCS' },
  ]);
  await page.route('**/api/v1/query/inventory.material_at_production?*', (route) =>
    route.fulfill(down ? { status: 502 } : (rows as { status: number; json: unknown })),
  );
  await mockApi(page, '/query/materials.returns?*', page1([]));
  await page.route('**/api/v1/inventory/material-returns', (route) => {
    s.posts.push({ path: 'returns', key: route.request().headers()['idempotency-key'], body: route.request().postDataJSON() });
    return down ? route.fulfill({ status: 502 }) : route.fulfill({ status: 201, json: { data: { documentId: ID(96), replayed: false, status: 'SUBMITTED' } } });
  });
  await page.goto(AT_BEND);
  await page.getByRole('textbox', { name: /^Counted \(PCS\)/ }).fill('200');
  down = true;
  await page.getByRole('button', { name: /^Return to the warehouse/ }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Return to the warehouse' }).click();
  await expect(page.getByText(/The server did not answer/)).toBeVisible();
  await page.waitForTimeout(4000);
  down = false;
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByText('Return of 200 PCS requested; the warehouse receives it')).toBeVisible();
  expect(s.posts).toHaveLength(2);
  expect(s.posts[1]).toEqual(s.posts[0]);
});
