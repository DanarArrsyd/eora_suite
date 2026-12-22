'use client';

import { useText } from '@eora/ui';
import * as React from 'react';
import Link from 'next/link';
import { z } from 'zod';
import { api, ApiError, call, failureMessage } from '@eora/features/auth';
import { EoraForm, FormTextField, type SubmitResult } from '@eora/features/patterns';
import { AuthCard } from './auth-card';
import { signInText } from './text';

/** Forgot password (doc 25 §2.3): the answer is the same whether or not the address has an account. */
export function ForgotPassword() {
  const tx = useText(signInText);
  const schema = React.useMemo(() => z.object({ email: z.string().trim().min(1, tx.enterEmail).max(254) }), [tx]);
  const [sentTo, setSentTo] = React.useState<string | null>(null);

  const onSubmit = async (values: { email: string }): Promise<SubmitResult> => {
    try {
      await call(() => api.POST('/auth/password/forgot', { body: values }));
      setSentTo(values.email);
      return { ok: true };
    } catch (e) {
      if (e instanceof ApiError && e.status === 422) return { ok: false, message: tx.checkField, fieldErrors: e.fieldErrors };
      if (e instanceof ApiError && e.status === 429) return { ok: false, message: tx.tooMany };
      return { ok: false, message: failureMessage(e, tx.notSent) };
    }
  };

  if (sentTo) {
    return (
      <AuthCard
        title={tx.checkEmail}
        description={tx.linkSent(sentTo)}
        footer={
          <Link href="/login" className="text-link underline-offset-2 hover:underline">
            {tx.backToSignIn}
          </Link>
        }
      >
        <p className="m-0 text-sm text-ink-2">{tx.noEmail}</p>
      </AuthCard>
    );
  }

  return (
    <AuthCard
      title={tx.resetPassword}
      description={tx.resetNote}
      footer={
        <Link href="/login" className="text-link underline-offset-2 hover:underline">
          {tx.backToSignIn}
        </Link>
      }
    >
      <EoraForm schema={schema} defaultValues={{ email: '' }} onSubmit={onSubmit} label={tx.resetPassword} submitLabel={tx.sendLink} actionsLayout="stack">
        <FormTextField name="email" label={tx.email} type="email" autoComplete="username" inputMode="email" />
      </EoraForm>
    </AuthCard>
  );
}
