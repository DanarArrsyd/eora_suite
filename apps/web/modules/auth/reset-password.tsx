'use client';

import * as React from 'react';
import Link from 'next/link';
import { useQueryClient } from '@tanstack/react-query';
import { api, ApiError, call, failureMessage, ME_KEY } from '@eora/features/auth';
import { EoraForm, FormTextField, type SubmitResult } from '@eora/features/patterns';
import { Button, ErrorState, LoadingState, useText } from '@eora/ui';
import { AuthCard } from './auth-card';
import { useHashToken } from './hash-token';
import { newPasswordSchema, type NewPassword } from './schemas';
import { signInText } from './text';

/** Reset with the delivered secret (doc 25 §2.3): success ends every session of the account. */
export function ResetPassword() {
  const tx = useText(signInText);
  const token = useHashToken();
  const client = useQueryClient();
  const [done, setDone] = React.useState(false);
  const schema = React.useMemo(() => newPasswordSchema(tx), [tx]);

  if (token === undefined) return <LoadingState title={tx.readingReset} />;
  if (token === null) {
    return (
      <ErrorState
        title={tx.resetIncomplete}
        description={tx.resetAgain}
        action={
          <Button asChild variant="secondary">
            <Link href="/password/forgot">{tx.newLink}</Link>
          </Button>
        }
      />
    );
  }
  if (done) {
    return (
      <AuthCard title={tx.passwordChanged} description={tx.passwordChangedNote}>
        <Button asChild variant="primary" className="w-full">
          <Link href="/login">{tx.signIn}</Link>
        </Button>
      </AuthCard>
    );
  }

  const onSubmit = async (values: NewPassword): Promise<SubmitResult> => {
    try {
      await call(() => api.POST('/auth/password/reset', { body: { token, ...values } }));
      client.setQueryData(ME_KEY, null);
      setDone(true);
      return { ok: true, message: tx.passwordChanged };
    } catch (e) {
      if (e instanceof ApiError && e.status === 422) {
        const fields = e.fieldErrors;
        if (fields.token) return { ok: false, message: tx.resetInvalid };
        return { ok: false, message: tx.checkFields, fieldErrors: fields };
      }
      if (e instanceof ApiError && e.status === 429) return { ok: false, message: tx.tooMany };
      return { ok: false, message: failureMessage(e, tx.notChanged) };
    }
  };

  return (
    <AuthCard title={tx.chooseNew} description={tx.chooseNewNote}>
      <EoraForm
        schema={schema}
        defaultValues={{ password: '', password_confirmation: '' }}
        onSubmit={onSubmit}
        label={tx.chooseNew}
        submitLabel={tx.changePassword}
        actionsLayout="stack"
      >
        <FormTextField name="password" label={tx.newPassword} type="password" autoComplete="new-password" hint={tx.passwordHint} required />
        <FormTextField name="password_confirmation" label={tx.repeatPassword} type="password" autoComplete="new-password" required />
      </EoraForm>
    </AuthCard>
  );
}
