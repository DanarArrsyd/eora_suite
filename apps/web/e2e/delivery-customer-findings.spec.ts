import AxeBuilder from '@axe-core/playwright';
import { expect, mockApi, SESSION, test } from './fixtures';

/* A10 PR-3 (doc 45 §3.4, D-152): Delivery → Customer Findings against a mocked API. */

const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const finding = (n: number, reasonCode: string, owedQty: string) => ({
  id: ID(n),
  month: '2026-12-01',
  plantCode: 'P1',
  customerCode: 'OEM-A',
  customerName: 'Sample OEM customer A',
  itemCode: 'BRK-A100',
  itemName: 'Bracket front A100',
  reasonCode,
  returns: 2,
  returnedQty: '8',
  replacedQty: '3',
  owedQty,
  waivedQty: '0',
  replacement: owedQty === '0' ? 'DONE' : 'OPEN',
  uomCode: 'PCS',
});

test('customer findings: what came back per part, month and reason, and what is still owed', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, permissions: ['delivery.customer_return.view', 'master.org.view', 'master.part.view'] } });
  await mockApi(page, '/query/delivery.customer_findings?*', {
    status: 200,
    json: {
      data: [finding(1, 'RUST', '5'), finding(2, 'DENT', '0')],
      meta: { total: 2, page: { number: 1, size: 20 }, asOf: '2026-12-12T02:00:00Z', timezone: 'Asia/Jakarta' },
    },
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/delivery/customer-findings');
  await expect(page.getByRole('heading', { level: 1, name: 'Customer Findings' })).toBeVisible();
  const rust = page.getByRole('row', { name: /Rust/ });
  await expect(rust).toContainText('Dec 2026');
  await expect(rust).toContainText('8 PCS');
  await expect(rust).toContainText('Still owed');
  await expect(page.getByRole('row', { name: /Dent/ })).toContainText('Settled');
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => v.id)).toEqual([]);
  // the detail names the finding (a report row has no document number)
  await rust.getByRole('button', { name: /^View/ }).click();
  await expect(page.getByRole('dialog', { name: 'Dec 2026 · OEM-A · BRK-A100' })).toContainText('8 PCS in 2 returns');
});
