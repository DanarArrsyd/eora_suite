import * as React from 'react';
import Link from 'next/link';
import { z } from 'zod';
import { DomainStatusBadge, EoraForm, FormTextareaField } from '@eora/features/patterns';
import { Button, Card, CardContent, CardHeader, CardTitle, InlineAlert, Modal, ModalBody, ModalContent, text, useText } from '@eora/ui';
import { useSelfApproval } from '@/modules/admin/self-approval';
import { ApprovalNotice, type ApprovalKind } from '@/components/approval-notice';
import { actionMessage, formFailure } from '@/modules/admin/errors';
import { formatMoment } from '@/components/format';
import { recordText } from '@/modules/master/text';

/*
 * Shared pieces of the versioned engineering records checked by a second person — routing versions, BOM versions,
 * BOM–routing map revisions (approved, doc 26 §2.4a/§2.5) and conversion data (validated, then retired by hand, D-080;
 * EoraApprovalPanel in the component standards). One implementation, so the pages say and do the same thing.
 */

export type LifecycleStatus = 'DRAFT' | 'SUBMITTED' | 'REJECTED' | 'APPROVED' | 'SUPERSEDED' | 'VALIDATED' | 'RETIRED';
export type LifecycleAction = 'submit' | 'withdraw' | 'reopen' | 'approve';
/** Approved records (routing, BOM, map) or validated ones (net weight, conversion profile). */
export type CheckVerb = 'approve' | 'validate';
const DONE: LifecycleStatus[] = ['APPROVED', 'SUPERSEDED', 'VALIDATED', 'RETIRED'];
export type Can = { view: boolean; create: boolean; submit: boolean; approve: boolean };

export const dayRange = (from: string, to: string | null) => (to ? text(recordText).dayRange(from, to) : text(recordText).fromDay(from));
/** A moment in the viewer's time, "19 Nov 2026, 09:57" (shared formatter, UI/UX audit U-8). */
export const when = (iso: string | null) => formatMoment(iso);

/** Today's date (YYYY-MM-DD) in the workspace time zone (D-044). */
export function todayIn(timeZone: string): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
}

/** A stale ETag means someone else saved first: say so instead of overwriting. */
export function conflictMessage(error: unknown, fallback: string): string {
  const status = (error as { status?: number } | null)?.status;
  if (status === 412) return text(recordText).changedByOther;
  return actionMessage(error, fallback);
}

export function conflictFailure(error: unknown, fallback: string) {
  const status = (error as { status?: number } | null)?.status;
  if (status === 412) return { ok: false as const, message: conflictMessage(error, fallback) };
  return formFailure(error, fallback);
}

/**
 * Maker → checker: the steps of one record and the actions the user's roles allow in its state. Whether the user
 * prepared or edited it is decided by the server (403 SOD_VIOLATION); the panel says so up front.
 */
