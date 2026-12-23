'use client';

import * as React from 'react';
import { ApiError, failureMessage } from '@eora/features/auth';
import { text } from '@eora/ui';
import { commonText } from './text';

/** No answer, or a server that broke before it could give one: the request may have been saved. */
const unanswered = (e: unknown) => !(e instanceof ApiError) || e.status >= 500;
/** Refusals given before the server looks at the key: they say nothing about an earlier try. */
const BEFORE_THE_KEY = [401, 403, 419, 428, 429];

/** What the failure of an attempt means for the request: still unknown, taken by another request, or refused. */
export function outcomeOf(e: unknown, wasLost: boolean): 'unknown' | 'reused' | 'refused' {
  if (unanswered(e)) return 'unknown';
  const { code, status } = e as ApiError;
  // the first try is still being saved: what it did is not known yet
  if (code === 'IDEMPOTENCY_IN_PROGRESS') return 'unknown';
  if (code === 'IDEMPOTENCY_KEY_REUSED') return 'reused';
  return wasLost && BEFORE_THE_KEY.includes(status) ? 'unknown' : 'refused';
}

/** What to tell about a failed attempt; null when there was no answer, which `LostAnswer` explains. */
export function attemptProblem(e: unknown, fallback: string): string | null {
  if (unanswered(e)) return null;
  const error = e as ApiError;
  if (error.code === 'IDEMPOTENCY_KEY_REUSED') return text(commonText).earlierSaved;
  return Object.values(error.fieldErrors)[0] ?? failureMessage(e, fallback);
}

/**
 * One posting attempt under one Idempotency-Key (ADR-0014). While it is not known whether the request was saved, it is kept
 * as it was sent: the form freezes on it, and trying again sends the same request with the same key, so it finds what was
 * posted instead of posting twice. A refusal saved nothing: the entries may change and the key stays. Success, or a key that
 * turns out to be used, starts a new attempt.
 */
export function useAttempt<B>(prefix: string) {
  const key = React.useRef('');
  const wasLost = React.useRef(false);
  const [lost, setLost] = React.useState<B | null>(null);
  const settle = (body: B | null) => {
    wasLost.current = body !== null;
    setLost(body);
  };
  const run = async <R>(body: B, send: (key: string, body: B) => Promise<R>): Promise<R> => {
    key.current ||= `${prefix}-${crypto.randomUUID()}`;
    try {
      const answer = await send(key.current, body);
      key.current = '';
      settle(null);
      return answer;
    } catch (e) {
      const outcome = outcomeOf(e, wasLost.current);
      if (outcome === 'reused') key.current = '';
      settle(outcome === 'unknown' ? body : null);
      throw e;
    }
  };
  return { lost, run };
}
