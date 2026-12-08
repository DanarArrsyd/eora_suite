import AxeBuilder from '@axe-core/playwright';
import { expect, mockApi, problem, SESSION, test, type Page, choose } from './fixtures';

/* M2 step 1c (doc 29 §1): organisation master data (Master Data module since D-076) against a mocked API (query resources, doc 24 §5.2). */

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const WRITER = { ...SESSION, permissions: ['master.org.create', 'master.org.view'] };
const VIEWER = { ...SESSION, permissions: ['master.org.view'] };
const META = { total: 0, page: { number: 1, size: 20 }, asOf: '2026-10-15T02:00:00Z', timezone: 'Asia/Jakarta' };
const PLANT = { id: '00000000-0000-7000-8000-0000000000b1', code: 'P1', name: 'Plant 1', version: 1 };

const WC = {
  id: '00000000-0000-7000-8000-0000000000d1',
  code: 'PRS-01',
  name: 'Press line 1',
  workCenterType: 'PRESS',
  availableHoursPerShift: '7.50',
  status: 'ACTIVE',
  plantId: PLANT.id,
  plantCode: 'P1',
  matAtProdLocationId: '00000000-0000-7000-8000-0000000000e1',
  matAtProdLocationCode: 'MAP-PRS-01',
  machineCount: 2,
  updatedAt: '2026-10-15T01:00:00Z',
  version: 3,
};

function page1(rows: unknown[]) {
  return { status: 200, json: { data: rows, meta: { ...META, total: rows.length } } };
}

async function setup(page: Page, me = WRITER, rows: unknown[] = [WC]) {
  await mockApi(page, '/auth/me', { status: 200, json: me });
  await mockApi(page, '/query/core.plants?*', page1([PLANT]));
  await mockApi(page, '/query/core.work_centers?*', page1(rows));
}

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

test('work centers: live rows with capacity, Material at Production location and status; list query is server-side', async ({ page }) => {
  await setup(page);
  const asked = page.waitForRequest((r) => r.url().includes('/query/core.work_centers?'));
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/master/work-centers');
  const qs = new URL((await asked).url()).searchParams;
  expect(qs.get('sort')).toBe('plantCode,code');
  expect(qs.get('page[number]')).toBe('1');

  await expect(page.getByRole('heading', { level: 1, name: 'Work Centers' })).toBeVisible();
  const row = page.getByRole('table', { name: 'Work Centers' }).getByRole('row', { name: /PRS-01/ });
  await expect(row).toContainText('7.50 h');
  await expect(row).toContainText('MAP-PRS-01');
  await expect(row).toContainText('Active');
  await expect(page.getByText('1 work center', { exact: true })).toBeVisible();
  await expect(page.getByText(/WIP/)).toHaveCount(0);
  await axe(page);
});

test('work centers: create sends upper-case code and a number for hours; status is not asked for a new record', async ({ page }) => {
  await setup(page, WRITER, []);
  let body: Record<string, unknown> | null = null;
  await mockApi(page, '/core/work-centers', (route) => {
    body = route.request().postDataJSON() as Record<string, unknown>;
    return { status: 201, json: { data: { ...WC, code: 'WLD-02' } } };
  });
  await page.goto('/master/work-centers');
  await expect(page.getByText('No work centers yet')).toBeVisible();
  await page.getByRole('button', { name: 'New work center' }).click();
  const drawer = page.getByRole('form', { name: 'New work center' });
  await expect(drawer.getByLabel('Status')).toHaveCount(0);
  await choose(page, drawer.getByRole('combobox', { name: 'Plant' }), 'P1 · Plant 1');
  await drawer.getByRole('textbox', { name: 'Code', exact: true }).fill('wld-02');
  await drawer.getByRole('textbox', { name: 'Name', exact: true }).fill('Welding cell 2');
  await drawer.getByLabel('Type code').fill('welding');
  await drawer.getByLabel('Available hours per shift').fill('8.5');
  await axe(page);
  await drawer.getByRole('button', { name: 'Create work center' }).click();
  await expect(page.getByText('Work center WLD-02 created')).toBeVisible();
  expect(body).toEqual({ plantId: PLANT.id, code: 'WLD-02', name: 'Welding cell 2', workCenterType: 'WELDING', availableHoursPerShift: 8.5 });
});

