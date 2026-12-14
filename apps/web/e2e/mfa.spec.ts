import AxeBuilder from '@axe-core/playwright';
import { expect, mockApi, problem, SESSION, test, type Page } from './fixtures';

/* A4 (D-151, D-158): two-step sign-in against a mocked API. The real flow runs in e2e/stack/m7-mfa.spec.ts. */

const CODES = [
  'abcde-fghij',
  'bcdef-ghijk',
  'cdefg-hijkl',
  'defgh-ijklm',
  'efghi-jklmn',
  'fghij-klmno',
  'ghijk-lmnop',
  'hijkl-mnopq',
  'ijklm-nopqr',
  'jklmn-opqrs',
];
const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
const QR =
  '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="#fff"/><rect x="2" y="2" width="6" height="6"/></svg>';
const wrong = problem(422, 'MFA_CODE_INVALID', 'Code not accepted');

async function axe(page: Page) {
  await page.waitForTimeout(250);
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(r.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

/** A server whose session follows the steps of the test. */
async function server(page: Page, start: { signedIn: boolean; enrolled: boolean; required: boolean }) {
  const s = { ...start, codes: [] as string[] };
  const me = () => ({ status: 200, json: { ...SESSION, mfa: { enrolled: s.enrolled, required: s.required } } });
  await mockApi(page, '/auth/me', () => (s.signedIn ? me() : problem(401, 'UNAUTHENTICATED', 'Sign in')));
  await mockApi(page, '/auth/mfa', (route) => {
    if (route.request().method() === 'DELETE') {
      s.enrolled = false;
      return { status: 204 };
    }
    return { status: 200, json: { data: { enrolled: s.enrolled, required: s.required, enrolledAt: null, recoveryCodesLeft: s.enrolled ? 2 : 0 } } };
  });
  await mockApi(page, '/auth/mfa/verify', (route) => {
    const { code } = route.request().postDataJSON() as { code: string };
    s.codes.push(code);
    if (code !== '123456' && code !== 'abcdefghij') return wrong;
    s.signedIn = true;
    return me();
  });
  await mockApi(page, '/auth/mfa/enrollment', { status: 201, json: { data: { secret: SECRET, qrSvg: QR } } });
  await mockApi(page, '/auth/mfa/enrollment/confirm', (route) => {
    if ((route.request().postDataJSON() as { code: string }).code !== '123456') return wrong;
    s.enrolled = true;
    return { status: 200, json: { data: { recoveryCodes: CODES } } };
  });
  return s;
}

test('sign-in with an authenticator: the password, then a code; a wrong one can be entered again', async ({ page }) => {
  const s = await server(page, { signedIn: false, enrolled: true, required: true });
  await mockApi(page, '/auth/login', { status: 202, json: { status: 'MFA_REQUIRED' } });
  await page.goto('/login?next=%2Fppic');
  await page.getByRole('textbox', { name: 'E-mail' }).fill('csa@example.test');
  await page.getByLabel('Password', { exact: true }).fill('a-long-passphrase');
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Enter your code' })).toBeVisible();
  const field = page.getByRole('textbox', { name: '6-digit code' });
  await expect(field).toBeFocused();
  await axe(page);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByText('Enter the 6 digits from your authenticator app.')).toBeVisible();
  expect(s.codes).toEqual([]);
  await field.fill('000 000');
  await field.press('Enter');
  await expect(page.getByText('This code is not correct or was already used. Enter the next one.')).toBeVisible();
  await expect(field).toHaveValue('');
  await field.fill('123456');
  await field.press('Enter');
  await expect(page).toHaveURL(/\/ppic$/);
  expect(s.codes).toEqual(['000000', '123456']);
});

test('sign-in with a recovery code, and back to the first step when the sign-in took too long', async ({ page }) => {
  const s = await server(page, { signedIn: false, enrolled: true, required: true });
  await mockApi(page, '/auth/login', { status: 202, json: { status: 'MFA_REQUIRED' } });
  const first = async () => {
    await page.getByRole('textbox', { name: 'E-mail' }).fill('csa@example.test');
    await page.getByLabel('Password', { exact: true }).fill('a-long-passphrase');
    await page.getByRole('button', { name: 'Sign in' }).click();
  };
  await page.goto('/login');
  await first();
  await page.getByRole('button', { name: 'Back to sign-in' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Sign in' })).toBeVisible();
  await first();
  // ten minutes after the password nobody remembers who this was
  await mockApi(page, '/auth/mfa/verify', problem(401, 'UNAUTHENTICATED', 'Sign in'));
  await page.getByRole('textbox', { name: '6-digit code' }).fill('123456');
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByText('This sign-in took too long. Enter your password again.')).toBeVisible();
  await mockApi(page, '/auth/mfa/verify', () => {
    s.signedIn = true;
    return { status: 200, json: SESSION };
  });
  await first();
  await page.getByRole('button', { name: 'Use a recovery code' }).click();
  await page.getByRole('textbox', { name: 'Recovery code' }).fill('abcde-fghij');
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page).not.toHaveURL(/login/);
});

for (const [label, width] of [
  ['desktop', 1440],
  ['phone', 375],
] as const) {
  test(`a role that requires it: the workspace waits until the phone is set up and the codes are kept (${label})`, async ({ page }) => {
    await server(page, { signedIn: true, enrolled: false, required: true });
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/inventory/adjustments');
    await expect(page).toHaveURL(/\/mfa\?next=%2Finventory%2Fadjustments$/);
    await expect(page.getByRole('heading', { level: 1, name: 'Set up two-step sign-in' })).toBeVisible();
    await expect(page.getByRole('img', { name: 'QR code for your authenticator app' })).toBeVisible();
    await page.getByRole('button', { name: 'Cannot scan? Show the key' }).click();
    await expect(page.getByText('GEZD GNBV GY3T QOJQ GEZD GNBV GY3T QOJQ')).toBeVisible();
    await axe(page);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.getByRole('textbox', { name: '6-digit code' }).fill('999999');
    await page.getByRole('button', { name: 'Turn on two-step sign-in' }).click();
    await expect(page.getByText('This code is not correct or was already used. Enter the next one.')).toBeVisible();
    await page.getByRole('textbox', { name: '6-digit code' }).fill('123456');
    await page.getByRole('button', { name: 'Turn on two-step sign-in' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Keep your recovery codes' })).toBeVisible();
    await expect(page.getByRole('list', { name: 'Recovery codes' }).getByRole('listitem')).toHaveText(CODES);
    await axe(page);
    const download = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Download codes' }).click();
    expect((await download).suggestedFilename()).toBe('eora-recovery-codes.txt');
    await page.getByRole('button', { name: 'I saved the codes' }).click();
    await expect(page).toHaveURL(/\/inventory\/adjustments$/);
  });
}

test('a role in another workspace requires it: this one stays reachable', async ({ page }) => {
  await server(page, { signedIn: true, enrolled: false, required: true });
  await mockApi(page, '/auth/me', { status: 200, json: { ...SESSION, mfa: { enrolled: false, required: false } } });
  await page.goto('/mfa?next=%2Fppic');
  await page.getByRole('button', { name: 'Not now' }).click();
  await expect(page).toHaveURL(/\/ppic$/);
});

test('an account whose sign-in is old signs in again before setting up', async ({ page }) => {
  await server(page, { signedIn: true, enrolled: false, required: true });
  await mockApi(page, '/auth/mfa/enrollment', problem(403, 'SIGN_IN_AGAIN', 'Sign in again'));
  await page.goto('/mfa');
  await expect(page.getByRole('heading', { level: 1, name: 'Sign in again first' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Sign in again' })).toBeVisible();
});

test('from the account menu: new recovery codes ask for a fresh code first; an optional one can be turned off', async ({ page }) => {
  await server(page, { signedIn: true, enrolled: true, required: false });
  let fresh = false;
  await mockApi(page, '/auth/mfa/verify', () => {
    fresh = true;
    return { status: 200, json: { ...SESSION, mfa: { enrolled: true, required: false } } };
  });
  await mockApi(page, '/auth/mfa/recovery-codes', () =>
    fresh ? { status: 200, json: { data: { recoveryCodes: CODES } } } : problem(403, 'STEP_UP_REQUIRED', 'Code needed'),
  );
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/ppic');
  await page.getByRole('button', { name: /Account menu/ }).click();
  await page.getByRole('menuitem', { name: 'Two-step sign-in' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Two-step sign-in is on' })).toBeVisible();
  await expect(page.getByText('Few recovery codes are left. Get new ones.')).toBeVisible();
  await axe(page);
  await page.getByRole('button', { name: 'New recovery codes' }).click();
  await page.getByRole('button', { name: 'Get new codes' }).click();
  const prompt = page.getByRole('dialog', { name: 'Enter a code to continue' });
  await expect(prompt).toBeVisible();
  await axe(page);
  // cancelling leaves everything as it was
  await prompt.getByRole('button', { name: 'Cancel' }).click();
  await expect(page.getByRole('alertdialog')).toContainText('Code needed');
  await page.getByRole('button', { name: 'Get new codes' }).click();
  await prompt.getByRole('textbox', { name: '6-digit code' }).fill('123456');
  await prompt.getByRole('button', { name: 'Continue' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Keep your recovery codes' })).toBeVisible();
  await page.getByRole('button', { name: 'I saved the codes' }).click();
  await expect(page).toHaveURL(/\/ppic$/);

  await page.goto('/mfa?next=%2Fppic');
  await page.getByRole('button', { name: 'Turn off' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Turn off' }).click();
  await expect(page).toHaveURL(/\/ppic$/);
});

/** Refuses until a code was accepted, then answers `done`; keeps the header and body of every attempt. */
async function guarded(page: Page, path: string, done: { status: number; json: unknown }) {
  const s = { fresh: false, sent: [] as { key: string | undefined; body: unknown }[] };
  await mockApi(page, '/auth/mfa/verify', (route) => {
    if ((route.request().postDataJSON() as { code: string }).code !== '123456') return wrong;
    s.fresh = true;
    return { status: 200, json: { ...SESSION, mfa: { enrolled: true, required: true } } };
  });
  await mockApi(page, path, (route) => {
    s.sent.push({ key: route.request().headers()['idempotency-key'], body: route.request().postDataJSON() });
    return s.fresh ? done : problem(403, 'STEP_UP_REQUIRED', 'Code needed', { detail: 'Enter a code from your authenticator app to continue.' });
  });
  return s;
}

for (const [label, width] of [
  ['desktop', 1440],
  ['phone', 375],
] as const) {
  test(`an access change asks for a code over the drawer and its confirmation, which keep what was typed (${label})`, async ({ page }) => {
    const role = { id: 'r-qci', code: 'QCI', name: 'Quality Inspector', templateCode: 'QCI', defaultScopeType: 'PLANT', permissions: [] };
    const grant = {
      id: 'a-rina',
      membershipId: 'm-rina',
      roleId: role.id,
      roleCode: role.code,
      scopeType: 'TENANT',
      companyId: null,
      plantId: null,
      validFrom: '2026-10-01T00:00:00+07:00',
      validUntil: null,
      grantedBy: 'u-x',
      grantReason: 'setup',
      revokedAt: null,
      revokeReason: null,
      effective: true,
    };
    const rina = {
      membershipId: 'm-rina',
      userId: 'u-rina',
      displayName: 'Rina Wulandari',
      email: 'rina@example.test',
      status: 'ACTIVE',
      mfaEnrolled: true,
      assignments: [grant],
    };
    await mockApi(page, '/auth/me', {
      status: 200,
      json: { ...SESSION, permissions: ['core.users_roles.create', 'core.users_roles.post', 'core.users_roles.view'], mfa: { enrolled: true, required: true } },
    });
    await mockApi(page, '/core/members', { status: 200, json: { data: [rina] } });
    await mockApi(page, '/core/roles', { status: 200, json: { data: [role] } });
    const s = await guarded(page, '/core/role-assignments/a-rina/actions/revoke', { status: 200, json: { data: { ...grant, effective: false } } });
    await page.setViewportSize({ width, height: 800 });
    await page.goto('/admin/users');
    await page.getByRole('button', { name: 'Manage Rina Wulandari' }).click();
    await page.getByRole('button', { name: /^Revoke QCI/ }).click();
    const confirm = page.getByRole('alertdialog', { name: /^Revoke QCI/ });
    await confirm.getByLabel(/^Reason/).fill('moved to another team');
    await confirm.getByRole('button', { name: 'Revoke role' }).click();

    const prompt = page.getByRole('dialog', { name: 'Enter a code to continue' });
    const field = prompt.getByRole('textbox', { name: '6-digit code' });
    await expect(field).toBeFocused();
    await axe(page);
    // Escape closes the question only
    await page.keyboard.press('Escape');
    await expect(prompt).toBeHidden();
    await expect(confirm).toContainText('Enter a code from your authenticator app to continue.');
    await expect(confirm.getByLabel(/^Reason/)).toHaveValue('moved to another team');

    await confirm.getByRole('button', { name: 'Revoke role' }).click();
    await field.fill('999999');
    await prompt.getByRole('button', { name: 'Continue' }).click();
    await expect(prompt.getByText('This code is not correct or was already used. Enter the next one.')).toBeVisible();
    await field.fill('123456');
    await prompt.getByRole('button', { name: 'Continue' }).click();
    await expect(prompt).toBeHidden();
    await expect(confirm).toBeHidden();
    expect(s.sent).toHaveLength(3);
    expect(s.sent.map((r) => r.body)).toEqual(Array(3).fill({ reason: 'moved to another team' }));
  });
}

test('an approval asks for a code and goes through as the same request', async ({ page }) => {
  const id = '00000000-0000-7000-8000-000000000007';
  await mockApi(page, '/auth/me', {
    status: 200,
    json: { ...SESSION, permissions: ['inventory.adjustment.approve'], mfa: { enrolled: true, required: true } },
  });
  const row = {
    id,
    code: null,
    version: 1,
    status: 'SUBMITTED',
    plantId: 'p1',
    plantCode: 'P1',
    effectiveDate: '2026-11-06',
    reasonCode: 'DAMAGE',
    note: 'Edge bent',
    direction: 'MINUS',
    itemId: 'i1',
    itemCode: 'SHEET-SPCC-12',
    itemName: 'SPCC sheet 1.2 mm',
    lotNo: 'L2611-0001',
    locationCode: 'RM-A01',
    stockStatus: 'UNRESTRICTED',
    qty: '15',
    uomCode: 'KG',
    requestedById: 'u-other',
    requestedByName: 'Inventory controller',
    submittedAt: '2026-11-06T09:00:00Z',
    decidedByName: null,
    decidedAt: null,
    rejectReason: null,
  };
  await mockApi(page, '/query/inventory.adjustments?*', {
    status: 200,
    json: { data: [row], meta: { total: 1, page: { number: 1, size: 20 }, asOf: '2026-11-06T02:00:00Z', timezone: 'Asia/Jakarta' } },
  });
  const s = await guarded(page, `/inventory/adjustments/${id}/approve`, {
    status: 201,
    json: { data: { documentId: id, docNo: 'ADJ-P1-2026-0001', productionDate: '2026-11-06', replayed: false, lotId: null, lotNo: null } },
  });
  await page.goto(`/inventory/adjustments?request=${id}`);
  await page.getByRole('button', { name: 'Approve' }).click();
  const prompt = page.getByRole('dialog', { name: 'Enter a code to continue' });
  await prompt.getByRole('textbox', { name: '6-digit code' }).fill('123456');
  await prompt.getByRole('button', { name: 'Continue' }).click();
  await expect(page.getByText('Adjustment approved and posted')).toBeVisible();
  expect(s.sent).toHaveLength(2);
  expect(s.sent[0]!.key).toMatch(/^adj-approve-/);
  expect(s.sent[1]!.key).toBe(s.sent[0]!.key);
});
