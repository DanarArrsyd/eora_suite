'use client';

import * as React from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, Copy, Download } from 'lucide-react';
import { api, ApiError, call, CodeForm, failureMessage, ME_KEY, safeNext, useMe, useSessionActions } from '@eora/features/auth';
import { ConfirmDialog } from '@eora/features/patterns';
import { Button, ErrorState, InlineAlert, LoadingState } from '@eora/ui';
import { AuthCard } from './auth-card';

/*
 * Two-step sign-in of the signed-in user (A4, D-158): set up an authenticator app, keep the ten recovery codes, change the
 * phone, turn it off where no role requires it. Reached from the account menu, and by itself while a role requires it.
 */

const KEY = ['auth', 'mfa'] as const;

type Enrollment = { secret: string; qrSvg: string };

export function TwoStepSignIn() {
  const router = useRouter();
  const next = safeNext(useSearchParams().get('next'));
  const client = useQueryClient();
  const me = useMe();
  const { logout } = useSessionActions();
  const [codes, setCodes] = React.useState<string[] | null>(null);
  const [changing, setChanging] = React.useState(false);
  const signedOut = me.data === null;

  React.useEffect(() => {
    if (signedOut) router.replace(`/login?next=${encodeURIComponent(`/mfa?next=${encodeURIComponent(next)}`)}`);
  }, [signedOut, next, router]);

  const state = useQuery({ queryKey: KEY, queryFn: async () => (await call(() => api.GET('/auth/mfa'))).data, enabled: !!me.data });
  const signOut = () => logout.mutate(undefined, { onSettled: () => router.replace(`/login?next=${encodeURIComponent(next)}`) });
  const refresh = () => Promise.all([client.invalidateQueries({ queryKey: ME_KEY }), client.invalidateQueries({ queryKey: KEY, exact: true })]);

  if (me.isPending || !me.data || (state.isPending && !state.isError)) return <LoadingState title="Checking your session…" />;
  if (state.isError) {
    return (
      <ErrorState
        title="Two-step sign-in could not be loaded"
        description={failureMessage(state.error)}
        action={<Button onClick={() => void state.refetch()}>Try again</Button>}
      />
    );
  }
  if (codes) {
    return (
      <RecoveryCodes
        codes={codes}
        account={me.data.user.email}
        onDone={async () => {
          await refresh();
          setCodes(null);
          setChanging(false);
          router.replace(next);
        }}
      />
    );
  }
  if (!state.data.enrolled || changing) {
    return (
      <SetUp
        change={state.data.enrolled}
        // what the open workspace asks for: a role elsewhere never shuts the way back to this one
        required={me.data.mfa.required}
        onCodes={setCodes}
        onLeave={state.data.enrolled ? () => setChanging(false) : me.data.mfa.required ? signOut : () => router.replace(next)}
        onSignOut={signOut}
      />
    );
  }
  return (
    <Manage
      required={state.data.required}
      left={state.data.recoveryCodesLeft}
      onCodes={setCodes}
      onChange={() => setChanging(true)}
      onOff={refresh}
      onLeave={() => router.replace(next)}
    />
  );
}

function SetUp({
  change,
  required,
  onCodes,
  onLeave,
  onSignOut,
}: {
  change: boolean;
  required: boolean;
  onCodes: (codes: string[]) => void;
  onLeave: () => void;
  onSignOut: () => void;
}) {
  const [manual, setManual] = React.useState(false);
  const enrollment = useQuery({
    queryKey: [...KEY, 'enrollment'],
    queryFn: async (): Promise<Enrollment> => (await call(() => api.POST('/auth/mfa/enrollment'))).data,
    // one secret per visit: reading again would replace the one just scanned
    staleTime: Infinity,
    gcTime: 0,
    retry: false,
    refetchOnReconnect: false,
  });
  const leave = (
    <Button variant="link" onClick={onLeave}>
      {change ? 'Keep the current phone' : required ? 'Sign out' : 'Not now'}
    </Button>
  );
  if (enrollment.isPending) return <LoadingState title="Preparing your code…" />;
  if (enrollment.isError) {
    const again = enrollment.error instanceof ApiError && enrollment.error.code === 'SIGN_IN_AGAIN';
    return (
      <AuthCard title={again ? 'Sign in again first' : 'Two-step sign-in could not be prepared'} footer={again ? undefined : leave}>
        <div className="flex flex-col gap-4">
          <p className="m-0 text-sm text-ink">
            {again ? 'You signed in a while ago. Sign in again, then set up your phone.' : failureMessage(enrollment.error)}
          </p>
          <Button variant="primary" onClick={() => (again ? onSignOut() : void enrollment.refetch())}>
            {again ? 'Sign in again' : 'Try again'}
          </Button>
        </div>
      </AuthCard>
    );
  }
  const { secret, qrSvg } = enrollment.data;
  return (
    <AuthCard
      title={change ? 'Set up the new phone' : 'Set up two-step sign-in'}
      description={required && !change ? 'Your roles need a code from your phone at every sign-in.' : undefined}
      footer={leave}
    >
      <ol className="m-0 flex list-decimal flex-col gap-5 pl-5 text-sm text-ink marker:font-semibold">
        <li className="pl-1">Install Google Authenticator or Microsoft Authenticator on your phone.</li>
        <li className="pl-1">
          <p className="m-0">In the app, add an account and scan this code.</p>
          {/* the picture comes from the EORA server; the secret never leaves this page */}
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img
            src={`data:image/svg+xml;utf8,${encodeURIComponent(qrSvg)}`}
            alt="QR code for your authenticator app"
            width={200}
            height={200}
            className="mt-3 rounded-md border border-line bg-surface"
          />
          {manual ? (
            <p className="mt-3 mb-0 text-[13px] text-ink-2">
              Key: <span className="font-mono text-ink select-all">{secret.match(/.{1,4}/g)!.join(' ')}</span>
            </p>
          ) : (
            <Button variant="link" className="mt-1" onClick={() => setManual(true)}>
              Cannot scan? Show the key
            </Button>
          )}
        </li>
        <li className="pl-1">
          <p className="mt-0 mb-3">Enter the code the app shows.</p>
          <CodeForm
            submitLabel={change ? 'Use this phone' : 'Turn on two-step sign-in'}
            recovery={false}
            onCode={async (code) => onCodes((await call(() => api.POST('/auth/mfa/enrollment/confirm', { body: { code } }))).data.recoveryCodes)}
          />
        </li>
      </ol>
    </AuthCard>
  );
}

