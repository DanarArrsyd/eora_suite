'use client';

import * as React from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, Copy, Download } from 'lucide-react';
import { api, ApiError, call, CodeForm, failureMessage, ME_KEY, safeNext, useMe, useSessionActions } from '@eora/features/auth';
import { ConfirmDialog } from '@eora/features/patterns';
import { Button, ErrorState, InlineAlert, LoadingState, useText } from '@eora/ui';
import { AuthCard } from './auth-card';
import { signInText } from './text';

/*
 * Two-step sign-in of the signed-in user (A4, D-158): set up an authenticator app, keep the ten recovery codes, change the
 * phone, turn it off where no role requires it. Reached from the account menu, and by itself while a role requires it.
 */

const KEY = ['auth', 'mfa'] as const;

type Enrollment = { secret: string; qrSvg: string };

export function TwoStepSignIn() {
  const tx = useText(signInText);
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

  if (me.isPending || !me.data || (state.isPending && !state.isError)) return <LoadingState title={tx.checkingSession} />;
  if (state.isError) {
    return (
      <ErrorState
        title={tx.twoStepNotLoaded}
        description={failureMessage(state.error)}
        action={<Button onClick={() => void state.refetch()}>{tx.tryAgain}</Button>}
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
  const tx = useText(signInText);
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
      {change ? tx.keepPhone : required ? tx.signOut : tx.notNow}
    </Button>
  );
  if (enrollment.isPending) return <LoadingState title={tx.preparing} />;
  if (enrollment.isError) {
    const again = enrollment.error instanceof ApiError && enrollment.error.code === 'SIGN_IN_AGAIN';
    return (
      <AuthCard title={again ? tx.signInFirst : tx.notPrepared} footer={again ? undefined : leave}>
        <div className="flex flex-col gap-4">
          <p className="m-0 text-sm text-ink">{again ? tx.signedInLongAgo : failureMessage(enrollment.error)}</p>
          <Button variant="primary" onClick={() => (again ? onSignOut() : void enrollment.refetch())}>
            {again ? tx.signInAgain : tx.tryAgain}
          </Button>
        </div>
      </AuthCard>
    );
  }
  const { secret, qrSvg } = enrollment.data;
  return (
    <AuthCard title={change ? tx.setUpNewPhone : tx.setUpTwoStep} description={required && !change ? tx.rolesNeedCode : undefined} footer={leave}>
      <ol className="m-0 flex list-decimal flex-col gap-5 pl-5 text-sm text-ink marker:font-semibold">
        <li className="pl-1">{tx.install}</li>
        <li className="pl-1">
          <p className="m-0">{tx.scan}</p>
          {/* the picture comes from the EORA server; the secret never leaves this page */}
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img
            src={`data:image/svg+xml;utf8,${encodeURIComponent(qrSvg)}`}
            alt={tx.qrCode}
            width={200}
            height={200}
            className="mt-3 rounded-md border border-line bg-surface"
          />
          {manual ? (
            <p className="mt-3 mb-0 text-[13px] text-ink-2">
              {tx.key} <span className="font-mono text-ink select-all">{secret.match(/.{1,4}/g)!.join(' ')}</span>
            </p>
          ) : (
            <Button variant="link" className="mt-1" onClick={() => setManual(true)}>
              {tx.showKey}
            </Button>
          )}
        </li>
        <li className="pl-1">
          <p className="mt-0 mb-3">{tx.enterShown}</p>
          <CodeForm
            submitLabel={change ? tx.useThisPhone : tx.turnOnTwoStep}
            recovery={false}
            onCode={async (code) => onCodes((await call(() => api.POST('/auth/mfa/enrollment/confirm', { body: { code } }))).data.recoveryCodes)}
          />
        </li>
      </ol>
    </AuthCard>
  );
}

function RecoveryCodes({ codes, account, onDone }: { codes: string[]; account: string; onDone: () => Promise<void> }) {
  const tx = useText(signInText);
  const [copied, setCopied] = React.useState<boolean | null>(null);
  const [busy, setBusy] = React.useState(false);
  const file = `${tx.codesFor(account)}\n${tx.eachOnce}\n\n${codes.join('\n')}\n`;
  const download = () => {
    const url = URL.createObjectURL(new Blob([file], { type: 'text/plain' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = 'eora-recovery-codes.txt';
    a.click();
    URL.revokeObjectURL(url);
  };
  return (
    <AuthCard title={tx.keepCodes} description={tx.keepCodesNote}>
      <div className="flex flex-col gap-5">
        <ul aria-label={tx.recoveryCodes} className="m-0 grid list-none grid-cols-2 gap-x-6 gap-y-2 p-0 font-mono text-[15px] text-ink">
          {codes.map((c) => (
            <li key={c}>{c}</li>
          ))}
        </ul>
        <div className="flex flex-wrap gap-2">
          <Button
            onClick={() =>
              // no clipboard outside https and localhost
              void (navigator.clipboard?.writeText(file) ?? Promise.reject(new Error('no clipboard'))).then(
                () => setCopied(true),
                () => setCopied(false),
              )
            }
          >
            {copied ? <Check aria-hidden="true" className="size-4" /> : <Copy aria-hidden="true" className="size-4" />}
            {copied ? tx.copied : tx.copyCodes}
          </Button>
          <Button onClick={download}>
            <Download aria-hidden="true" className="size-4" />
            {tx.downloadCodes}
          </Button>
        </div>
        {copied === false ? <InlineAlert tone="danger" title={tx.notCopied} /> : null}
        <Button
          variant="primary"
          className="w-full"
          disabled={busy}
          onClick={() => {
            setBusy(true);
            void onDone();
          }}
        >
          {tx.savedCodes}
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
  const tx = useText(signInText);
  const [ask, setAsk] = React.useState<'codes' | 'off' | null>(null);
  const fail = (e: unknown, fallback: string) => new Error(failureMessage(e, fallback));
  return (
    <AuthCard
      title={tx.twoStepOn}
      footer={
        <Button variant="link" onClick={onLeave}>
          {tx.backToEora}
        </Button>
      }
    >
      <div className="flex flex-col gap-5">
        <dl className="m-0 grid grid-cols-[minmax(0,1fr)_auto] gap-y-2 text-sm">
          <dt className="text-ink-2">{tx.codesLeft}</dt>
          <dd className="m-0 font-medium text-ink tabular-nums">{tx.ofTen(left)}</dd>
        </dl>
        {left <= 2 ? <InlineAlert tone="warning" title={tx.fewLeft} /> : null}
        <div className="flex flex-wrap gap-2">
          <Button onClick={() => setAsk('codes')}>{tx.newCodes}</Button>
          <Button onClick={onChange}>{tx.changePhone}</Button>
          {required ? null : (
            <Button variant="danger-outline" onClick={() => setAsk('off')}>
              {tx.turnOff}
            </Button>
          )}
        </div>
      </div>
      <ConfirmDialog
        open={ask === 'codes'}
        onOpenChange={(o) => (o ? undefined : setAsk(null))}
        title={tx.newCodesAsk}
        description={tx.oldStop}
        confirmLabel={tx.getCodes}
        onConfirm={async () => {
          try {
            onCodes((await call(() => api.POST('/auth/mfa/recovery-codes'))).data.recoveryCodes);
          } catch (e) {
            throw fail(e, tx.codesNotMade);
          }
        }}
      />
      <ConfirmDialog
        open={ask === 'off'}
        onOpenChange={(o) => (o ? undefined : setAsk(null))}
        title={tx.turnOffAsk}
        description={tx.passwordAlone}
        confirmLabel={tx.turnOff}
        tone="danger"
        onConfirm={async () => {
          try {
            await call(() => api.DELETE('/auth/mfa'));
          } catch (e) {
            throw fail(e, tx.notTurnedOff);
          }
          await onOff();
          onLeave();
        }}
      />
    </AuthCard>
  );
}
