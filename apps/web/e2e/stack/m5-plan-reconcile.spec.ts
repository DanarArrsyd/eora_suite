import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { expect, test, type Browser, type Page } from '@playwright/test';

/*
 * M5 exit (doc 34 §4 item 7): the M5 slice on the real stack, nothing mocked. A demo tenant is seeded with
 * its sample master data and opening stock, and `eora:demo:m5` runs the slice through the real endpoints as the demo
 * roles: forecast and a firm order → MPS (planner prepares, administrator approves) → MRP → planned WO → issue →
 * production → partial QC → FG → pick → partial shipment; and the sheet 25 pcs case (79 sheets × 10 = 790, 760 good +
 * 5 NG → GYV 25) closed at the WO close and resolved by two people. Then, in the browser: the planner reads the live
 * Control Tower, inventory control sees the closed case; the balances equal the ledger (BR-INV-11).
 *
 * Same environment variables as m1-access.spec.ts (EORA_STACK_COMPOSE, EORA_STACK_RUN_ARGS).
 */

const COMPOSE = (process.env.EORA_STACK_COMPOSE ?? 'docker compose').split(' ').filter(Boolean);
const RUN_ARGS = (process.env.EORA_STACK_RUN_ARGS ?? '').split(' ').filter(Boolean);

const run = randomBytes(4).toString('hex');
const TENANT = `e2e-m5-${run}`;
const PASSWORD = `stack e2e m5 ${run} passphrase`;

function artisan(...args: string[]): string {
  const [bin, ...prefix] = COMPOSE;
  try {
    return execFileSync(bin!, [...prefix, 'run', '--rm', '-T', ...RUN_ARGS, '--entrypoint', 'php', 'db-migrate', 'artisan', ...args], {
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'pipe'],
      timeout: 300_000,
    });
  } catch (e) {
    // the command's own lines say which step refused: show them, not only the container start-up
    const out = (e as { stdout?: string }).stdout ?? '';
    throw new Error(`artisan ${args[0]} failed:\n${out}`, { cause: e });
  }
}

/** A signed-in page of its own (own cookies) for one demo account. */
async function signedIn(browser: Browser, role: 'ppc' | 'inv'): Promise<Page> {
  const page = await (await browser.newContext({ baseURL: 'http://localhost:3100', viewport: { width: 1440, height: 900 } })).newPage();
  await page.goto('/login');
  await page.waitForLoadState('networkidle');
  await page.getByLabel('E-mail').fill(`${role}@${TENANT}.test`);
  await page.getByLabel(/^Password/).fill(PASSWORD);
  await expect(page.getByLabel('E-mail')).toHaveValue(`${role}@${TENANT}.test`);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByRole('button', { name: /^Account menu/ })).toBeVisible();
  return page;
}

test('M5 slice and the sheet 25 pcs case on the real stack', async ({ browser }) => {
  test.setTimeout(600_000);
  let so = '';
  let rc = '';
  await test.step('seed a demo tenant and run the M5 slice through the real endpoints', async () => {
    expect(artisan('eora:demo:seed', `--code=${TENANT}`, `--password=${PASSWORD}`)).toContain('active users');
    expect(artisan('eora:demo:master', `--code=${TENANT}`, '--wait=120')).toContain('Demo master data loaded');
    expect(artisan('eora:demo:stock', `--code=${TENANT}`)).toContain('Demo stock loaded');
    expect(artisan('eora:demo:uat-account', `--code=${TENANT}`, `--password=${PASSWORD}`)).toContain(`uat@${TENANT}.test`);
    const out = artisan('eora:demo:m5', `--code=${TENANT}`);
    const done =
      /M5 demo done in \S+: (SO-P1-\d{4}-\d{4}) → (WO-P1-\d{4}-\d{4}) → (SHP-P1-\d{4}-\d{4}) \(partly shipped\); sheet case (RC-P1-\d{4}-\d{4}) on (WO-P1-\d{4}-\d{4})/.exec(
        out,
      );
    expect(done, out).not.toBeNull();
    expect(out).toContain('MPS prepared by ppc, approved by csa');
    expect(out).toContain('760 good + 5 NG from 79 sheets (T = 790)');
    so = done![1]!;
    rc = done![4]!;
    // running it again changes nothing
    expect(artisan('eora:demo:m5', `--code=${TENANT}`)).toContain(`sheet case ${rc}`);
  });

  const planner = await signedIn(browser, 'ppc');
  const inventory = await signedIn(browser, 'inv');

  await test.step('the planner reads the live Control Tower: the order line and its projection', async () => {
    await planner.goto('/ppic/control-tower');
    await expect(planner.getByRole('region', { name: 'Decision KPIs' }).getByRole('article')).toHaveCount(4);
    await expect(planner.getByText('Mock data', { exact: true })).toHaveCount(0);
    await planner.goto('/ppic/shortage');
    await expect(planner.getByRole('table', { name: 'Shortage & Delivery Risk' })).toContainText(`${so} 1/1`);
  });

  await test.step('inventory control sees the sheet case closed by a second person', async () => {
    await inventory.goto(`/traceability/reconciliation-cases?q=${rc}`);
    const row = inventory.getByRole('table').locator('tbody tr').filter({ hasText: rc });
    await expect(row).toContainText('Closed');
  });

  await test.step('the stock and the ledger agree', async () => {
    expect(artisan('eora:inventory:verify-balances')).toMatch(/tenant\(s\) checked; 0 with differences\./);
  });
});