export function ApprovalPanel({
  label,
  record,
  can,
  missing = [],
  approvedNote,
  act,
  reject,
  onDone,
  verb = 'approve',
  retire,
  rejectNote,
  approval,
}: {
  /** e.g. "Version 2", "Map revision 1" — used in buttons' results and the reject dialog. */
  label: string;
  record: { status: LifecycleStatus; preparedByName: string | null; approvedByName: string | null; approvedAt: string | null };
  can: Can;
  /** What a Draft still lacks before it can be submitted, e.g. "the standard yield". */
  missing?: string[];
  /** Shown once approved, e.g. "Use New version to change the routing." */
  approvedNote: string;
  /** `approve` sends the `approve` action; `validate` names it Validate (the caller maps it to its validate endpoint). */
  act: (action: LifecycleAction) => Promise<unknown>;
  reject: (reason: string) => Promise<unknown>;
  onDone: (message: string) => void;
  verb?: CheckVerb;
  /** Manual stop of a validated record (D-080): what retiring does to this one, and the call. */
  retire?: { effect: string; run: () => Promise<unknown> };
  /** What happens after a rejection, shown in the reject dialog. */
  rejectNote?: string;
  /** The record as the approvals API names it: while submitted, the panel names who decides it (D-129). */
  approval?: { kind: ApprovalKind; id: string };
}) {
  const tx = useText(recordText);
  const [error, setError] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState<LifecycleAction | 'retire' | 'both' | null>(null);
  // D-167: the Supervisor in single-operator mode decides their own work, in one step (S-3)
  const own = useSelfApproval();
  const [rejecting, setRejecting] = React.useState(false);
  const [retiring, setRetiring] = React.useState(false);
  const { status } = record;
  const words = tx.words[verb];

  const run = async (action: LifecycleAction | 'retire', done: string) => {
    setError(null);
    setBusy(action);
    try {
      await (action === 'retire' ? retire!.run() : act(action));
      onDone(done);
    } catch (e) {
      setError(actionMessage(e, tx.nothingChanged));
    } finally {
      setBusy(null);
    }
  };

  const submittedStep = status === 'DRAFT' ? tx.notYet : status === 'REJECTED' ? tx.rejected : tx.done;
  const approvedStep = DONE.includes(status)
    ? `${record.approvedByName ?? words.step}, ${when(record.approvedAt)}`
    : status === 'SUBMITTED'
      ? own
        ? tx.waitingForApproval
        : tx.waitingForSecond
      : tx.notYet;
  const noun = label.split(' ')[0]?.toLowerCase() ?? 'record';

  // submit, then approve: when the approval fails the record stays submitted and the panel says why
  const both = async () => {
    setError(null);
    setBusy('both');
    try {
      await act('submit');
    } catch (e) {
      setError(actionMessage(e, tx.nothingChanged));
      setBusy(null);
      return;
    }
    try {
      await act('approve');
      onDone(words.submittedToo(label));
    } catch (e) {
      onDone(tx.submittedForApproval(label));
      setError(words.submittedOnly(actionMessage(e, tx.tryAgainLater)));
    } finally {
      setBusy(null);
    }
  };

  return (
    <Card>
      <CardHeader>
        <CardTitle>{tx.approval}</CardTitle>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        <ol className="m-0 flex list-none flex-col gap-2.5 p-0 text-[13.5px]">
          <li>
            <span className="text-ink-2">{tx.prepared}</span>
            <span className="block text-ink">{record.preparedByName ?? '—'}</span>
          </li>
          <li>
            <span className="text-ink-2">{tx.submitted}</span>
            <span className="block text-ink">{submittedStep}</span>
          </li>
          <li>
            <span className="text-ink-2">{words.step}</span>
            <span className="block text-ink">{approvedStep}</span>
          </li>
        </ol>
        <p className="m-0 text-[12.5px] text-ink-2">{own ? words.ownWork(noun) : words.bySomeoneElse(noun)}</p>
        {approval ? <ApprovalNotice kind={approval.kind} id={approval.id} waiting={status === 'SUBMITTED'} /> : null}
        {error ? (
          <InlineAlert tone="danger" title={tx.notDone}>
            {error}
          </InlineAlert>
        ) : null}
        <div className="flex flex-col gap-2">
          {status === 'DRAFT' && can.submit ? (
            <>
              {missing.length ? <p className="m-0 text-[13px] text-ink-2">{tx.addFirst(missing.join(` ${tx.and} `))}</p> : null}
              {own && can.approve ? (
                <Button variant="primary" disabled={!!busy} onClick={() => void both()}>
                  {busy === 'both' ? tx.working : words.submitAnd}
                </Button>
              ) : null}
              <Button
                variant={own && can.approve ? 'secondary' : 'primary'}
                disabled={!!busy}
                onClick={() => void run('submit', tx.submittedForApproval(label))}
              >
                {busy === 'submit' ? tx.submitting : tx.submitForApproval}
              </Button>
            </>
          ) : null}
          {status === 'SUBMITTED' && can.approve ? (
            <>
              {/* a vertical stack: the main action first, the destructive one below it (D-154 U-7, U-8) */}
              <Button variant="primary" disabled={!!busy} onClick={() => void run('approve', words.did(label))}>
                {busy === 'approve' ? words.busy : words.button}
              </Button>
              <Button variant="danger-outline" disabled={!!busy} onClick={() => setRejecting(true)}>
                {tx.reject}
              </Button>
            </>
          ) : null}
          {status === 'SUBMITTED' && can.submit ? (
            <Button disabled={!!busy} onClick={() => void run('withdraw', tx.withdrawn(label))}>
              {busy === 'withdraw' ? tx.withdrawing : tx.withdraw}
            </Button>
          ) : null}
          {status === 'REJECTED' && can.submit ? (
            <Button disabled={!!busy} onClick={() => void run('reopen', tx.reopened(label))}>
              {busy === 'reopen' ? tx.reopening : tx.reopen}
            </Button>
          ) : null}
          {DONE.includes(status) ? <p className="m-0 text-[13px] text-ink-2">{approvedNote}</p> : null}
          {status === 'VALIDATED' && can.create && retire ? (
            <Button disabled={!!busy} onClick={() => setRetiring(true)}>
              {tx.retire}
            </Button>
          ) : null}
        </div>
      </CardContent>
      {retire ? (
        <Modal open={retiring} onOpenChange={setRetiring}>
          <ModalContent title={tx.retireIt(label.toLowerCase())} description={retire.effect} closeLabel={tx.close}>
            <ModalBody>
              <div className="flex flex-wrap justify-end gap-2">
                <Button onClick={() => setRetiring(false)}>{tx.cancel}</Button>
                <Button
                  variant="primary"
                  disabled={!!busy}
                  onClick={() => {
                    setRetiring(false);
                    void run('retire', tx.retired(label));
                  }}
                >
                  {tx.retireIt(noun)}
                </Button>
              </div>
            </ModalBody>
          </ModalContent>
        </Modal>
      ) : null}
      <Modal open={rejecting} onOpenChange={setRejecting}>
        <ModalContent title={tx.rejectIt(label.toLowerCase())} description={rejectNote ?? tx.rejectNote} closeLabel={tx.close}>
          <ModalBody>
            <EoraForm
              label={tx.rejectIt(label.toLowerCase())}
              schema={z.object({ reason: z.string().trim().min(3, tx.sayWhat).max(500, tx.atMost500) })}
              defaultValues={{ reason: '' }}
              submitLabel={tx.rejectIt(noun)}
              secondary={
                <Button type="button" onClick={() => setRejecting(false)}>
                  {tx.cancel}
                </Button>
              }
              onSubmit={async (v) => {
                try {
                  await reject(v.reason);
                  setRejecting(false);
                  onDone(tx.wasRejected(label));
                  return { ok: true };
                } catch (e) {
                  return formFailure(e, tx.notRejected);
                }
              }}
            >
              <FormTextareaField name="reason" label={tx.reason} required rows={3} maxLength={500} />
            </EoraForm>
          </ModalBody>
        </ModalContent>
      </Modal>
    </Card>
  );
}

