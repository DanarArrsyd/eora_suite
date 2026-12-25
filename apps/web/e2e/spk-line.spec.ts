import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, SESSION, test, type Page } from './fixtures';

/*
 * SPK per Line (doc 38, D-138): the planner plans and releases; production reads the released SPK and starts a run from a
 * line (slice 3); the planner carries a closed SPK's remaining to a later day (slice 3). Mocked API.
 */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const META = { total: 1, page: { number: 1, size: 20 }, asOf: '2026-11-19T02:00:00Z', timezone: 'Asia/Jakarta' };

const LINE = {
  id: ID(20),
  lineNo: 1,
  workOrderId: ID(30),
  workOrderCode: 'WO-P1-2026-0003',
  workOrderStatus: 'IN_PROGRESS',
  itemCode: 'BRK-A100',
  itemName: 'Bracket front A100',
  workOrderQty: '300',
  uomCode: 'PCS',
  dueDate: '2026-11-21',
  routingOperationId: ID(40),
  opSeq: 10,
  opCount: 2,
  processName: 'Blanking',
  machineId: ID(50),
  machineCode: 'M-PRS200',
  machineName: 'Mechanical press 200 t',
  shiftId: null,
  shiftCode: null,
  plannedQty: '300',
  priority: 1,
  setupMinutes: '0',
  qcSampleMinutes: '5',
  note: null,
  sph: '900',
  hours: '0.417',
  lineKey: ID(21),
  carriedFromSpk: null as string | null,
  progress: {
    goodQty: '0',
    ngReworkQty: '0',
    ngRejectQty: '0',
    scrapKg: '0',
    doneQty: '0',
    remainingQty: '300',
    runs: 0,
    openRuns: 0,
    openRunId: null as string | null,
    openRunCode: null as string | null,
    started: false,
  },
};
const SPK = {
  id: ID(10),
  code: null as string | null,
  version: 1,
  status: 'DRAFT',
  plantId: SESSION.plants[0]!.id,
  plantCode: 'P1',
  workCenterId: ID(60),
  workCenterCode: 'PRS-200',
  workCenterName: 'Press line 200 t',
  productionDate: '2026-11-19',
  revision: 1,
  previousId: null,
  reference: null,
  note: null,
  revisionReason: null,
  lineCount: 0,
  releasedAt: null as string | null,
  releasedByName: null as string | null,
  lines: [] as (typeof LINE)[],
  machineLoad: [] as unknown[],
  hoursPerShift: '7.5',
  revisions: [{ id: ID(10), revision: 1, status: 'DRAFT', reason: null }],
};
const LOAD = [
  {
    machineId: ID(50),
    machineCode: 'M-PRS200',
    machineName: 'Mechanical press 200 t',
    hours: '0.417',
    notCalculableLines: 0,
    capacityHours: '7.5',
    balanceHours: '7.083',
    overloaded: false,
    shifts: [{ shiftId: null, shiftCode: null, hours: '0.417', capacityHours: '7.5', balanceHours: '7.083', overloaded: false }],
  },
];
const OPTIONS = {
  operations: [
    {
      workOrderId: ID(30),
      workOrderCode: 'WO-P1-2026-0003',
      workOrderStatus: 'IN_PROGRESS',
      itemCode: 'BRK-A100',
      itemName: 'Bracket front A100',
      qty: '300',
      uomCode: 'PCS',
      dueDate: '2026-11-21',
      operationId: ID(40),
      opSeq: 10,
      processName: 'Blanking',
      setupMinutes: '0',
      sph: '900',
    },
  ],
  machines: [{ id: ID(50), code: 'M-PRS200', name: 'Mechanical press 200 t' }],
  shifts: [{ id: ID(70), code: 'S1', name: 'Shift 1' }],
};

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('spk line: the planner plans a released WO operation on a machine, sees the load and releases it', async ({ page }) => {
  await mockApi(page, '/auth/me', {
    status: 200,
    json: { ...SESSION, permissions: [...SESSION.permissions, 'production.spk.create', 'production.spk.release', 'production.spk.close'] },
  });
  let current = { ...SPK };
  const writes: { method: string; url: string; body: unknown; ifMatch?: string }[] = [];
  let holdNextWrite: Promise<void> | null = null;
  await page.route(`**/api/v1/production/spk/${SPK.id}**`, async (route) => {
    const req = route.request();
    const url = req.url();
    if (url.includes('/options')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: OPTIONS }) });
    if (req.method() === 'GET') return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: current }) });
    writes.push({ method: req.method(), url, body: req.postDataJSON(), ifMatch: req.headers()['if-match'] });
    const held = holdNextWrite;
    holdNextWrite = null;
    if (held) await held;
    current =
      req.method() === 'PUT'
        ? { ...current, version: 2, lineCount: 1, lines: [LINE], machineLoad: LOAD }
        : { ...current, version: 3, status: 'RELEASED', code: 'SPK-STP-191126-0001', releasedAt: '2026-11-19T12:22:00Z', releasedByName: 'Review User' };
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: current }) });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/ppic/spk-line?spk=${SPK.id}`);
  await expect(page.getByRole('heading', { level: 1, name: 'Draft SPK' })).toBeVisible();
  await choose(page, page.getByRole('combobox', { name: 'Work order operation' }), /^WO-P1-2026-0003 · BRK-A100 · Blanking \(op 10\)/);
  await choose(page, page.getByRole('combobox', { name: 'Machine' }), 'M-PRS200 · Mechanical press 200 t');
  await page.getByRole('textbox', { name: 'Planned qty (PCS)' }).fill('300');
  // unsaved edits block the release: it would send the saved plan, not the one on screen
  await expect(page.getByRole('button', { name: 'Release to production' })).toBeDisabled();
  // while the save runs the editor takes no edits: they would be dropped by the refresh (Codex on #97)
  let finishSave = () => {};
  const saveHeld = new Promise<void>((resolve) => (finishSave = resolve));
  holdNextWrite = saveHeld;
  await page.getByRole('button', { name: 'Save SPK' }).click();
  await expect(page.getByRole('textbox', { name: 'Planned qty (PCS)' })).toBeDisabled();
  finishSave();
  await expect(page.getByText('SPK saved')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Release to production' })).toBeEnabled();
  // an edit after saving blocks the release again until it is saved
  await page.getByRole('textbox', { name: 'Planned qty (PCS)' }).fill('320');
  await expect(page.getByRole('button', { name: 'Release to production' })).toBeDisabled();
  await expect(page.getByText('Unsaved changes')).toBeVisible();
  await page.getByRole('button', { name: 'Save SPK' }).click();
  await expect(page.getByRole('button', { name: 'Release to production' })).toBeEnabled();
  expect(writes[0]).toMatchObject({
    method: 'PUT',
    ifMatch: '"1"',
    body: {
      lines: [{ workOrderId: ID(30), routingOperationId: ID(40), machineId: ID(50), plannedQty: '300', priority: 1, shiftId: null, qcSampleMinutes: 5 }],
    },
  });
  await expect(page.getByRole('list', { name: 'Machine load' })).toContainText('0.417 h of 7.5 h · 7.083 h left');
  await axe(page);

  await page.getByRole('button', { name: 'Release to production' }).click();
  await page
    .getByRole('alertdialog', { name: /^Release .+ to .+\?$/ })
    .getByRole('button', { name: 'Release' })
    .click();
  await expect(page.getByText('SPK-STP-191126-0001 released to production')).toBeVisible();
  expect(writes[2]).toMatchObject({ method: 'POST', ifMatch: '"2"' });
  expect(writes[2]!.url).toContain('/actions/release');
  await expect(page.getByRole('heading', { level: 1, name: 'SPK-STP-191126-0001' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Revise' })).toBeVisible();
});

test('spk line: production reads the released SPKs of its plant, also on a phone, without plan actions', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['production.spk.view', 'production.run.view', 'production.run.post'] } });
  const released = {
    ...SPK,
    status: 'RELEASED',
    code: 'SPK-STP-191126-0001',
    version: 3,
    lineCount: 1,
    lines: [
      { ...LINE, note: 'Use coil from rack 2' },
      // a second line production already runs: 120 good + 8 NG of 200, its run still open
      {
        ...LINE,
        id: ID(22),
        lineNo: 2,
        lineKey: ID(23),
        plannedQty: '200',
        progress: {
          ...LINE.progress,
          goodQty: '120',
          ngReworkQty: '5',
          ngRejectQty: '3',
          scrapKg: '4.5',
          doneQty: '128',
          remainingQty: '72',
          runs: 1,
          openRuns: 1,
          openRunId: ID(90),
          openRunCode: 'RUN-P1-2026-0007',
          started: true,
        },
      },
    ],
    // shift 1 over by 1 h while shift 2 has room: the day shows 5 h left and names the over-full shift (Codex on #97)
    machineLoad: [
      {
        ...LOAD[0],
        hours: '9',
        capacityHours: '14',
        balanceHours: '5',
        overloaded: true,
        shifts: [
          { shiftId: ID(70), shiftCode: 'S1', hours: '8', capacityHours: '7', balanceHours: '-1', overloaded: true },
          { shiftId: ID(71), shiftCode: 'S2', hours: '1', capacityHours: '7', balanceHours: '6', overloaded: false },
        ],
      },
    ],
    releasedAt: '2026-11-19T12:22:00Z',
    releasedByName: 'Planner',
  };
  const listUrls: string[] = [];
  await page.route('**/api/v1/query/production.spk?*', (route) => {
    listUrls.push(route.request().url());
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [released], meta: META }) });
  });
  await mockApi(page, `/production/spk/${SPK.id}`, { status: 200, json: { data: released } });

  for (const width of [1440, 390]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/production/spk-line');
    await expect(page.getByRole('heading', { level: 1, name: 'SPK Line' })).toBeVisible();
    await expect(page.getByText('SPK-STP-191126-0001').first()).toBeVisible();
    await expect(page.getByRole('button', { name: 'New SPK' })).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await axe(page);
  }
  // production sees released and closed SPKs only
  expect(decodeURIComponent(listUrls.at(-1) ?? '')).toContain('RELEASED');
  // its Status filter narrows within them (Codex on #97): Closed only asks for CLOSED alone
  await page.goto('/production/spk-line?f.status=CLOSED');
  await expect(page.getByText('SPK-STP-191126-0001').first()).toBeVisible();
  const narrowed = decodeURIComponent(listUrls.at(-1) ?? '');
  expect(narrowed).toContain('CLOSED');
  expect(narrowed).not.toContain('RELEASED');

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/production/spk-line?spk=${SPK.id}`);
  await expect(page.getByRole('heading', { level: 1, name: 'SPK-STP-191126-0001' })).toBeVisible();
  await expect(page.getByRole('table', { name: 'Lines of SPK-STP-191126-0001' })).toContainText('WO-P1-2026-0003');
  await expect(page.getByRole('list', { name: 'Machine load' })).toContainText('9 h of 14 h · 5 h left · S1 1 h over');
  // the planner's line note reaches production (Codex on #97)
  await expect(page.getByRole('table', { name: 'Lines of SPK-STP-191126-0001' })).toContainText('Use coil from rack 2');
  await expect(page.getByRole('button', { name: 'Revise' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Close SPK' })).toHaveCount(0);
  // plan vs actual per line (slice 3): made = good + NG, remaining = planned − made; scrap is weighed, never pieces
  const table = page.getByRole('table', { name: 'Lines of SPK-STP-191126-0001' });
  await expect(table).toContainText('Good 120 · NG 8 · scrap 4.500 kg');
  await expect(table).toContainText('No run yet');
  await expect(page.getByRole('button', { name: 'Open RUN-P1-2026-0007' })).toBeVisible();
  await axe(page);

  // the SPK LINE form downloads as an Excel sheet to print (slice 4)
  await page.route(`**/api/v1/production/spk/${SPK.id}/export`, (route) =>
    route.fulfill({
      status: 200,
      headers: {
        'Content-Type': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'Content-Disposition': 'attachment; filename=SPK-STP-191126-0001.xlsx',
      },
      body: 'xlsx',
    }),
  );
  const [file] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Download Excel' }).click()]);
  expect(file.suggestedFilename()).toBe('SPK-STP-191126-0001.xlsx');
  // and as a printed PDF (D-150)
  await page.route(`**/api/v1/production/spk/${SPK.id}/pdf`, (route) =>
    route.fulfill({
      status: 200,
      headers: { 'Content-Type': 'application/pdf', 'Content-Disposition': 'attachment; filename="SPK-STP-191126-0001.pdf"' },
      body: '%PDF-1.7',
    }),
  );
  const [pdf] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Download PDF' }).click()]);
  expect(pdf.suggestedFilename()).toBe('SPK-STP-191126-0001.pdf');

  // someone else started the line meanwhile: the refusal names the run and the row offers it (D-172)
  const taken = { ...released.lines[1]!.progress, openRunId: ID(92), openRunCode: 'RUN-P1-2026-0008' };
  await page.route('**/api/v1/production/runs', (route) =>
    route.fulfill({
      status: 409,
      contentType: 'application/problem+json',
      body: JSON.stringify({
        code: 'INVALID_STATE_TRANSITION',
        title: 'Run already open',
        status: 409,
        detail: 'RUN-P1-2026-0008 is already open on this SPK line.',
      }),
    }),
  );
  await mockApi(page, `/production/spk/${SPK.id}`, {
    status: 200,
    json: { data: { ...released, lines: [{ ...released.lines[0]!, progress: taken }, released.lines[1]] } },
  });
  await page.getByRole('button', { name: 'Start run for WO-P1-2026-0003 on M-PRS200' }).click();
  await expect(page.getByText('RUN-P1-2026-0008 is already open on this SPK line.')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Open RUN-P1-2026-0008' })).toBeVisible();
  await mockApi(page, `/production/spk/${SPK.id}`, { status: 200, json: { data: released } });
  await page.reload();

  // Start run takes the line: the run gets its work order, line and machine on the server
  const runBodies: unknown[] = [];
  await page.route('**/api/v1/production/runs', (route) => {
    runBodies.push(route.request().postDataJSON());
    return route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ data: { id: ID(91) } }) });
  });
  await page.getByRole('button', { name: 'Start run for WO-P1-2026-0003 on M-PRS200' }).click();
  await page.waitForURL(`**/production/runs?run=${ID(91)}`);
  expect(runBodies).toEqual([{ spkLineId: LINE.id }]);
});

