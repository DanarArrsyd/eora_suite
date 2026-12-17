'use client';

import * as React from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { api, call, failureMessage, useMe } from '@eora/features/auth';
import type { ListQuery } from '@eora/features/data';
import { Button, Field, InlineAlert, Modal, ModalBody, ModalContent, Textarea } from '@eora/ui';
import { useSelfApproval } from '@/modules/admin/self-approval';
import { queryString } from './source';
import type { BulkActionConfig, BulkConfig } from './types';

/*
 * A18 (doc 55 D-166): act on many rows of a list at once. The rows are always resolved by the server when the action is
 * chosen — the ticked rows of this page, or every row the list's filters match (at most 500) — as ids with their
 * versions (M-1, M-3). Rows whose status the action does not apply to are left out and counted. The server runs each row
 * as the single action, so the result says per row what was done and why not (M-4); failed rows of this page stay ticked.
 */

type Target = { id: string; version: number; status: string; rowId: string; label: string };
type RowResult = { id: string; ok: boolean; status?: string; code?: string; message?: string };
/** Failures grouped by their reason: one line per reason, with how many and which rows. */
type Reason = { message: string; labels: string[] };
type Outcome = { action: BulkActionConfig; done: number; failed: number; skipped: number; reasons: Reason[]; failedRows: string[] };