export type StripItem = { id: string; label: string; status: LifecycleStatus; detail: string; inUse?: boolean };

/** Version or revision switcher under the page header: newest first; the one in use today is marked. */
export function VersionStrip({
  items,
  selectedId,
  hrefFor,
  label,
}: {
  items: StripItem[];
  selectedId: string | null;
  hrefFor: (id: string) => string;
  label?: string;
}) {
  const tx = useText(recordText);
  if (items.length === 0) return null;
  return (
    <nav aria-label={label ?? tx.versions} className="mb-5 flex gap-2 overflow-x-auto pb-1">
      {items.map((v) => (
        <Link
          key={v.id}
          href={hrefFor(v.id)}
          replace
          aria-current={v.id === selectedId ? 'page' : undefined}
          className="flex shrink-0 flex-col gap-0.5 rounded-md border border-line bg-surface px-3 py-2 text-[13.5px] text-ink no-underline hover:bg-hover focus-visible:outline-2 focus-visible:outline-ring aria-[current=page]:border-accent aria-[current=page]:ring-1 aria-[current=page]:ring-accent max-md:min-h-11"
        >
          <span className="flex items-center gap-2 font-medium whitespace-nowrap">
            {v.label} <DomainStatusBadge domain="version" status={v.status} />
            {v.inUse ? <span className="text-[12px] font-normal text-ink-2">{tx.inUse}</span> : null}
          </span>
          <span className="text-[12.5px] whitespace-nowrap text-ink-2">{v.detail}</span>
        </Link>
      ))}
    </nav>
  );
}
