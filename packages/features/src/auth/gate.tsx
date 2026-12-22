'use client';

import * as React from 'react';
import { useRouter } from 'next/navigation';
import { Button, ErrorState, LoadingState, useText } from '@eora/ui';
import { ShellSessionProvider, type ShellIdentity } from '../shell/session';
import { failureMessage } from './api';
import { useMe, useSessionActions } from './session';
import { StepUpPrompt } from './step-up';
import { authText } from './text';

function currentPath(): string {
  return typeof window === 'undefined' ? '/' : window.location.pathname + window.location.search;
}

/**
 * Workspace guard (ADR-0006, doc 25 §4): the workspace renders only for a signed-in user with an active tenant. No
 * session → `/login?next=…`; no tenant → `/select-tenant?next=…`; a role that requires two-step sign-in and no
 * authenticator yet → `/mfa?next=…` (D-158). The server enforces every permission and scope; this
 * gate only decides which screen to show.
 */
export function AuthGate({ children }: { children: React.ReactNode }) {
  const tx = useText(authText);
  const router = useRouter();
  const me = useMe();
  const actions = useSessionActions();
  const target =
    me.data === null ? 'login' : me.data && !me.data.activeTenantId ? 'select-tenant' : me.data?.mfa.required && !me.data.mfa.enrolled ? 'mfa' : null;

  React.useEffect(() => {
    if (target) router.replace(`/${target}?next=${encodeURIComponent(currentPath())}`);
  }, [target, router]);

  const { selectTenant, selectPlant, selectLocale, logout } = actions;
  const identity = React.useMemo<ShellIdentity | null>(() => {
    const data = me.data;
    const tenant = data?.tenants.find((t) => t.id === data.activeTenantId);
    if (!data || !tenant) return null;
    return {
      user: { name: data.user.displayName, email: data.user.email },
      tenant,
      tenants: data.tenants,
      plants: data.plants,
      activePlantId: data.activePlantId,
      permissions: data.permissions,
      selectTenant: (id) => selectTenant.mutateAsync(id),
      selectPlant: (id) => selectPlant.mutateAsync(id),
      selectLocale: (locale) => selectLocale.mutateAsync(locale),
      signOut: async () => {
        await logout.mutateAsync().catch(() => undefined); // signed out locally either way
        router.replace('/login');
      },
    };
  }, [me.data, selectTenant, selectPlant, selectLocale, logout, router]);

  if (me.isError) {
    return (
      <main className="grid min-h-dvh place-items-center bg-workspace">
        <ErrorState
          title={tx.sessionNotChecked}
          description={failureMessage(me.error)}
          action={
            <Button variant="primary" onClick={() => void me.refetch()}>
              {tx.tryAgain}
            </Button>
          }
        />
      </main>
    );
  }
  if (!identity || target) {
    return (
      <main className="grid min-h-dvh place-items-center bg-workspace">
        <LoadingState title={target === 'mfa' ? tx.openingTwoStep : target ? tx.redirecting : tx.checkingSession} />
      </main>
    );
  }
  return (
    <ShellSessionProvider identity={identity}>
      {children}
      <StepUpPrompt />
    </ShellSessionProvider>
  );
}