test('work centers: an edit sends only the changed fields at the row version; a concurrent change asks for a reload', async ({ page }) => {
  await setup(page);
  const sent: { ifMatch?: string; body: unknown }[] = [];
  await mockApi(page, `/core/work-centers/${WC.id}`, (route) => {
    sent.push({ ifMatch: route.request().headers()['if-match'], body: route.request().postDataJSON() });
    return sent.length === 1
      ? problem(412, 'VERSION_CONFLICT', 'Changed by someone else')
      : { status: 200, json: { data: { ...WC, availableHoursPerShift: null, version: 4 } } };
  });
  await page.goto('/master/work-centers');
  await page.getByRole('button', { name: /Edit PRS-01/ }).click();
  const drawer = page.getByRole('form', { name: 'PRS-01' });
  await expect(drawer.getByRole('textbox', { name: 'Code', exact: true })).toHaveCount(0); // codes are fixed: shown in the title, not as a field
  await drawer.getByLabel('Available hours per shift').fill('');
  await drawer.getByRole('button', { name: 'Save changes' }).click();
  await expect(drawer.getByText(/Someone changed this record after you opened it/)).toBeVisible();
  // from the successful save on the server holds version 4 (the app may read it again right after saving)
  await mockApi(page, '/query/core.work_centers?*', page1([{ ...WC, availableHoursPerShift: null, version: 4 }]));
  await drawer.getByRole('button', { name: 'Save changes' }).click();
  await expect(page.getByText('PRS-01 saved')).toBeVisible();
  expect(sent).toEqual([
    { ifMatch: '"3"', body: { availableHoursPerShift: null } },
    { ifMatch: '"3"', body: { availableHoursPerShift: null } },
  ]);
  // Back reopens the edit page with the saved record, not the row as it was before saving (Codex on #99)
  await page.goBack();
  await expect(drawer.getByLabel('Available hours per shift')).toHaveValue('');
  await drawer.getByRole('textbox', { name: 'Name', exact: true }).fill('Press line 1A');
  await drawer.getByRole('button', { name: 'Save changes' }).click();
  await expect.poll(() => sent.at(-1)?.ifMatch).toBe('"4"');
});

