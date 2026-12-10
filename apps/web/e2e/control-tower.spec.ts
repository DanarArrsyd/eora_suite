import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page, choose } from './fixtures';

/**
 * PPIC Control Tower: CT-0, CT-9 weekly demand, CT-8, CT-7 and CT-10 read the live API (D-146, synthetic answers in
 * ct-live.ts); the other screens render typed mock contracts with the "Mock data" label (docs 02/14/15/19).
 */
const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
async function axe(page: Page, name: string) {
  // Scan the settled page: refetching tables are dimmed on purpose (aria-busy) and would fail contrast mid-transition.
  await expect(page.locator('[aria-busy="true"]')).toHaveCount(0);
  await page.waitForTimeout(300);
  const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(r.violations.map((v) => `${name} ${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}
const row = (page: Page, table: string, text: string | RegExp) => page.getByRole('table', { name: table }).locator('tbody tr').filter({ hasText: text });

test.beforeEach(async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
});

test('CT-0: four decision KPIs with definition, basis and drill link; UOM bands kept apart', async ({ page }) => {
  await page.goto('/ppic/control-tower');
  const kpis = page.getByRole('region', { name: 'Decision KPIs' }).getByRole('article');
  await expect(kpis).toHaveCount(4);
  for (const k of await kpis.all()) {
    await expect(k.getByText('Definition & basis')).toBeVisible();
    // a card the reader's roles cannot see is locked: no number, no drill (D-146 D-6)
    if ((await k.textContent())?.includes('Your roles cannot see this figure.')) await expect(k.getByRole('link')).toHaveCount(0);
    else await expect(k.getByRole('link', { name: /^Open source list/ })).toBeVisible();
  }
  const flow = page.getByRole('region', { name: 'Material flow' });
  await expect(flow.getByText('Physical material · kg / sheet')).toBeVisible();
  await expect(flow.getByText('Production, quality, FG & shipment · pcs')).toBeVisible();
  await expect(flow.getByRole('link', { name: /QC released · not received.*Not FG available/ })).toBeVisible();
  await expect(page.getByText(/loss/i).filter({ hasNotText: /not confirmed material loss|Loss investigation/i })).toHaveCount(0);
  await axe(page, 'CT-0');
});

test('CT-0: live overview — filters narrow every widget through the API, a locked card shows no number, exceptions drill to the list', async ({ page }) => {
  const asked: string[] = [];
  page.on('request', (r) => (r.url().includes('/planning/control-tower/overview') ? asked.push(r.url()) : undefined));
  await page.goto('/ppic/control-tower');
  await expect(page.getByText('Mock data', { exact: true })).toHaveCount(0);
  const kpis = page.getByRole('region', { name: 'Decision KPIs' });
  await expect(kpis.getByRole('article').filter({ hasText: 'Open material variance cases' })).toContainText('Your roles cannot see this figure.');
  const form = page.getByRole('form', { name: 'Filters' });
  await choose(page, form.getByRole('combobox', { name: 'Part' }), /BRK-100/);
  await form.getByRole('button', { name: 'Apply' }).click();
  await expect(page).toHaveURL(/f\.itemId=00000000-0000-7000-8000-0000000000d1/);
  await expect.poll(() => asked.some((u) => decodeURIComponent(u).includes('filter[itemId]=00000000-0000-7000-8000-0000000000d1'))).toBe(true);
  const queue = page.getByRole('table', { name: 'Exception queue' });
  await expect(queue.locator('tbody tr').first()).toContainText('SO-P1-2026-0002 1/1');
  await queue.getByRole('button', { name: /^Open BRK-100 · SO-P1-2026-0002/ }).click();
  await expect(page).toHaveURL(/\/ppic\/shortage\?view=atRisk/);
  await expect(page.getByRole('heading', { level: 1, name: /Shortage & Delivery Risk/ })).toBeVisible();
});

test('CT-0 chart: legend, risk marks and a table view', async ({ page }) => {
  await page.goto('/ppic/control-tower');
  await expect(page.getByRole('group', { name: /Outstanding due versus projected supply/ })).toBeVisible();
  await page.getByRole('button', { name: 'Show as table' }).click();
  await expect(page.getByRole('table', { name: /Due versus projected supply/ })).toContainText('At risk');
});

test('CT-9: weekly netting, unscheduled blanket balance, revision history and partial fulfilment (doc 14 #28–#47)', async ({ page }) => {
  await page.goto('/ppic/demand-fulfillment');
  // live weekly bucket: forecast 150 consumed by firm 100 → outstanding demand 150, not 250
  const w50 = row(page, 'Weekly demand by bucket', /2026-W50.*BRK-100.*OEM-A/);
  await expect(w50).toContainText('150');
  await expect(w50).toContainText('Consumed in bucket');
  await expect(row(page, 'Weekly demand by bucket', '2026-W52')).toContainText('Forecast only');
  const blanket = row(page, 'Blanket order balances', 'SO-2002/1');
  await expect(blanket).toContainText('10,000');
  await expect(blanket).toContainText('8,700');
  await page.getByRole('tab', { name: /^Fulfilled & superseded/ }).click();
  await expect(row(page, 'Demand & Fulfillment', /^DSL-3·, Customer/)).toContainText('Superseded');
  await page.getByRole('tab', { name: /^Partially fulfilled/ }).click();
  const dsl1 = row(page, 'Demand & Fulfillment', 'DSL-1');
  await expect(dsl1).toContainText('150');
  await dsl1.getByRole('button', { name: 'View schedule line DSL-1' }).click();
  const drawer = page.getByRole('dialog', { name: 'Schedule line DSL-1' });
  await expect(drawer).toContainText('Shipment SHP-1');
  await expect(drawer.getByRole('link', { name: /Open CPO-1001\/10/ })).toHaveAttribute('href', '/demand/customer-po');
  await page.keyboard.press('Escape');
  await page.getByRole('tab', { name: /^Exceptions/ }).click();
  await expect(row(page, 'Demand & Fulfillment', 'DSL-42')).toContainText('Revision mapping needs confirmation');
  await axe(page, 'CT-9');
});

test('CT-8 (live): a later line is at risk after the earlier one takes the FG; tabs are server filters; pending QC is not projected', async ({ page }) => {
  const asked: string[] = [];
  page.on('request', (r) => (r.url().includes('/query/ct.delivery_risk') ? asked.push(decodeURIComponent(r.url())) : undefined));
  await page.goto('/ppic/shortage');
  await expect(page.getByText('Mock data', { exact: true })).toHaveCount(0);
  await expect(row(page, 'Shortage & Delivery Risk', 'SO-P1-2026-0002 1/1')).toContainText('At risk');
  await expect(row(page, 'Shortage & Delivery Risk', 'SO-P1-2026-0001 1/1')).toContainText('Covered');
  await page
    .getByRole('tab', { name: /^At risk/ })
    .first()
    .click();
  await expect.poll(() => asked.some((u) => u.includes('filter[atRisk]=true') && u.includes('page[size]=') && !u.includes('page[size]=1&'))).toBe(true);
  await expect(page.getByRole('table', { name: 'Shortage & Delivery Risk' }).locator('tbody tr')).toHaveCount(1);
  await row(page, 'Shortage & Delivery Risk', 'SO-P1-2026-0002 1/1').getByRole('button', { name: /^View/ }).click();
  await expect(page.getByRole('dialog')).toContainText('Pending QC (shown, not projected)');
  await axe(page, 'CT-8 live');
});

test('Conversion: coil sample 1,930 est. pcs; unit-less pitch is not calculable (doc 14 #5, #49)', async ({ page }) => {
  await page.goto('/ppic/conversion?q=C-21');
  const c21 = row(page, 'Coil / Sheet Conversion', 'PART-A');
  await expect(c21).toContainText('est.');
  await expect(c21).toContainText('1,930');
  await expect(page.getByRole('table', { name: 'Coil / Sheet Conversion' }).locator('tbody tr')).toHaveCount(2); // PART-A and PART-F, never summed
  await page.goto('/ppic/conversion?view=notCalculable');
  await expect(page.getByRole('table', { name: 'Coil / Sheet Conversion' })).toContainText('missing: pitch unit');
  await axe(page, 'conversion');
});

test('Pending QC vs FG available stay separate (doc 14 #50, CT-A2, CT-A3)', async ({ page }) => {
  await page.goto('/ppic/pending-quality');
  const il = row(page, 'Pending Quality', 'IL-0412');
  await expect(il).toContainText('200');
  await expect(il).toContainText('300');
  await page.goto('/ppic/fg-availability');
  const fg = row(page, 'Finished Goods Availability', 'FG-02');
  await expect(fg).toContainText('300'); // incoming from QC, not available
  // each cell carries its column label, so a new column never moves the check
  await expect(fg.locator('td[data-label^="Available"]')).toContainText('zero');
});

test('CT-6: indicators match ADR-0005 sample, finality shown, no total loss figure', async ({ page }) => {
  await page.goto('/ppic/material-variance');
  const run = row(page, 'Material Variance', 'RUN-0412');
  await expect(run).toContainText('+47');
  await expect(run).toContainText('−17');
  await expect(run).toContainText('+7.610');
  await expect(run.getByText('Final').first()).toBeVisible();
  await expect(page.getByRole('region', { name: /Gross yield variance status/ })).toContainText('no total “loss” figure');
  await run.getByRole('button', { name: 'View run RUN-0412' }).click();
  await expect(page.getByRole('dialog', { name: 'Run RUN-0412' })).toContainText('None (only from a resolved case)');
  await axe(page, 'CT-6 drawer');
});

test('adapter states on a CT screen: error with reference, forbidden, stale', async ({ page }) => {
  await page.goto('/ppic/rm-availability?simulate=error');
  await expect(page.getByRole('alert').filter({ hasText: 'could not be loaded' })).toContainText('Reference ct-7c1e');
  await page.goto('/ppic/rm-availability?simulate=forbidden');
  await expect(page.getByText('You do not have access to this view')).toBeVisible();
  await page.goto('/ppic/rm-availability?simulate=stale');
  await expect(page.getByText('Read model is stale')).toBeVisible();
});

for (const route of ['/ppic/control-tower', '/ppic/demand-fulfillment', '/ppic/material-variance']) {
  test(`phone layout without page overflow and axe clean — ${route}`, async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(route);
    await page.waitForTimeout(800);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    await axe(page, `phone ${route}`);
  });
}