test('spk line: the planner carries what a closed SPK did not make to a draft SPK of a later day', async ({ page }) => {
  await mockApi(page, '/auth/me', {
    status: 200,
    json: { ...SESSION, permissions: [...SESSION.permissions, 'production.spk.create', 'production.spk.release', 'production.spk.close'] },
  });
  const closed = {
    ...SPK,
    status: 'CLOSED',
    code: 'SPK-STP-191126-0001',
    version: 4,
    lineCount: 2,
    lines: [
      { ...LINE, progress: { ...LINE.progress, goodQty: '300', doneQty: '300', remainingQty: '0', runs: 1, started: true } },
      {
        ...LINE,
        id: ID(22),
        lineNo: 2,
        lineKey: ID(23),
        plannedQty: '200',
        progress: { ...LINE.progress, goodQty: '120', ngRejectQty: '8', doneQty: '128', remainingQty: '72', runs: 1, started: true },
      },
    ],
    machineLoad: LOAD,
  };
  const target = {
    ...SPK,
    id: ID(11),
    productionDate: '2026-11-20',
    note: 'Carry-over from SPK-STP-191126-0001',
    lines: [
      { ...LINE, id: ID(24), lineKey: ID(25), plannedQty: '72', carriedFromSpk: 'SPK-STP-191126-0001', progress: { ...LINE.progress, remainingQty: '72' } },
    ],
  };
  await mockApi(page, `/production/spk/${SPK.id}`, { status: 200, json: { data: closed } });
  await mockApi(page, `/production/spk/${ID(11)}`, { status: 200, json: { data: target } });
  await mockApi(page, `/production/spk/${ID(11)}/options`, { status: 200, json: { data: OPTIONS } });
  const carried: { body: unknown; ifMatch?: string }[] = [];
  await page.route(`**/api/v1/production/spk/${SPK.id}/actions/carry-over`, (route) => {
    carried.push({ body: route.request().postDataJSON(), ifMatch: route.request().headers()['if-match'] });
    return route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({ data: target, meta: { carriedFrom: closed.code, carried: 1, skipped: [] } }),
    });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/ppic/spk-line?spk=${SPK.id}`);
  await expect(page.getByRole('heading', { level: 1, name: 'SPK-STP-191126-0001' })).toBeVisible();
  await page.getByRole('button', { name: 'Carry over remaining' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Carry over SPK-STP-191126-0001' })).toBeVisible();
  // only the line with something left is carried: 200 − (120 + 8) = 72
  const lines = page.getByRole('table', { name: 'Lines to carry over' });
  await expect(lines.getByRole('row')).toHaveCount(2);
  await expect(lines).toContainText('72');
  await axe(page);
  await page.getByRole('button', { name: 'Carry over', exact: true }).click();
  await expect(page.getByText('Remaining carried over from SPK-STP-191126-0001. Review the lines and release the SPK.')).toBeVisible();
  expect(carried).toHaveLength(1);
  expect(carried[0]!.ifMatch).toBe('"4"');
  expect(carried[0]!.body).toMatchObject({ productionDate: expect.stringMatching(/^\d{4}-\d{2}-\d{2}$/) });
  // the carried line names where it came from on the draft the planner reviews
  await expect(page.getByText(/carried over from SPK-STP-191126-0001/).first()).toBeVisible();
  // a line the server could not carry is shown before leaving the page (Codex on #114)
  await page.goto(`/ppic/spk-line?carry=${SPK.id}`);
  await page.route(`**/api/v1/production/spk/${SPK.id}/actions/carry-over`, (route) =>
    route.fulfill({
      status: 201,
      contentType: 'application/json',
      body: JSON.stringify({
        data: target,
        meta: {
          carriedFrom: closed.code,
          carried: 1,
          skipped: [{ lineNo: 3, workOrderCode: 'WO-P1-2026-0009', remainingQty: '40', uomCode: 'SET', reason: 'work order is closed' }],
        },
      }),
    }),
  );
  await page.getByRole('button', { name: 'Carry over', exact: true }).click();
  await expect(page.getByRole('list', { name: 'Lines not carried over' })).toContainText('Line 3 · WO-P1-2026-0009 · 40 SET left: work order is closed');
  await axe(page);
  await page.getByRole('button', { name: 'Open the draft SPK' }).click();
  await expect(page.getByText('Remaining carried over from SPK-STP-191126-0001. Review the lines and release the SPK.')).toBeVisible();
});

test('spk line: the planner generates the day from Daily Recovery and sees what it planned, proposed and could not plan', async ({ page }) => {
  await mockApi(page, '/auth/me', {
    status: 200,
    json: { ...SESSION, permissions: [...SESSION.permissions, 'production.spk.create', 'planning.wo.create', 'planning.wo.submit'] },
  });
  const bodies: unknown[] = [];
  await page.route('**/api/v1/production/spk/generate', (route) => {
    bodies.push(route.request().postDataJSON());
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        data: {
          plantId: SESSION.plants[0]!.id,
          productionDate: '2026-11-21',
          spks: [{ id: ID(10), workCenterCode: 'PRS-200', created: true, linesAdded: 2 }],
          workOrders: [
            {
              id: ID(31),
              code: 'WO-P1-2026-0004',
              itemCode: 'BRK-A100',
              itemName: 'Bracket front A100',
              customerCode: 'OEM-W',
              qty: '806',
              needQty: '800',
              sheets: [{ itemCode: 'SHT-1', qty: '62' }],
              leftovers: [{ itemCode: 'BRK-A100-BLANK', qty: '200' }],
            },
          ],
          overtime: [
            {
              machineCode: 'M-PRS200',
              workCenterCode: 'PRS-200',
              shiftCode: 'S2',
              hours: '1.5',
              qty: '300',
              workOrderCode: 'WO-P1-2026-0004',
              itemCode: 'BRK-A100',
              customerCode: 'OEM-W',
              opSeq: 10,
              overLimit: true,
              limitHours: '1',
              machineDayHours: '1.5',
            },
          ],
          materialShort: [{ itemCode: 'BRK-A100', itemName: 'Bracket front A100', customerCode: 'OEM-W', needQty: '60', plannedQty: '50', shortQty: '10' }],
          skipped: [{ itemCode: 'PLT-9', customerCode: 'OEM-W', reason: 'No approved BOM in force: material cannot be checked.' }],
        },
      }),
    });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  // the SPK list offers Generate SPK beside New SPK; it opens its own form page (D-140)
  await page.goto('/ppic/spk-line?generate=1');
  await expect(page.getByRole('heading', { level: 1, name: 'Generate SPK' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Back to SPK Line' })).toBeVisible();
  await page.getByRole('form', { name: 'Generate SPK' }).getByRole('button', { name: 'Generate SPK' }).click();
  await page
    .getByRole('alertdialog', { name: /^Generate SPK for .+\?$/ })
    .getByRole('button', { name: 'Generate' })
    .click();
  const result = page.getByLabel('Generate result');
  await expect(result.getByRole('table', { name: 'Draft SPKs' })).toContainText('PRS-200');
  await expect(result.getByRole('table', { name: 'Draft SPKs' })).toContainText('New draft');
  await expect(result.getByRole('table', { name: 'Work orders created' })).toContainText('WO-P1-2026-0004');
  // what was needed, what is made for whole sheets, and the leftovers that are not made again
  for (const text of ['800', '806', '62 SHEET SHT-1', '200 PCS BRK-A100-BLANK'])
    await expect(result.getByRole('table', { name: 'Work orders created' })).toContainText(text);
  const overtime = result.getByRole('table', { name: 'Proposed overtime' });
  await expect(overtime).toContainText('1.5 h');
  await expect(overtime).toContainText('Day total 1.5 h');
  await expect(overtime).toContainText('Over 1 h');
  await expect(result.getByRole('table', { name: 'Material short' })).toContainText('10');
  await expect(result.getByRole('table', { name: 'Not planned' })).toContainText('No approved BOM in force');
  expect(bodies[0]).toMatchObject({ plantId: SESSION.plants[0]!.id });
  await expect(page.getByRole('link', { name: 'PRS-200' })).toHaveAttribute('href', `/ppic/spk-line?spk=${ID(10)}`);
  await expect(page.getByRole('button', { name: 'Generate again' })).toBeVisible();
  // and on a phone the page has no sideways scroll
  await page.setViewportSize({ width: 390, height: 844 });
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await axe(page);
});

test('a line that makes two parts shows both results, as far as the part with more pieces (D-164 R-8)', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: [...SESSION.permissions, 'production.spk.view'] } });
  const pair = {
    ...LINE,
    itemCode: 'NUT-RH',
    itemName: 'Reinforcement center pillar inner lower side RH assy',
    pairedItemCode: 'NUT-LH',
    pairedItemName: 'Reinforcement center pillar inner lower side LH assy',
    plannedQty: '171',
    progress: {
      ...LINE.progress,
      goodQty: '150',
      pairedGoodQty: '160',
      pairedNgReworkQty: '0',
      pairedNgRejectQty: '11',
      doneQty: '171',
      remainingQty: '0',
      runs: 1,
      started: true,
    },
  };
  const released = { ...SPK, status: 'RELEASED', code: 'SPK-STP-191126-0001', version: 2, lineCount: 1, lines: [pair], machineLoad: LOAD };
  await mockApi(page, `/production/spk/${ID(10)}`, { status: 200, json: { data: released } });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/production/spk-line?spk=${ID(10)}`);
  // as on the printed SPK: RH above LH in every column, each with its own quantity and result
  const row = page.getByRole('row', { name: /NUT-RH/ });
  await expect(row.getByText('NUT-LH', { exact: true })).toBeVisible();
  await expect(row.getByText('171 PCS')).toHaveCount(3);
  await expect(row.getByText('150 PCS')).toBeVisible();
  await expect(row.getByText('Good 150 · NG 0')).toBeVisible();
  await expect(row.getByText('Good 160 · NG 11')).toBeVisible();
  await expect(row.getByText('follows the part with more pieces')).toBeVisible();
  await expect(page.getByText(/of each/)).toHaveCount(0);
  await expect(page.getByText('Done', { exact: true })).toBeVisible();
  await axe(page);
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(page.getByText('Good 160 · NG 11')).toBeVisible();
  // a long name wraps on a phone, so its RH or LH ending stays readable
  const name = page.getByText('Reinforcement center pillar inner lower side LH assy');
  expect(await name.evaluate((e) => e.scrollWidth <= e.clientWidth && e.clientHeight > 30)).toBe(true);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
  await axe(page);
});

