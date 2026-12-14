import { describe, expect, it } from 'vitest';
import { ApiError, call, failureMessage, setCodePrompt } from './api';
import { safeNext } from './session';

const response = (status: number) => new Response(null, { status });

describe('safeNext (no open redirect after sign-in)', () => {
  it.each([
    ['/ppic/control-tower?view=hold', '/ppic/control-tower?view=hold'],
    ['//evil.example/x', '/'],
    ['/\\evil.example', '/'],
    ['/\t/evil.example/x', '/'],
    ['/\n/evil.example/x', '/'],
    ['/\t\\evil.example', '/'],
    ['/.//evil.example', '/'],
    ['/mfa?next=%2Fppic', '/mfa?next=%2Fppic'],
    ['/ppic#mps', '/ppic#mps'],
    ['https://evil.example', '/'],
    ['', '/'],
    [null, '/'],
  ])('%s → %s', (next, expected) => {
    expect(safeNext(next)).toBe(expected);
  });
});

describe('call / ApiError', () => {
  it('returns data on success and turns a problem+json body into ApiError with field errors', async () => {
    expect(await call(async () => ({ data: { ok: 1 }, response: response(200) }))).toEqual({ ok: 1 });

    const problem = {
      type: 't',
      title: 'Validation failed',
      status: 422,
      code: 'VALIDATION_FAILED',
      errors: { email: ['Required.', 'Second.'] },
      reference: 'ab12-cd34',
    };
    const error = await call(async () => ({ error: problem, response: response(422) })).catch((e: unknown) => e);
    expect(error).toBeInstanceOf(ApiError);
    expect((error as ApiError).code).toBe('VALIDATION_FAILED');
    expect((error as ApiError).fieldErrors).toEqual({ email: 'Required.' });
    expect(failureMessage(error)).toBe('Validation failed Reference ab12-cd34.');
  });

  it('does not trust a body that is not problem+json', async () => {
    const error = (await call(async () => ({ error: '<html>', response: response(502) })).catch((e: unknown) => e)) as ApiError;
    expect(error.problem).toBeNull();
    expect(failureMessage(new TypeError('offline'))).toBe('The request could not be completed. Check your connection and try again.');
  });
});

describe('a fresh code for an action that wants one (D-151, D-158)', () => {
  const refused = () => ({ error: { type: 't', title: 'Code needed', status: 403, code: 'STEP_UP_REQUIRED' }, response: response(403) });

  it('asks once and sends the same request again; without a code the refusal stands', async () => {
    let asked = 0;
    let sent = 0;
    const request = async () => (++sent === 1 ? refused() : { data: { ok: 1 }, response: response(200) });
    setCodePrompt(async () => ++asked > 0);
    expect(await call(request)).toEqual({ ok: 1 });
    expect([asked, sent]).toEqual([1, 2]);

    sent = 0;
    setCodePrompt(async () => false);
    const error = (await call(async () => (sent++, refused())).catch((e: unknown) => e)) as ApiError;
    expect([error.code, sent]).toEqual(['STEP_UP_REQUIRED', 1]);
    setCodePrompt(null);
  });

  it('does not ask for any other refusal', async () => {
    let asked = 0;
    setCodePrompt(async () => ++asked > 0);
    await call(async () => ({ error: { type: 't', title: 'Forbidden', status: 403, code: 'FORBIDDEN' }, response: response(403) })).catch(() => undefined);
    expect(asked).toBe(0);
    setCodePrompt(null);
  });
});
