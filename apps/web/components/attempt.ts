'use client';

import * as React from 'react';
import { ApiError } from '@eora/features/auth';

/**
 * One posting attempt under one Idempotency-Key (ADR-0014). When its answer never came the request is kept as it was sent:
 * the form freezes on it, and trying again sends the same request with the same key, so it finds what was posted instead of
 * posting twice. A refusal posted nothing, so the entries may change and the key stays; success starts a new attempt.
 */
export function useAttempt<B>(prefix: string) {
  const key = React.useRef('');
  const [lost, setLost] = React.useState<B | null>(null);
  const run = async <R>(body: B, send: (key: string, body: B) => Promise<R>): Promise<R> => {
    key.current ||= `${prefix}-${crypto.randomUUID()}`;
    try {
      const answer = await send(key.current, body);
      key.current = '';
      setLost(null);
      return answer;
    } catch (e) {
      const unknown = !(e instanceof ApiError) || e.status >= 500;
      setLost(unknown ? body : null);
      throw e;
    }
  };
  return { lost, run };
}
