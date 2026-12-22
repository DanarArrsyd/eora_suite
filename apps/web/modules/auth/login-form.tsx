'use client';

import * as React from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { z } from 'zod';
import { ApiError, CodeForm, failureMessage, safeNext, useMe, useSessionActions, type Me } from '@eora/features/auth';
import { EoraForm, FormTextField, type SubmitResult } from '@eora/features/patterns';
import { Button, InlineAlert, LoadingState, useText } from '@eora/ui';
import { AuthCard } from './auth-card';
import { signInText } from './text';

export function LoginForm() {
  const tx = useText(signInText);
  const router = useRouter();
  const schema = React.useMemo(
    () => z.object({ email: z.string().trim().min(1, tx.enterEmail).max(254), password: z.string().min(1, tx.enterPassword).max(1024) }),
    [tx],
  );
  const next = safeNext(useSearchParams().get('next'));
  const me = useMe();
  const { login, verifyCode, selectTenant } = useSessionActions();
  const [codeStep, setCodeStep] = React.useState(false);
  const [expired, setExpired] = React.useState(false);
  const signedIn = Boolean(me.data);
  // a sign-in in progress navigates by itself once the workspace is chosen: leaving earlier would read the session
  // with the cookie the workspace choice is about to rotate, and that request would sign the user out again
  const submitting = React.useRef(false);

  // Already signed in (e.g. back button): continue where the user was going.
  React.useEffect(() => {
    if (signedIn && !submitting.current) router.replace(next);
  }, [signedIn, next, router]);

  /** Signed in: the only workspace opens by itself, several are offered. */
  const enter = async (me: Me) => {
    let session = me;
    try {
      if (!session.activeTenantId && session.tenants.length === 1) session = await selectTenant.mutateAsync(session.tenants[0]!.id);
    } catch {
      // the workspace did not open: the workspace picker says why and offers it again
    }
    router.replace(session.activeTenantId ? next : `/select-tenant?next=${encodeURIComponent(next)}`);
  };

  const onSubmit = async (values: { email: string; password: string }): Promise<SubmitResult> => {
    submitting.current = true;
    try {
      const result = await login.mutateAsync(values);
      if (!('user' in result)) {
        setExpired(false);
        setCodeStep(true);
        return { ok: true, message: tx.passwordAccepted };
      }
      await enter(result);
      return { ok: true, message: tx.signedIn };
    } catch (e) {
      submitting.current = false;
      if (e instanceof ApiError && e.status === 401) {
        return { ok: false, message: tx.wrongLogin };
      }
      if (e instanceof ApiError && e.status === 429) return { ok: false, message: tx.tooManySignIns };
      if (e instanceof ApiError && e.status === 422) return { ok: false, message: tx.checkFields, fieldErrors: e.fieldErrors };
      return { ok: false, message: failureMessage(e, tx.signInFailed) };
    }
  };

  if (me.isPending || (signedIn && !codeStep)) return <LoadingState title={signedIn ? tx.opening : tx.checkingSession} />;

  if (codeStep) {
    return (
      <AuthCard
        title={tx.enterCode}
        description={tx.enterCodeNote}
        footer={
          <Button
            variant="link"
            onClick={() => {
              submitting.current = false;
              setCodeStep(false);
            }}
          >
            {tx.backToSignInStep}
          </Button>
        }
      >
        <CodeForm
          submitLabel={tx.signIn}
          onCode={async (code) => {
            try {
              await enter(await verifyCode.mutateAsync(code));
            } catch (e) {
              // the first step is ten minutes old, or the password changed meanwhile
              if (e instanceof ApiError && e.status === 401) {
                submitting.current = false;
                setExpired(true);
                setCodeStep(false);
                return;
              }
              throw e;
            }
          }}
        />
      </AuthCard>
    );
  }

  return (
    <AuthCard title={tx.signIn} description={tx.useInvited} footer={tx.newHere}>
      {expired ? <InlineAlert tone="warning" title={tx.tookTooLong} className="mb-4" /> : null}
      <EoraForm schema={schema} defaultValues={{ email: '', password: '' }} onSubmit={onSubmit} label={tx.signIn} submitLabel={tx.signIn} actionsLayout="stack">
        <FormTextField name="email" label={tx.email} type="email" autoComplete="username" inputMode="email" />
        <FormTextField name="password" label={tx.password} type="password" autoComplete="current-password" />
        <Link href="/password/forgot" className="-mt-1 self-start text-[13px] text-link underline-offset-2 hover:underline">
          {tx.forgot}
        </Link>
      </EoraForm>
    </AuthCard>
  );
}
