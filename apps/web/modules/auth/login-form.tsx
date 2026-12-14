'use client';

import * as React from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { z } from 'zod';
import { ApiError, CodeForm, failureMessage, safeNext, useMe, useSessionActions, type Me } from '@eora/features/auth';
import { EoraForm, FormTextField, type SubmitResult } from '@eora/features/patterns';
import { Button, InlineAlert, LoadingState } from '@eora/ui';
import { AuthCard } from './auth-card';

const schema = z.object({
  email: z.string().trim().min(1, 'Enter your e-mail address.').max(254),
  password: z.string().min(1, 'Enter your password.').max(1024),
});

export function LoginForm() {
  const router = useRouter();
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

  const onSubmit = async (values: z.output<typeof schema>): Promise<SubmitResult> => {
    submitting.current = true;
    try {
      const result = await login.mutateAsync(values);
      if (!('user' in result)) {
        setExpired(false);
        setCodeStep(true);
        return { ok: true, message: 'Password accepted' };
      }
      await enter(result);
      return { ok: true, message: 'Signed in' };
    } catch (e) {
      submitting.current = false;
      if (e instanceof ApiError && e.status === 401) {
        return { ok: false, message: 'The e-mail or password is not correct, or the account is temporarily locked. Try again or reset your password.' };
      }
      if (e instanceof ApiError && e.status === 429) return { ok: false, message: 'Too many sign-in attempts. Wait one minute, then try again.' };
      if (e instanceof ApiError && e.status === 422) return { ok: false, message: 'Check the highlighted fields.', fieldErrors: e.fieldErrors };
      return { ok: false, message: failureMessage(e, 'Sign-in failed.') };
    }
  };

  if (me.isPending || (signedIn && !codeStep)) return <LoadingState title={signedIn ? 'Opening your workspace…' : 'Checking your session…'} />;

  if (codeStep) {
    return (
      <AuthCard
        title="Enter your code"
        description="Open your authenticator app and enter the code it shows for EORA."
        footer={
          <Button
            variant="link"
            onClick={() => {
              submitting.current = false;
              setCodeStep(false);
            }}
          >
            Back to sign-in
          </Button>
        }
      >
        <CodeForm
          submitLabel="Sign in"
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
    <AuthCard
      title="Sign in"
      description="Use the e-mail address your administrator invited."
      footer={<>New to EORA? Ask your administrator for an invitation. It contains the link to set your password.</>}
    >
      {expired ? <InlineAlert tone="warning" title="This sign-in took too long. Enter your password again." className="mb-4" /> : null}
      <EoraForm schema={schema} defaultValues={{ email: '', password: '' }} onSubmit={onSubmit} label="Sign in" submitLabel="Sign in" actionsLayout="stack">
        <FormTextField name="email" label="E-mail" type="email" autoComplete="username" inputMode="email" />
        <FormTextField name="password" label="Password" type="password" autoComplete="current-password" />
        <Link href="/password/forgot" className="-mt-1 self-start text-[13px] text-link underline-offset-2 hover:underline">
          Forgot your password?
        </Link>
      </EoraForm>
    </AuthCard>
  );
}
