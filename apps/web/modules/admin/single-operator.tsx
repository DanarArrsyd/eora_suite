'use client';

import * as React from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { api, call, failureMessage } from '@eora/features/auth';
import { EnterprisePage } from '@eora/features/patterns';
import { Badge, Button, Card, CardContent, CardHeader, CardTitle, ErrorState, Field, InlineAlert, LoadingState, Textarea } from '@eora/ui';
import { when } from '@/modules/master/version-ui';
import { SINGLE_OPERATOR_KEY as KEY, type SingleOperatorMode, useSingleOperatorMode } from './self-approval';

/*
 * A19 (doc 55, D-167): single-operator mode. While it is on, the Supervisor of the whole company approves, releases and
 * posts their own work; each such decision is marked self-approved. Every other role still needs a second person, and
 * nobody ever changes their own access (SoD-06). The server decides all of it; the screen only shows and asks.
 */

/** Administration → Single-Operator Mode. */
export function SingleOperatorScreen() {
  const mode = useSingleOperatorMode();
  const client = useQueryClient();
  const [reason, setReason] = React.useState('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [notice, setNotice] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);

  if (mode.isPending) return <LoadingState title="Loading single-operator mode" />;
  if (mode.isError) {
    return (
      <div className="p-6 max-md:p-4">
        <ErrorState
          title="Single-operator mode could not be loaded"
          description={failureMessage(mode.error, 'Try again in a moment.')}
          action={<Button onClick={() => void mode.refetch()}>Try again</Button>}
        />
      </div>
    );
  }
  const m = mode.data;
  const target = !m.enabled;

  const change = async () => {
    setProblem(null);
    setNotice(null);
    if (reason.trim().length < 3) {
      setProblem('Give the reason in at least 3 characters.');
      return;
    }
    setBusy(true);
    try {
      const saved = (await call(() => api.PUT('/core/single-operator-mode', { body: { enabled: target, reason: reason.trim() } }))) as {
        data: SingleOperatorMode;
      };
      client.setQueryData(KEY, saved.data);
      setReason('');
      setNotice(
        target
          ? 'Single-operator mode is on. You can now approve your own work; each such approval is marked self-approved.'
          : 'Single-operator mode is off. Every approval needs a second person again.',
      );
    } catch (e) {
      setProblem(failureMessage(e, 'Nothing changed.'));
    }
    setBusy(false);
  };

  return (
    <EnterprisePage title="Single-Operator Mode">
      {notice ? (
        <InlineAlert tone="success" title={m.enabled ? 'Switched on' : 'Switched off'} className="mb-4">
          {notice}
        </InlineAlert>
      ) : null}
      {m.enabled && m.canChange && m.otherCheckers > 0 ? (
        <InlineAlert tone="warning" title="Someone else can check your work now" className="mb-4">
          {m.otherCheckers === 1 ? '1 other person holds' : `${m.otherCheckers} other people hold`} the Supervisor or Company Super Admin role. Switch
          single-operator mode off once approvals should go to a second person again.
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_minmax(0,22rem)] gap-4 max-lg:grid-cols-1">
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2">
              Status
              <Badge tone={m.enabled ? 'warning' : 'neutral'}>{m.enabled ? 'On' : 'Off'}</Badge>
            </CardTitle>
          </CardHeader>
          <CardContent className="flex flex-col gap-3 text-[13.5px]">
            <p className="m-0 text-ink">
              {m.enabled
                ? 'The Supervisor of the whole company approves, releases and posts their own work. Each such decision is marked self-approved.'
                : 'Every approval, release and correction is decided by someone other than the person who prepared it.'}
            </p>
            <ul className="m-0 flex list-disc flex-col gap-1 pl-5 text-ink-2">
              <li>Only the Supervisor role gets this. Planners, warehouse, quality and production still need a second person.</li>
              <li>Nobody can change their own roles, on or off.</li>
              <li>Checks on the data stay: a BOM must be complete, stock must be there, a closed month refuses postings.</li>
              <li>Self-approvals are listed in Administration → Self-Approvals for review.</li>
            </ul>
            {m.changedAt ? (
              <dl className="m-0 grid grid-cols-[8rem_minmax(0,1fr)] gap-x-3 gap-y-1 border-t border-line pt-3">
                <dt className="text-ink-2">Last change</dt>
                <dd className="m-0 text-ink">
                  {m.enabled ? 'Switched on' : 'Switched off'} by {m.changedBy ?? '—'}, {when(m.changedAt)}
                </dd>
                <dt className="text-ink-2">Reason</dt>
                <dd className="m-0 text-ink">{m.reason ?? '—'}</dd>
              </dl>
            ) : null}
          </CardContent>
        </Card>
        <Card>
          <CardHeader>
            <CardTitle>{target ? 'Switch on' : 'Switch off'}</CardTitle>
          </CardHeader>
          <CardContent className="flex flex-col gap-3">
            {m.canChange ? (
              <>
                {problem ? (
                  <InlineAlert tone="danger" title="Not changed">
                    {problem}
                  </InlineAlert>
                ) : null}
                <Field label="Reason" required hint="Kept with the change and sent to the administrators, Supervisors and Company Super Admins.">
                  {(control) => <Textarea {...control} rows={3} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />}
                </Field>
                <p className="m-0 text-[12.5px] text-ink-2">You are asked for a code from your authenticator app.</p>
                <Button variant={target ? 'primary' : 'danger-outline'} disabled={busy} onClick={() => void change()}>
                  {busy ? 'Saving…' : target ? 'Switch on' : 'Switch off'}
                </Button>
              </>
            ) : (
              <p className="m-0 text-[13.5px] text-ink-2">Only a Supervisor of the whole company switches single-operator mode.</p>
            )}
          </CardContent>
        </Card>
      </div>
    </EnterprisePage>
  );
}
