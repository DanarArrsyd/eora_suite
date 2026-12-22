'use client';

import * as React from 'react';
import Link from 'next/link';
import { api, ApiError, call, failureMessage } from '@eora/features/auth';
import { EoraForm, FormTextField, type SubmitResult } from '@eora/features/patterns';
import { Button, ErrorState, LoadingState, useText } from '@eora/ui';
import { AuthCard } from './auth-card';
import { useHashToken } from './hash-token';
import { newPasswordSchema, type NewPassword } from './schemas';
import { signInText } from './text';

/** Invitation acceptance (doc 25 §2.4): the delivered secret sets the first password and activates the membership. */
export function AcceptInvitation() {
  const tx = useText(signInText);
  const token = useHashToken();
  const [done, setDone] = React.useState(false);
  const schema = React.useMemo(() => newPasswordSchema(tx), [tx]);

  if (token === undefined) return <LoadingState title={tx.readingInvitation} />;
  if (token === null) {
    return <ErrorState title={tx.invitationIncomplete} description={tx.invitationAgain} />;
  }
  if (done) {
    return (
      <AuthCard title={tx.accountReady} description={tx.accountReadyNote}>
        <Button asChild variant="primary" className="w-full">
          <Link href="/login">{tx.signIn}</Link>
        </Button>
      </AuthCard>
    );
  }

  const onSubmit = async (values: NewPassword): Promise<SubmitResult> => {
    try {
      await call(() => api.POST('/auth/invitations/accept', { body: { token, ...values } }));
      setDone(true);
      return { ok: true, message: tx.passwordSet };
    } catch (e) {
      if (e instanceof ApiError && e.status === 422) {
        const fields = e.fieldErrors;
        if (fields.token) return { ok: false, message: tx.invitationInvalid };
        return { ok: false, message: tx.checkFields, fieldErrors: fields };
      }
      if (e instanceof ApiError && e.status === 409) return { ok: false, message: failureMessage(e) };
      if (e instanceof ApiError && e.status === 429) return { ok: false, message: tx.tooMany };
      return { ok: false, message: failureMessage(e, tx.invitationFailed) };
    }
  };

  return (
    <AuthCard title={tx.setPassword} description={tx.setPasswordNote}>
      <EoraForm
        schema={schema}
        defaultValues={{ password: '', password_confirmation: '' }}
        onSubmit={onSubmit}
        label={tx.setPassword}
        submitLabel={tx.activate}
        actionsLayout="stack"
      >
        <FormTextField name="password" label={tx.newPassword} type="password" autoComplete="new-password" hint={tx.passwordHint} required />
        <FormTextField name="password_confirmation" label={tx.repeatPassword} type="password" autoComplete="new-password" required />
      </EoraForm>
    </AuthCard>
  );
}