function RecoveryCodes({ codes, account, onDone }: { codes: string[]; account: string; onDone: () => Promise<void> }) {
  const [copied, setCopied] = React.useState<boolean | null>(null);
  const [busy, setBusy] = React.useState(false);
  const text = `EORA recovery codes for ${account}\nEach code works once.\n\n${codes.join('\n')}\n`;
  const download = () => {
    const url = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = 'eora-recovery-codes.txt';
    a.click();
    URL.revokeObjectURL(url);
  };
  return (
    <AuthCard title="Keep your recovery codes" description="Without your phone, one of these signs you in. Each works once, and they are shown only now.">
      <div className="flex flex-col gap-5">
        <ul aria-label="Recovery codes" className="m-0 grid list-none grid-cols-2 gap-x-6 gap-y-2 p-0 font-mono text-[15px] text-ink">
          {codes.map((c) => (
            <li key={c}>{c}</li>
          ))}
        </ul>
        <div className="flex flex-wrap gap-2">
          <Button
            onClick={() =>
              // no clipboard outside https and localhost
              void (navigator.clipboard?.writeText(text) ?? Promise.reject(new Error('no clipboard'))).then(
                () => setCopied(true),
                () => setCopied(false),
              )
            }
          >
            {copied ? <Check aria-hidden="true" className="size-4" /> : <Copy aria-hidden="true" className="size-4" />}
            {copied ? 'Copied' : 'Copy codes'}
          </Button>
          <Button onClick={download}>
            <Download aria-hidden="true" className="size-4" />
            Download codes
          </Button>
        </div>
        {copied === false ? <InlineAlert tone="danger" title="The codes could not be copied. Download them or write them down." /> : null}
        <Button
          variant="primary"
          className="w-full"
          disabled={busy}
          onClick={() => {
            setBusy(true);
            void onDone();
          }}
        >
          I saved the codes
        </Button>
      </div>
    </AuthCard>
  );
}

function Manage({
  required,
  left,
  onCodes,
  onChange,
  onOff,
  onLeave,
}: {
  required: boolean;
  left: number;
  onCodes: (codes: string[]) => void;
  onChange: () => void;
  onOff: () => Promise<unknown>;
  onLeave: () => void;
}) {
  const [ask, setAsk] = React.useState<'codes' | 'off' | null>(null);
  const fail = (e: unknown, fallback: string) => new Error(failureMessage(e, fallback));
  return (
    <AuthCard
      title="Two-step sign-in is on"
      footer={
        <Button variant="link" onClick={onLeave}>
          Back to EORA
        </Button>
      }
    >
      <div className="flex flex-col gap-5">
        <dl className="m-0 grid grid-cols-[minmax(0,1fr)_auto] gap-y-2 text-sm">
          <dt className="text-ink-2">Recovery codes left</dt>
          <dd className="m-0 font-medium text-ink tabular-nums">{left} of 10</dd>
        </dl>
        {left <= 2 ? <InlineAlert tone="warning" title="Few recovery codes are left. Get new ones." /> : null}
        <div className="flex flex-wrap gap-2">
          <Button onClick={() => setAsk('codes')}>New recovery codes</Button>
          <Button onClick={onChange}>Change phone</Button>
          {required ? null : (
            <Button variant="danger-outline" onClick={() => setAsk('off')}>
              Turn off
            </Button>
          )}
        </div>
      </div>
      <ConfirmDialog
        open={ask === 'codes'}
        onOpenChange={(o) => (o ? undefined : setAsk(null))}
        title="Get new recovery codes?"
        description="The old codes stop working."
        confirmLabel="Get new codes"
        onConfirm={async () => {
          try {
            onCodes((await call(() => api.POST('/auth/mfa/recovery-codes'))).data.recoveryCodes);
          } catch (e) {
            throw fail(e, 'New codes could not be made. The old ones still work.');
          }
        }}
      />
      <ConfirmDialog
        open={ask === 'off'}
        onOpenChange={(o) => (o ? undefined : setAsk(null))}
        title="Turn off two-step sign-in?"
        description="Your password alone will sign you in."
        confirmLabel="Turn off"
        tone="danger"
        onConfirm={async () => {
          try {
            await call(() => api.DELETE('/auth/mfa'));
          } catch (e) {
            throw fail(e, 'It could not be turned off.');
          }
          await onOff();
          onLeave();
        }}
      />
    </AuthCard>
  );
}
