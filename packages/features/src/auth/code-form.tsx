'use client';

import * as React from 'react';
import { Button, Field, InlineAlert, Input, useText, text } from '@eora/ui';
import { ApiError, failureMessage } from './api';
import { authText } from './text';

/** What to tell when a code was refused (doc 24 §5), in words that say what to do next. */
export function codeMessage(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.code === 'MFA_LOCKED') return error.problem?.detail ?? text(authText).tooManyWrong;
    if (error.status === 429) return text(authText).tooMany;
    if (error.code === 'MFA_CODE_INVALID' || error.status === 422) return text(authText).codeWrong;
  }
  return failureMessage(error, text(authText).codeNotChecked);
}

/**
 * One field for a code from the authenticator app (A4, D-158); with `recovery`, the same field takes a recovery code
 * instead. `onCode` throws when the code is refused.
 */
export function CodeForm({
  submitLabel,
  onCode,
  recovery = true,
  onCancel,
}: {
  submitLabel: string;
  onCode: (code: string) => Promise<void>;
  recovery?: boolean;
  onCancel?: () => void;
}) {
  const tx = useText(authText);
  const [code, setCode] = React.useState('');
  const [useRecovery, setUseRecovery] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);
  const input = React.useRef<HTMLInputElement>(null);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    e.stopPropagation(); // a dialog opened from another form never submits that one
    const plain = code.replace(/[\s-]/g, '');
    if (useRecovery ? plain.length !== 10 : !/^\d{6}$/.test(plain)) {
      setError(useRecovery ? tx.enterRecovery : tx.enterSix);
      input.current?.focus();
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await onCode(plain);
    } catch (err) {
      setError(codeMessage(err));
      setCode('');
      input.current?.focus();
    } finally {
      setBusy(false);
    }
  };

  return (
    <form noValidate aria-label={submitLabel} onSubmit={(e) => void submit(e)} className="flex flex-col gap-4">
      {error ? <InlineAlert tone="danger" title={error} /> : null}
      <Field label={useRecovery ? tx.recoveryCode : tx.sixDigits} required>
        {(control) => (
          <Input
            {...control}
            ref={input}
            autoFocus
            value={code}
            onChange={(e) => setCode(e.target.value)}
            inputMode={useRecovery ? 'text' : 'numeric'}
            autoComplete="one-time-code"
            autoCapitalize="none"
            spellCheck={false}
            maxLength={20}
            className="text-center font-mono text-lg tracking-[0.2em]"
          />
        )}
      </Field>
      {recovery ? (
        <Button
          type="button"
          variant="link"
          className="self-start"
          onClick={() => {
            setUseRecovery(!useRecovery);
            setCode('');
            setError(null);
            input.current?.focus();
          }}
        >
          {useRecovery ? tx.useApp : tx.useRecovery}
        </Button>
      ) : null}
      <div className="flex justify-end gap-2">
        {onCancel ? (
          <Button type="button" disabled={busy} onClick={onCancel}>
            {tx.cancel}
          </Button>
        ) : null}
        <Button type="submit" variant="primary" disabled={busy} className={onCancel ? undefined : 'w-full'}>
          {busy ? tx.checking : submitLabel}
        </Button>
      </div>
    </form>
  );
}
