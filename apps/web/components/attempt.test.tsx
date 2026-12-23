import { act, renderHook } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@eora/features/auth', () => {
  class ApiError extends Error {
    fieldErrors = {};
    constructor(
      public status: number,
      public problem: { code?: string } | null,
    ) {
      super('refused');
    }
    get code() {
      return this.problem?.code;
    }
  }
  return { ApiError, failureMessage: (_e: unknown, fallback: string) => fallback };
});
import { ApiError } from '@eora/features/auth';
import { useAttempt } from './attempt';

const problem = (status: number, code?: string) => new ApiError(status, code ? ({ code } as never) : null);

describe('a posting attempt (ADR-0014)', () => {
  function start() {
    const keys: string[] = [];
    const hook = renderHook(() => useAttempt<string>('t'));
    const send = (body: string, answer: unknown) =>
      act(async () => {
        await hook.result.current
          .run(body, async (key) => {
            keys.push(key);
            if (answer instanceof Error) throw answer;
            return answer;
          })
          .catch(() => undefined);
      });
    return { keys, send, lost: () => hook.result.current.lost };
  }

  it('keeps the request and the key until it is known what became of it', async () => {
    const t = start();
    await t.send('a', problem(504));
    expect(t.lost()).toBe('a');
    // the first try is still being saved; then the session ran out: neither says it was refused
    await t.send('a', problem(409, 'IDEMPOTENCY_IN_PROGRESS'));
    expect(t.lost()).toBe('a');
    await t.send('a', problem(401));
    expect(t.lost()).toBe('a');
    await t.send('a', new TypeError('offline'));
    await t.send('a', 'posted');
    expect(t.lost()).toBeNull();
    expect(new Set(t.keys).size).toBe(1);
    await t.send('b', 'posted');
    expect(t.keys.at(-1)).not.toBe(t.keys[0]);
  });

  it('lets the entry change after a refusal, under the same key', async () => {
    const t = start();
    await t.send('a', problem(422));
    expect(t.lost()).toBeNull();
    await t.send('b', problem(403));
    expect(t.lost()).toBeNull();
    await t.send('b', 'posted');
    expect(new Set(t.keys).size).toBe(1);
  });

  it('never gets stuck on a key that another request used', async () => {
    const t = start();
    await t.send('a', problem(502));
    await t.send('b', problem(409, 'IDEMPOTENCY_KEY_REUSED'));
    expect(t.lost()).toBeNull();
    await t.send('b', 'posted');
    expect(t.keys[1]).toBe(t.keys[0]);
    expect(t.keys[2]).not.toBe(t.keys[0]);
  });
});