test('the editor proposes what each process still has to make; a process that is not counted says who reports it (A22)', async ({ page }) => {
  await mockApi(page, '/auth/me', {
    status: 200,
    json: { ...SESSION, permissions: [...SESSION.permissions, 'production.spk.create', 'production.spk.approve'] },
  });
  const op = (n: number, processName: string, plannedQty: string, openQty: string, reportedBy: unknown = null) => ({
    ...OPTIONS.operations[0]!,
    qty: '1000',
    operationId: ID(40 + n),
    opSeq: n * 10,
    processName,
    plannedQty,
    openQty,
    reportedBy,
  });
  const operations = [
    op(1, 'Blanking', '806', '806'),
    op(2, 'Trimming', '1000', '1000', { opSeq: 30, processName: 'Bending' }),
    op(3, 'Bending', '1000', '400'),
  ];
  await page.route(`**/api/v1/production/spk/${SPK.id}**`, (route) =>
    route.fulfill({ status: 200, json: { data: { ...SPK, status: 'DRAFT', lines: [], machineLoad: [] } } }),
  );
  await page.route(`**/api/v1/production/spk/${SPK.id}/options`, (route) => route.fulfill({ status: 200, json: { data: { ...OPTIONS, operations } } }));
  await page.goto(`/ppic/spk-line?spk=${SPK.id}`);
  const combo = () => page.getByRole('combobox', { name: 'Work order operation' });
  const qty = () => page.getByRole('textbox', { name: 'Planned qty (PCS)' });
  await choose(page, combo(), /Blanking \(op 10\)/);
  await expect(qty()).toHaveValue('806');
  await expect(page.getByText('806 PCS of 806 PCS not planned yet.')).toBeVisible();
  // proposed again for another operation, until the planner types one
  await choose(page, combo(), /Bending \(op 30\)/);
  await expect(qty()).toHaveValue('400');
  await choose(page, combo(), /Trimming \(op 20\)/);
  await expect(page.getByText('Counted at Bending.')).toBeVisible();
  await qty().fill('500');
  await choose(page, combo(), /Blanking \(op 10\)/);
  await expect(qty()).toHaveValue('500');
  // a second line of the same process gets the rest, and a proposal follows its operation whatever changed since
  await page.getByRole('button', { name: 'Add line' }).click();
  await choose(page, combo().nth(1), /Blanking \(op 10\)/);
  await expect(qty().nth(1)).toHaveValue('306');
  await qty().first().fill('600');
  await choose(page, combo().nth(1), /Bending \(op 30\)/);
  await expect(qty().nth(1)).toHaveValue('400');
  await axe(page);
});

test('production cannot start a line whose process is counted at the next one (A22)', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: [...SESSION.permissions, 'production.spk.view', 'production.run.post'] } });
  const along = {
    ...LINE,
    id: ID(21),
    lineKey: ID(22),
    processName: 'Trimming',
    progress: { ...LINE.progress, runs: 0, openRunId: null, counted: false, reportedBy: { opSeq: 30, processName: 'Bending' } },
  };
  await page.route(`**/api/v1/production/spk/${SPK.id}**`, (route) =>
    route.fulfill({ status: 200, json: { data: { ...SPK, status: 'RELEASED', code: 'SPK-STP-191126-0001', lineCount: 1, lines: [along], machineLoad: [] } } }),
  );
  await page.goto(`/production/spk-line?spk=${SPK.id}`);
  await expect(page.getByText('Start at Bending')).toBeVisible();
  await expect(page.getByText('reported at Bending')).toBeVisible();
  await expect(page.getByRole('button', { name: /^Start run/ })).toHaveCount(0);
});