test('an edit page opened from a link, left with Cancel and reopened with Back shows the record again (Codex on #99)', async ({ page }) => {
  await setup(page);
  await page.goto(`/master/work-centers?edit=${WC.id}`);
  const form = page.getByRole('form', { name: 'PRS-01' });
  await expect(form.getByLabel('Available hours per shift')).toHaveValue('7.5');
  await form.getByRole('button', { name: 'Cancel' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Work Centers' })).toBeVisible();
  await page.goBack();
  await expect(form.getByLabel('Available hours per shift')).toHaveValue('7.5');
});

test('a viewer sees the list but cannot create or change records', async ({ page }) => {
  await setup(page, VIEWER);
  await page.goto('/master/work-centers');
  await expect(page.getByRole('button', { name: /New work center\. Your roles do not allow/ })).toHaveAttribute('aria-disabled', 'true');
  await page.getByRole('button', { name: /View PRS-01/ }).click();
  await expect(page.getByRole('dialog', { name: 'PRS-01' }).getByText('Your roles allow viewing organisation master data, not changing it.')).toBeVisible();
});

test('locations: virtual and Material at Production locations open read-only', async ({ page }) => {
  await setup(page);
  const loc = (code: string, locationType: string, extra: Record<string, unknown> = {}) => ({
    id: `00000000-0000-7000-8000-${code.length.toString().padStart(4, '0')}${code.charCodeAt(2).toString().padStart(8, '0')}`,
    code,
    name: `${code} name`,
    locationType,
    virtual: locationType.startsWith('V_'),
    status: 'ACTIVE',
    plantId: PLANT.id,
    plantCode: 'P1',
    warehouseId: null,
    warehouseCode: null,
    workCenterId: null,
    workCenterCode: null,
    updatedAt: '2026-10-15T01:00:00Z',
    version: 1,
    ...extra,
  });
  await mockApi(page, '/query/core.locations?*', page1([loc('MAP-PRS-01', 'MAT_AT_PROD', { workCenterCode: 'PRS-01' }), loc('V_OPENING', 'V_OPENING')]));
  await page.goto('/master/plants?show=locations');
  const table = page.getByRole('table', { name: 'Locations' });
  await expect(table.getByRole('row', { name: /MAP-PRS-01/ })).toContainText('Work center PRS-01');
  await table.getByRole('button', { name: /View V_OPENING/ }).click();
  await expect(page.getByRole('dialog', { name: 'V_OPENING' }).getByText(/never hold stock and cannot be renamed/)).toBeVisible();
});

test('master screens: no permission → a clear denial; phone layout without horizontal overflow', async ({ page }) => {
  await setup(page, { ...SESSION, permissions: ['core.users_roles.view'] });
  await page.goto('/master/plants');
  await expect(page.getByRole('heading', { name: 'Plants is not available for your roles' })).toBeVisible();

  await setup(page);
  await page.setViewportSize({ width: 375, height: 800 });
  await page.goto('/master/work-centers');
  await expect(page.getByText('MAP-PRS-01')).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await axe(page);
});

test('plants & warehouses: sections switch in the page, keep their place in the URL; a new plant sends its time zone', async ({ page }) => {
  await setup(page);
  await mockApi(page, '/query/core.companies?*', page1([{ id: '00000000-0000-7000-8000-0000000000c1', code: 'CO1', legalName: 'Demo Co', version: 1 }]));
  await mockApi(page, '/query/core.warehouses?*', page1([]));
  let body: Record<string, unknown> | null = null;
  await mockApi(page, '/core/plants', (route) => {
    body = route.request().postDataJSON() as Record<string, unknown>;
    return { status: 201, json: { data: { ...PLANT, timezone: 'Asia/Makassar', companyId: 'c', companyCode: 'CO1', companyName: 'Demo Co' } } };
  });
  await page.goto('/master/plants');
  await expect(page.getByRole('heading', { level: 1, name: 'Plants & Warehouses' })).toBeVisible();
  const sections = page.getByRole('navigation', { name: 'Plants & Warehouses sections' });
  await expect(sections.getByRole('link', { name: 'Plants' })).toHaveAttribute('aria-current', 'page');

  await sections.getByRole('link', { name: 'Warehouses' }).click();
  await expect(page).toHaveURL(/\/master\/plants\?show=warehouses$/);
  await expect(page.getByRole('button', { name: 'New warehouse' })).toBeVisible();
  await page.getByRole('searchbox', { name: 'Search warehouses' }).fill('rm');
  await expect(page).toHaveURL(/show=warehouses/); // list state keeps the section
  await expect(page).toHaveURL(/q=rm/);

  await sections.getByRole('link', { name: 'Plants' }).click();
  await page.getByRole('button', { name: 'New plant' }).click();
  const drawer = page.getByRole('form', { name: 'New plant' });
  await expect(drawer.getByRole('combobox', { name: 'Time zone' })).toContainText('Asia/Jakarta'); // the workspace zone
  await choose(page, drawer.getByRole('combobox', { name: 'Company' }), 'CO1 · Demo Co');
  await drawer.getByRole('textbox', { name: 'Code', exact: true }).fill('p2');
  await drawer.getByRole('textbox', { name: 'Name', exact: true }).fill('Plant 2');
  await choose(page, drawer.getByRole('combobox', { name: 'Time zone' }), 'Asia/Makassar');
  await drawer.getByRole('button', { name: 'Create plant' }).click();
  await expect(page.getByText('Plant P2 created')).toBeVisible();
  expect(body).toEqual({ companyId: '00000000-0000-7000-8000-0000000000c1', code: 'P2', name: 'Plant 2', timezone: 'Asia/Makassar' });
});

test('pickers read every page of a long list, not only the first 200 rows', async ({ page }) => {
  await setup(page);
  const wc = (i: number) => ({
    ...WC,
    id: `00000000-0000-7000-8000-${String(i).padStart(12, '0')}`,
    code: `WC-${String(i).padStart(3, '0')}`,
    name: `Line ${i}`,
  });
  await mockApi(page, '/query/core.work_centers?*', (route) => {
    const qs = new URL(route.request().url()).searchParams;
    const n = Number(qs.get('page[number]'));
    const size = Number(qs.get('page[size]'));
    const all = Array.from({ length: 230 }, (_, i) => wc(i + 1));
    return { status: 200, json: { data: all.slice((n - 1) * size, n * size), meta: { ...META, total: all.length } } };
  });
  await mockApi(page, '/query/core.machines?*', page1([]));
  await page.goto('/master/work-centers?show=machines');
  await page.getByRole('button', { name: 'New machine' }).click();
  await choose(page, page.getByRole('form', { name: 'New machine' }).getByRole('combobox', { name: 'Work center' }), 'P1 / WC-230 · Line 230');
});

test('form pages ask before unsaved changes are left by a menu link or the browser back button (D-140)', async ({ page }) => {
  await setup(page, WRITER, [WC]);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/master/work-centers');
  await page.getByRole('button', { name: 'New work center' }).click();
  const form = page.getByRole('form', { name: 'New work center' });
  // an in-page jump before any change adds a history entry of its own; Discard after Back still leaves the form (Codex on #99)
  await page.getByRole('link', { name: 'Skip to main content' }).focus();
  await page.keyboard.press('Enter');
  // typing, clearing and typing again keeps one guard: Discard after Back still lands on the list (Codex on #99)
  await form.getByRole('textbox', { name: 'Name', exact: true }).fill('W');
  await form.getByRole('textbox', { name: 'Name', exact: true }).fill('');
  await form.getByRole('textbox', { name: 'Name', exact: true }).fill('Welding cell 2');
  // a reload keeps the one guard: type, reload (the browser warns; Playwright accepts), type again (Codex on #99)
  page.once('dialog', (d) => void d.accept());
  await page.reload();
  await form.getByRole('textbox', { name: 'Name', exact: true }).fill('Welding cell 2');
  // a menu link asks first; staying keeps the typed value
  await page.getByRole('link', { name: 'Plants & Warehouses' }).first().click();
  const ask = page.getByRole('alertdialog', { name: 'Leave without saving?' });
  await expect(ask).toBeVisible();
  await ask.getByRole('button', { name: 'Cancel' }).click();
  await expect(form.getByRole('textbox', { name: 'Name', exact: true })).toHaveValue('Welding cell 2');
  // the global search asks too; Skip to main content stays on the page without asking (Codex on #99)
  await page.keyboard.press('Control+k');
  await page.getByRole('combobox', { name: 'Search' }).fill('plants');
  await page.keyboard.press('Enter');
  await expect(ask).toBeVisible();
  await ask.getByRole('button', { name: 'Cancel' }).click();
  await expect(form.getByRole('textbox', { name: 'Name', exact: true })).toHaveValue('Welding cell 2');
  await page.getByRole('link', { name: 'Skip to main content' }).focus();
  await page.keyboard.press('Enter');
  await expect(ask).toBeHidden();
  await expect(form.getByRole('textbox', { name: 'Name', exact: true })).toHaveValue('Welding cell 2');
  // Back first undoes in-page jumps (nothing asked, the value stays); the Back that would leave the form asks; Discard
  // returns to the list however many entries lie behind
  for (let i = 0; i < 4 && !(await ask.isVisible()); i++) {
    await page.goBack();
    await page.waitForTimeout(300);
    if (!(await ask.isVisible())) await expect(form.getByRole('textbox', { name: 'Name', exact: true })).toHaveValue('Welding cell 2');
  }
  await expect(ask).toBeVisible();
  await ask.getByRole('button', { name: 'Cancel' }).click();
  await expect(form.getByRole('textbox', { name: 'Name', exact: true })).toHaveValue('Welding cell 2');
  await page.goBack();
  await expect(ask).toBeVisible();
  await ask.getByRole('button', { name: 'Discard changes' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Work Centers' })).toBeVisible();
  expect(page.url()).not.toContain('new=1');
});

test('company: the logo for documents is uploaded, shown and removed with the company version; readers only see it (D-150)', async ({ page }) => {
  const id = '00000000-0000-7000-8000-0000000000c1';
  const company = { id, code: 'CO1', legalName: 'PT Demo', version: 1, hasLogo: false, logoUpdatedAt: null as string | null };
  await mockApi(page, '/auth/me', { status: 200, json: { ...WRITER, permissions: [...WRITER.permissions, 'core.admin.view'] } });
  await mockApi(page, '/query/core.companies?*', page1([company]));
  // a 1 × 1 PNG
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');
  await page.route(`**/api/v1/core/companies/${id}/logo?*`, (route) => route.fulfill({ status: 200, contentType: 'image/png', body: png }));
  const writes: { method: string; ifMatch?: string; type?: string }[] = [];
  await page.route(`**/api/v1/core/companies/${id}/logo`, (route) => {
    const req = route.request();
    writes.push({ method: req.method(), ifMatch: req.headers()['if-match'], type: req.headers()['content-type'] });
    const after = req.method() === 'PUT' ? { ...company, version: 2, hasLogo: true, logoUpdatedAt: '2026-12-08T14:00:00Z' } : { ...company, version: 3 };
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: after }) });
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`/admin/company?edit=${id}`);
  await expect(page.getByText('No logo: PDFs show the company name.')).toBeVisible();
  await page.getByLabel('Choose a logo image').setInputFiles({ name: 'logo.png', mimeType: 'image/png', buffer: png });
  await expect(page.getByText('Logo saved. It now heads the PDFs of this company.')).toBeVisible();
  await expect(page.getByRole('img', { name: 'Company logo' })).toBeVisible();
  expect(writes[0]).toMatchObject({ method: 'PUT', ifMatch: '"1"' });
  expect(writes[0]!.type).toContain('multipart/form-data');
  await axe(page);
  await page.getByRole('button', { name: 'Remove' }).click();
  await expect(page.getByText('Logo removed. PDFs show the company name instead.')).toBeVisible();
  expect(writes[1]).toMatchObject({ method: 'DELETE', ifMatch: '"2"' });

  // a reader sees the logo but has no upload
  await mockApi(page, '/auth/me', { status: 200, json: { ...VIEWER, permissions: [...VIEWER.permissions, 'core.admin.view'] } });
  await mockApi(page, '/query/core.companies?*', page1([{ ...company, hasLogo: true, logoUpdatedAt: '2026-12-08T14:00:00Z' }]));
  await page.goto(`/admin/company?edit=${id}`);
  await expect(page.getByRole('img', { name: 'Company logo' })).toBeVisible();
  await expect(page.getByRole('button', { name: /Upload logo|Replace logo/ })).toHaveCount(0);
});
