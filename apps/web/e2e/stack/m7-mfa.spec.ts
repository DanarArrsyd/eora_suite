import { execFileSync } from 'node:child_process';
import { createHmac, randomBytes } from 'node:crypto';
import { expect, test, type Page } from '@playwright/test';

/*
 * M7 A4 (D-151, D-158) on the real stack, nothing mocked: an account sets up an authenticator, signs in with password and
 * code, with a recovery code, and after the operator's reset with its password alone. The CI stack does not require it of
 * the approving roles (EORA_MFA_REQUIRED=false: the other specs sign in as them); an authenticator that is set up is always
 * asked for. Same environment variables as m1-access.spec.ts (EORA_STACK_COMPOSE, EORA_STACK_RUN_ARGS).
 */

const COMPOSE = (process.env.EORA_STACK_COMPOSE ?? 'docker compose').split(' ').filter(Boolean);
const RUN_ARGS = (process.env.EORA_STACK_RUN_ARGS ?? '').split(' ').filter(Boolean);
const run = randomBytes(4).toString('hex');
const TENANT = `e2e-mfa-${run}`;
const PASSWORD = `stack e2e mfa ${run} passphrase`;
const EMAIL = `dlv@${TENANT}.test`;

function artisan(...args: string[]): string {
  const [bin, ...prefix] = COMPOSE;
  return execFileSync(bin!, [...prefix, 'run', '--rm', '-T', ...RUN_ARGS, '--entrypoint', 'php', 'db-migrate', 'artisan', ...args], {
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'pipe'],
    timeout: 300_000,
  });
}

/** What an authenticator app shows for `secret` (RFC 6238), `ahead` × 30 seconds from now: a code is accepted once. */
function code(secret: string, ahead = 0): string {
  const bits = [...secret].map((c) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(c).toString(2).padStart(5, '0')).join('');
  const key = Buffer.from(bits.match(/.{8}/g)!.map((b) => parseInt(b, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000) + ahead));
  const hash = createHmac('sha1', key).update(counter).digest();
  return ((hash.readUInt32BE(hash[19]! & 15) & 0x7fffffff) % 1_000_000).toString().padStart(6, '0');
}

async function password(page: Page) {
  await page.goto('/login');
  await page.waitForLoadState('networkidle');
  await page.getByLabel('E-mail').fill(EMAIL);
  await page.getByLabel(/^Password/).fill(PASSWORD);
  await page.getByRole('button', { name: 'Sign in' }).click();
}
const account = (page: Page) => page.getByRole('button', { name: /^Account menu/ });
async function signOut(page: Page) {
  await account(page).click();
  await page.getByRole('menuitem', { name: 'Sign out' }).click();
  await expect(page).toHaveURL(/\/login/);
}

test('two-step sign-in on the real stack', async ({ page }) => {
  test.setTimeout(420_000);
  expect(artisan('eora:demo:seed', `--code=${TENANT}`, `--password=${PASSWORD}`)).toContain('active users');
  let secret = '';
  let recovery: string[] = [];

  await test.step('set up the authenticator from the account menu', async () => {
    await password(page);
    await account(page).click();
    await page.getByRole('menuitem', { name: 'Two-step sign-in' }).click();
    await expect(page.getByRole('img', { name: 'QR code for your authenticator app' })).toBeVisible();
    await page.getByRole('button', { name: 'Cannot scan? Show the key' }).click();
    secret = (await page.getByText(/^Key:/).innerText()).replace(/^Key:|\s/g, '');
    expect(secret).toMatch(/^[A-Z2-7]{32}$/);
    await page.getByLabel('6-digit code').fill(code(secret));
    await page.getByRole('button', { name: 'Turn on two-step sign-in' }).click();
    const codes = page.getByRole('list', { name: 'Recovery codes' }).getByRole('listitem');
    await expect(codes).toHaveCount(10);
    recovery = await codes.allInnerTexts();
    await page.getByRole('button', { name: 'I saved the codes' }).click();
    await expect(account(page)).toBeVisible();
    await signOut(page);
  });

  await test.step('the password alone opens nothing; the code of the app does', async () => {
    await password(page);
    await expect(page.getByRole('heading', { level: 1, name: 'Enter your code' })).toBeVisible();
    expect((await page.request.get('/api/v1/auth/me', { headers: { Accept: 'application/json' } })).status()).toBe(401);
    await page.getByLabel('6-digit code').fill(code(secret, 1)); // the current one was used for the set-up
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(account(page)).toBeVisible();
    await signOut(page);
  });

  await test.step('a recovery code signs in once', async () => {
    await password(page);
    await page.getByRole('button', { name: 'Use a recovery code' }).click();
    await page.getByLabel('Recovery code').fill(recovery[0]!);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(account(page)).toBeVisible();
    await signOut(page);
    await password(page);
    await page.getByRole('button', { name: 'Use a recovery code' }).click();
    await page.getByLabel('Recovery code').fill(recovery[0]!);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page.getByText('This code is not correct or was already used. Enter the next one.')).toBeVisible();
  });

  await test.step('after the reset by the operator the password is enough again', async () => {
    expect(artisan('eora:mfa:reset', EMAIL, '--force')).toContain('is reset');
    await password(page);
    await expect(account(page)).toBeVisible();
  });
});