export function MasterBulkBar({
  config,
  singular,
  resource,
  query,
  total,
  selectedIds,
  pageIds,
  labelOf,
  onSelect,
}: {
  config: BulkConfig;
  /** One row's name, e.g. "BOM" (the list's singular). */
  singular: string;
  resource: string;
  /** The list as the screen asks for it (filters, search, sort): "select all" resolves exactly these rows. */
  query: Pick<ListQuery, 'filters' | 'search' | 'sort'>;
  total: number;
  selectedIds: string[];
  pageIds: string[];
  /** The row's name in the result, when it is on this page. */
  labelOf: (id: string) => string | undefined;
  onSelect: (ids: string[]) => void;
}) {
  const me = useMe();
  const own = useSelfApproval();
  const client = useQueryClient();
  const permissions = me.data?.permissions ?? [];
  const actions = config.actions.filter((a) => permissions.includes(a.permission) && (!a.selfApproval || own));
  // "every matching row" holds while the whole page stays ticked; unticking a row leaves it
  // "every matching row" holds for the list and the ticks it was chosen with; any other change of either leaves it
  const [allChosen, setAllChosen] = React.useState<string | null>(null);
  const [asking, setAsking] = React.useState<{ action: BulkActionConfig; targets: Target[]; skipped: number } | null>(null);
  const [reason, setReason] = React.useState('');
  const [busy, setBusy] = React.useState(false);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [outcome, setOutcome] = React.useState<Outcome | null>(null);
  const target = config.resource ?? resource;
  const pageAll = pageIds.length > 0 && pageIds.every((id) => selectedIds.includes(id));
  const keyOf = (ids: readonly string[]) => `${JSON.stringify(query)}|${[...ids].sort().join(',')}`;
  const currentKey = keyOf(selectedIds);
  if (allChosen !== null && allChosen !== currentKey) setAllChosen(null);
  const all = allChosen === currentKey && pageAll;
  const setAll = (on: boolean) => setAllChosen(on ? keyOf(pageIds) : null);
  const count = all ? Math.min(total, 500) : selectedIds.length;

  if (!actions.length) return null;
  const noun = (n: number) => (n === 1 ? singular : config.noun);

  const resolve = async (): Promise<Target[]> => {
    const filters = all ? query.filters : { ...query.filters, id: selectedIds };
    const qs = queryString({ filters, search: all ? query.search : '', sort: query.sort, page: 1, pageSize: 500 });
    const answer = (await call(() =>
      api.GET('/bulk/{resource}/selection', { params: { path: { resource: target } }, querySerializer: () => qs }),
    )) as unknown as { data: Target[] };
    return answer.data;
  };

  const choose = async (action: BulkActionConfig) => {
    setProblem(null);
    setOutcome(null);
    setBusy(true);
    try {
      const rows = await resolve();
      const targets = rows.filter((r) => action.statuses.includes(r.status));
      if (!targets.length) {
        setProblem(`${action.label}: none of the selected ${config.noun} is in a status it applies to.`);
      } else {
        setReason('');
        // left out: rows of another status, and rows with nothing to act on (a routing without a version waiting)
        setAsking({ action, targets, skipped: Math.max(0, count - targets.length) });
      }
    } catch (e) {
      setProblem(failureMessage(e, 'The selection could not be read. Try again.'));
    }
    setBusy(false);
  };

  const run = async () => {
    if (!asking) return;
    if (asking.action.reason && reason.trim().length < 3) {
      setProblem('Give the reason in at least 3 characters.');
      return;
    }
    setProblem(null);
    setBusy(true);
    try {
      const answer = (await call(() =>
        api.POST('/bulk/{resource}/actions/{action}', {
          params: { path: { resource: target, action: asking.action.action } },
          headers: { 'Idempotency-Key': `bulk-${crypto.randomUUID()}` },
          body: { rows: asking.targets.map(({ id, version }) => ({ id, version })), ...(asking.action.reason ? { reason: reason.trim() } : {}) },
        }),
      )) as unknown as { data: { done: number; failed: number; results: RowResult[] } };
      const byId = new Map(asking.targets.map((t) => [t.id, t]));
      const failed = answer.data.results.filter((r) => !r.ok);
      const reasons = new Map<string, string[]>();
      for (const r of failed) {
        const t = byId.get(r.id);
        const message = r.message ?? 'Not done.';
        reasons.set(message, [...(reasons.get(message) ?? []), t?.label ?? (t ? labelOf(t.rowId) : undefined) ?? r.id]);
      }
      const failedRows = failed.map((r) => byId.get(r.id)?.rowId ?? r.id);
      setOutcome({
        action: asking.action,
        done: answer.data.done,
        failed: answer.data.failed,
        skipped: asking.skipped,
        reasons: [...reasons].map(([message, labels]) => ({ message, labels })),
        failedRows,
      });
      setAsking(null);
      setAll(false);
      // M-4: the rows that failed stay ticked to fix them; the rest are done
      onSelect(failedRows.filter((id) => pageIds.includes(id)));
      void client.invalidateQueries({ queryKey: ['master'] });
    } catch (e) {
      setProblem(failureMessage(e, 'Nothing was changed. Try again.'));
    }
    setBusy(false);
  };

  return (
    <>
      {/* one live region that stays mounted, so the first tick is announced too */}
      <span className="sr-only" aria-live="polite">
        {selectedIds.length ? (all ? `All ${count} matching ${noun(count)} selected` : `${count} ${count === 1 ? 'row' : 'rows'} selected on this page`) : ''}
      </span>
      {/* always shown, so ticking a row never moves the table and Select all is in sight */}
      {!selectedIds.length ? (
        <div className="flex flex-wrap items-center gap-2 border-b border-line px-5 py-2 text-[13px] text-ink-2 max-md:px-4">
          <span>Tick rows to act on several {config.noun} at once.</span>
          {total > 0 ? (
            <Button
              size="sm"
              variant="link"
              onClick={() => {
                onSelect(pageIds);
                setAll(true);
              }}
            >
              Select all {Math.min(total, 500)} {noun(Math.min(total, 500))}
            </Button>
          ) : null}
        </div>
      ) : (
        <div
          role="region"
          aria-label="Bulk actions"
          className="flex flex-wrap items-center gap-2 border-b border-line bg-accent-subtle px-5 py-2 text-[13px] font-medium text-accent max-md:px-4"
        >
          <span aria-hidden="true">
            {all ? `All ${count} matching ${noun(count)} selected` : `${count} ${count === 1 ? 'row' : 'rows'} selected on this page`}
          </span>
          {!all && total > selectedIds.length ? (
            <Button
              size="sm"
              variant="link"
              onClick={() => {
                // every matching row: tick this page too, so the table shows it
                onSelect(pageIds);
                setAll(true);
              }}
            >
              Select all {Math.min(total, 500)} matching
            </Button>
          ) : null}
          {total > 500 && all ? <span className="text-ink-2">(the first 500 — run again for the rest)</span> : null}
          <span className="mx-1 h-4 w-px bg-line" aria-hidden="true" />
          {actions.map((a) => (
            <Button key={a.action} size="sm" variant={a.danger ? 'danger-outline' : 'secondary'} disabled={busy} onClick={() => void choose(a)}>
              {a.label}
            </Button>
          ))}
          <Button
            size="sm"
            variant="link"
            className="ml-auto"
            onClick={() => {
              setAll(false);
              onSelect([]);
            }}
          >
            Clear selection
          </Button>
        </div>
      )}
      {problem && !asking ? (
        <InlineAlert tone="danger" title="Nothing was changed" className="mx-5 my-3 max-md:mx-4">
          {problem}
        </InlineAlert>
      ) : null}
      {outcome ? (
        <InlineAlert
          tone={outcome.failed ? 'warning' : 'success'}
          title={`${outcome.action.label}: ${outcome.done} done${outcome.failed ? `, ${outcome.failed} not done` : ''}${outcome.skipped ? `, ${outcome.skipped} left out (not applicable)` : ''}`}
          className="mx-5 my-3 max-md:mx-4"
          action={
            <Button size="sm" onClick={() => setOutcome(null)}>
              Dismiss
            </Button>
          }
        >
          {outcome.reasons.length ? (
            <ul className="m-0 mt-1 flex list-none flex-col gap-2 p-0">
              {outcome.reasons.map((r) => (
                <li key={r.message}>
                  <span className="font-medium text-ink">
                    {r.labels.length} not done: {r.message}
                  </span>
                  <span className="block text-ink-2">
                    {r.labels.slice(0, 12).join(', ')}
                    {r.labels.length > 12 ? ` and ${r.labels.length - 12} more` : ''}
                  </span>
                </li>
              ))}
            </ul>
          ) : null}
        </InlineAlert>
      ) : null}
      <Modal open={asking !== null} onOpenChange={(o) => (o ? undefined : setAsking(null))}>
        <ModalContent title={asking ? `${asking.action.label}: ${asking.targets.length} ${noun(asking.targets.length)}?` : ''} className="max-w-md">
          <ModalBody>
            {asking ? (
              <div className="flex flex-col gap-3 text-[13.5px]">
                <p className="m-0 text-ink">
                  Each row is checked and done on its own, like doing it one by one. Rows that fail are listed afterwards; the others are not held back.
                </p>
                {asking.skipped ? (
                  <p className="m-0 text-ink-2">
                    {asking.skipped} selected {asking.skipped === 1 ? 'row is' : 'rows are'} left out: the action does not apply to them (another status, or
                    nothing waiting).
                  </p>
                ) : null}
                {asking.action.reason ? (
                  <Field label="Reason" required hint="One reason for every row; the preparers see it.">
                    {(control) => <Textarea {...control} rows={3} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />}
                  </Field>
                ) : null}
                {problem ? (
                  <InlineAlert tone="danger" title="Not sent">
                    {problem}
                  </InlineAlert>
                ) : null}
                <div className="flex justify-end gap-2">
                  <Button disabled={busy} onClick={() => setAsking(null)}>
                    Cancel
                  </Button>
                  <Button variant={asking.action.danger ? 'destructive' : 'primary'} disabled={busy} onClick={() => void run()}>
                    {busy ? 'Working…' : `${asking.action.label} ${asking.targets.length}`}
                  </Button>
                </div>
              </div>
            ) : null}
          </ModalBody>
        </ModalContent>
      </Modal>
    </>
  );
}
