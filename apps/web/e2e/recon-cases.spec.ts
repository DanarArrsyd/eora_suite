import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, SESSION, test, type Page } from './fixtures';

/* M5 step 9b (D-145 C-1/C-3/C-6): Traceability → Reconciliation Cases against a mocked API. */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-12-05T02:00:00Z', timezone: 'Asia/Jakarta' };
const page1 = (rows: unknown[]) => ({ data: rows, meta: { ...META, total: rows.length } });
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const ME = (permissions: string[], userId = ID(90)) => ({ status: 200, json: { ...SESSION, user: { ...SESSION.user, id: userId }, permissions } });

const CASE = (over: Record<string, unknown> = {}) => ({
  id: ID(1),
  code: 'RC-P1-2026-0001',
  version: 1,
  caseType: 'VARIANCE_BREACH',
  status: 'REQUIRED',
  plantId: ID(2),
  plantCode: 'P1',
  workOrderId: ID(3),
  workOrderCode: 'WO-P1-2026-0002',
  itemCode: 'BRK-A100',
  runCode: null,
  documentCode: null,
  summary: 'WO-P1-2026-0002: GYV 25 pcs (3.16 %) beyond the strict default (any piece)',
  openedByName: 'Planner',
  openedAt: '2026-12-05T02:00:00Z',
  resolutionType: null,
  explanation: null,
  evidence: null,
  adjustmentDocumentCode: null,
  explainedById: null,
  explainedByName: null,
  explainedAt: null,
  decidedByName: null,
  decidedAt: null,
  rejectReason: null,
  ...over,
});

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('reconciliation cases: the production leader explains a variance case with evidence; a loss asks for its adjustment', async ({ page }) => {
  let row: Record<string, unknown> = CASE();
  const sent: { path: string; body: unknown; ifMatch: string | undefined }[] = [];
  await mockApi(page, '/auth/me', ME(['recon.case.view', 'recon.case.create']));
  await page.route('**/api/v1/query/recon.cases?*', (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(page1([row])) }),
  );
  await page.route('**/api/v1/traceability/recon-cases/*/adjustments', (route) =>
    route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ data: [{ id: ID(40), code: 'ADJ-P1-2026-0003', postedAt: '2026-12-05T01:00:00Z', items: 'COIL-SPCC-12' }] }),
    }),
  );
  await page.route('**/api/v1/traceability/recon-cases/*/actions/*', (route) => {
    sent.push({ path: new URL(route.request().url()).pathname, body: route.request().postDataJSON(), ifMatch: route.request().headers()['if-match'] });
    row = CASE({
      status: 'EXPLAINED',
      version: 2,
      resolutionType: 'PROCESS_LOSS_EXPLAINED',
      explanation: 'Edge cracks',
      evidence: 'Count sheet 7',
      explainedById: ID(90),
      explainedByName: 'Leader',
    });
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: row }) });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/traceability/reconciliation-cases');
  await expect(page.getByRole('heading', { level: 1, name: 'Reconciliation Cases' })).toBeVisible();
  await expect(page.getByText('RC-P1-2026-0001').first()).toBeVisible();
  await expect(page.getByText('Explanation required').first()).toBeVisible();
  await page.goto(`/traceability/reconciliation-cases?case=${ID(1)}`);
  await expect(page.getByRole('heading', { level: 1, name: 'Case RC-P1-2026-0001' })).toBeVisible();
  await expect(page.getByText('GYV 25 pcs (3.16 %) beyond the strict default (any piece)')).toBeVisible();

  const form = page.getByRole('form', { name: 'Explain the case' });
  await choose(page, form.getByRole('combobox', { name: 'Resolution' }), 'Actual material loss confirmed (with stock adjustment)');
  await form.getByRole('textbox', { name: 'What happened' }).fill('Two sheets scratched');
  await form.getByRole('button', { name: 'Send for decision' }).click();
  await expect(page.getByText('Choose the posted stock adjustment that wrote the loss off.')).toBeVisible();
  expect(sent).toHaveLength(0);
  await choose(page, form.getByRole('combobox', { name: 'Resolution' }), 'Process loss explained (cause and reason code)');
  await form.getByRole('textbox', { name: 'What happened' }).fill('Edge cracks');
  await form.getByRole('textbox', { name: 'Evidence' }).fill('Count sheet 7');
  await axe(page);
  await form.getByRole('button', { name: 'Send for decision' }).click();
  await expect(page.getByText('Explained. A second person decides it now.')).toBeVisible();
  expect(sent[0]).toEqual({
    path: `/api/v1/traceability/recon-cases/${ID(1)}/actions/explain`,
    body: { resolutionType: 'PROCESS_LOSS_EXPLAINED', explanation: 'Edge cracks', evidence: 'Count sheet 7', adjustmentDocumentId: null },
    ifMatch: '"1"',
  });
});

test('reconciliation cases: a second person closes or sends back; who explained cannot decide', async ({ page }) => {
  let row: Record<string, unknown> = CASE({
    status: 'EXPLAINED',
    version: 2,
    resolutionType: 'PROCESS_LOSS_EXPLAINED',
    explanation: 'Edge cracks',
    explainedById: ID(91),
    explainedByName: 'Leader',
  });
  const sent: string[] = [];
  await mockApi(page, '/auth/me', ME(['recon.case.view', 'recon.case.approve']));
  await page.route('**/api/v1/query/recon.cases?*', (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(page1([row])) }),
  );
  await page.route('**/api/v1/traceability/recon-cases/*/actions/*', (route) => {
    sent.push(new URL(route.request().url()).pathname.split('/').pop()!);
    row = { ...row, status: 'CLOSED', version: 3, decidedByName: 'Controller', decidedAt: '2026-12-05T03:00:00Z' };
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: row }) });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/traceability/reconciliation-cases?case=${ID(1)}`);
  await expect(page.getByText('Edge cracks')).toBeVisible();
  await page.getByRole('button', { name: 'Send back' }).click();
  await expect(page.getByText('Say why it goes back.')).toBeVisible();
  expect(sent).toHaveLength(0);
  await axe(page);
  await page.getByRole('button', { name: 'Close case' }).click();
  await expect(page.getByText('Case closed.')).toBeVisible();
  expect(sent).toEqual(['approve']);
  await expect(page.getByText('Closed by')).toBeVisible();
});

test('reconciliation cases: the explainer sees no decision buttons', async ({ page }) => {
  await mockApi(page, '/auth/me', ME(['recon.case.view', 'recon.case.approve'], ID(91)));
  await page.route('**/api/v1/query/recon.cases?*', (route) =>
    route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify(
        page1([CASE({ status: 'EXPLAINED', version: 2, resolutionType: 'MEASUREMENT_ERROR', explanation: 'Scale', explainedById: ID(91) })]),
      ),
    }),
  );
  await page.goto(`/traceability/reconciliation-cases?case=${ID(1)}`);
  await expect(page.getByText('You explained this case: a second person decides it.')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Close case' })).toHaveCount(0);
});
