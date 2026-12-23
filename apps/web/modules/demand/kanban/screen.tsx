'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ChevronLeft, ChevronRight, ClipboardPaste, Plus, Search } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { useMediaQuery } from '@eora/features/data';
import { guardedNavigate } from '@eora/features/navigation';
import { ConfirmDialog, EnterprisePage, useFeedback } from '@eora/features/patterns';
import {
  Button,
  Card,
  EmptyState,
  ErrorState,
  IconButton,
  InlineAlert,
  Input,
  LoadingState,
  PermissionDeniedState,
  Select,
  todayIn,
  useLocale,
  useText,
} from '@eora/ui';
import { formatDay, formatNumber } from '@/components/format';
import { queryOptions } from '@/modules/master/source';
import { useUnsavedGuard } from '@/modules/master/unsaved-guard';
import { demandText } from '../text';
import { AddPartDialog, PasteDialog, type PastedChange } from './dialogs';
import {
  adopt,
  daysIn,
  keepMine,
  matchesSearch,
  overtaken,
  planSave,
  serverErrors,
  shiftMonth,
  toRow,
  withCell,
  type CellErrors,
  type Edits,
  type Kanban,
  type Row,
} from './model';
import { KanbanCards, KanbanTable } from './table';

/*
 * A21 PR-3 (D-171, doc 57 §4): Demand → Kanban. The delivery schedule lines of the confirmed sales orders as a table of part
 * and day. Delivery types or pastes the customer's kanban; everyone else who plans from it reads it. Unsaved cells are saved
 * together or not at all.
 */

const BASE = '/demand/kanban';
const PAGE = 50;
const MONTH = /^\d{4}-(0[1-9]|1[0-2])$/;

export function KanbanScreen() {
  const tx = useText(demandText);
  const params = useSearchParams();
  const me = useMe();
  if (me.isPending) return <LoadingState title={tx.loadingKanban} />;
  if (!me.data?.permissions.includes('demand.sales_order.view')) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.kanbanDenied} description={tx.deniedNote} />
      </div>
    );
  }
  const today = todayIn(me.data.tenants.find((t) => t.id === me.data?.activeTenantId)?.timezone ?? 'Asia/Jakarta');
  const asked = params?.get('month') ?? '';
  const month = MONTH.test(asked) ? asked : today.slice(0, 7);
  const customer = params?.get('customer') ?? '';
  const plant = me.data.activePlantId || me.data.plants[0]?.id || '';
  // another month, customer or plant is another table: its unsaved cells never carry over (the guard has asked before)
  return <KanbanPage key={`${plant}|${month}|${customer}`} plant={plant} month={month} customer={customer} search={params?.get('q') ?? ''} />;
}

function KanbanPage({ plant, month, customer, search }: { plant: string; month: string; customer: string; search: string }) {
  const tx = useText(demandText);
  const locale = useLocale();
  const me = useMe();
  const router = useRouter();
  const client = useQueryClient();
  const notify = useFeedback();
  const phone = useMediaQuery('(max-width: 767px)');
  const permissions = me.data?.permissions ?? [];
  const editable = permissions.includes('demand.sales_order.post') && permissions.includes('demand.sales_order.create');

  const [q, setQ] = React.useState(search);
  const [page, setPage] = React.useState(0);
  const [edits, setEdits] = React.useState<Edits>({});
  const [added, setAdded] = React.useState<Row[]>([]);
  const [errors, setErrors] = React.useState<CellErrors>({});
  const [problem, setProblem] = React.useState<{ title: string; lines: string[]; reload?: boolean } | null>(null);
  const [adding, setAdding] = React.useState(false);
  const [pasting, setPasting] = React.useState<string | null>(null);
  const [asking, setAsking] = React.useState(false);
  const [busy, setBusy] = React.useState(false);
  const [day, setDay] = React.useState('');

  const kanban = useQuery({
    queryKey: ['master', 'demand.kanban', plant, month, customer],
    queryFn: async () =>
      (
        (await call(() =>
          api.GET('/demand/kanban', { params: { query: { plantId: plant, month, ...(customer ? { customerId: customer } : {}) } } }),
        )) as unknown as {
          data: Kanban;
        }
      ).data,
    enabled: !!plant,
    // the table under the user's hands changes only when they ask for it
    refetchOnWindowFocus: false,
    refetchOnReconnect: false,
  });
  const customers = useQuery({
    queryKey: ['master', 'picker', 'customers', 'kanban'],
    queryFn: ({ signal }) => queryOptions('core.customers', (r) => `${String(r.code)} · ${String(r.name)}`, { status: 'ACTIVE' }, signal),
    enabled: permissions.includes('master.part.view'),
    staleTime: 60_000,
  });

  const go = (next: { month?: string; customer?: string }) => {
    const query = new URLSearchParams({ month: next.month ?? month });
    const who = next.customer ?? customer;
    if (who) query.set('customer', who);
    if (q) query.set('q', q);
    guardedNavigate(`${BASE}?${query.toString()}`, (href) => router.push(href));
  };
  const guard = useUnsavedGuard({ active: true, backHref: BASE, onClose: () => undefined });
  const data = kanban.data;
  const today = data?.plantToday ?? '';
  const dates = React.useMemo(() => daysIn(month), [month]);
  const rows = React.useMemo(() => [...added, ...(data?.rows ?? []).map(toRow)], [added, data]);
  // an order line that is gone after a reload takes its unsaved cells with it
  const count = rows.reduce((n, r) => n + Object.keys(edits[r.key] ?? {}).length, 0);
  const behind = React.useMemo(() => overtaken(rows, edits), [rows, edits]);
  const { setDirty } = guard;
  React.useEffect(() => setDirty(count > 0), [count, setDirty]);
  const shown = React.useMemo(() => rows.filter((r) => matchesSearch(r, q)), [rows, q]);
  const pages = Math.max(1, Math.ceil(shown.length / PAGE));
  const at = Math.min(page, pages - 1);
  const visible = shown.slice(at * PAGE, (at + 1) * PAGE);
  const current = day || (dates.includes(today) ? today : dates[0]!);

  const onCell = React.useCallback((row: Row, date: string, text: string) => {
    setEdits((e) => withCell(e, row, date, text));
    setErrors((e) => {
      if (!e[row.key]?.[date]) return e;
      return { ...e, [row.key]: Object.fromEntries(Object.entries(e[row.key]!).filter(([d]) => d !== date)) };
    });
  }, []);
  const onBlock = React.useCallback((text: string) => setPasting(text), []);
  const onRemove = React.useCallback((row: Row) => {
    setAdded((list) => list.filter((r) => r.key !== row.key));
    setEdits((e) => Object.fromEntries(Object.entries(e).filter(([key]) => key !== row.key)));
  }, []);
  const discard = () => {
    setEdits({});
    setAdded([]);
    setErrors({});
    setProblem(null);
  };

  const usePasted = (changes: PastedChange[]) => {
    const fresh = changes.map((c) => c.row).filter((r) => !r.lineId && !rows.some((x) => x.key === r.key));
    setAdded((list) => [...fresh, ...list]);
    setEdits((e) => changes.reduce((next, c) => Object.entries(c.changes).reduce((n, [date, qty]) => withCell(n, c.row, date, qty), next), e));
    setErrors({});
    setProblem(null);
    setPasting(null);
  };

  const plan = () => planSave(rows, edits, tx.fixCells);
  const refuse = (cells: CellErrors, other: string[]) => {
    setErrors(cells);
    const named = rows.flatMap((r) =>
      Object.entries(cells[r.key] ?? {}).map(([date, message]) => `${r.itemName} ${r.customerPartNo}, ${formatDay(date)}: ${message}`),
    );
    setProblem({
      title: named.length ? tx.cellProblems(named.length) : tx.notSaved,
      lines: [...other, ...named.slice(0, 5), ...(named.length > 5 ? ['…'] : [])],
    });
  };
  const ask = () => {
    const p = plan();
    if (Object.keys(p.invalid).length) return refuse(p.invalid, []);
    if (p.needsReason) setAsking(true);
    else void save();
  };
  const save = async (reason?: string) => {
    const p = plan();
    setBusy(true);
    try {
      const { data: done } = await call(() => api.POST('/demand/kanban', { body: { plantId: plant, ...(reason ? { reason } : {}), rows: p.body } }));
      discard();
      notify({
        tone: 'success',
        title: tx.kanbanSaved(done.added, done.revised + done.cancelled),
        ...(done.ordersCreated.length ? { description: tx.ordersOpened(done.ordersCreated.join(', ')) } : {}),
      });
      void client.invalidateQueries({ queryKey: ['master'] });
    } catch (e) {
      if (e instanceof ApiError && e.status === 422) {
        const told = serverErrors(p, e.fieldErrors);
        refuse(told.cells, told.other);
      } else setProblem({ title: tx.notSaved, lines: [failureMessage(e)], reload: e instanceof ApiError && e.status === 409 });
    } finally {
      setBusy(false);
    }
  };

  const monthName = new Intl.DateTimeFormat(locale === 'id' ? 'id-ID' : 'en-GB', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(
    new Date(`${month}-01T00:00:00Z`),
  );
  // the rows of another customer are not in this table, so a chosen customer is the only one to add to
  const dialogs = { customer, customers: (customers.data ?? []).filter((c) => !customer || c.value === customer), rows };
  const marked = behind.reduce<CellErrors>(
    (all, b) => ({ ...all, [b.row.key]: { ...all[b.row.key], [b.date]: tx.nowStored(formatNumber(b.now, '')) } }),
    errors,
  );
  const table = { rows: visible, today, editable, busy, showCustomer: !customer, edits, errors: marked, onCell, onBlock, onRemove };

  return (
    <EnterprisePage
      title={tx.kanban}
      actions={
        editable ? (
          <div className="flex flex-wrap gap-2">
            <Button disabled={!data || busy} onClick={() => setAdding(true)}>
              <Plus aria-hidden="true" className="size-4" />
              {tx.addPart}
            </Button>
            <Button disabled={!data || busy} onClick={() => setPasting('')}>
              <ClipboardPaste aria-hidden="true" className="size-4" />
              {tx.pasteExcel}
            </Button>
            <Button variant="primary" disabled={count === 0 || busy || behind.length > 0} onClick={ask}>
              {tx.save}
            </Button>
          </div>
        ) : null
      }
    >
      {problem ? (
        <InlineAlert
          tone="danger"
          title={problem.title}
          className="mb-4"
          action={
            problem.reload ? (
              <Button
                size="sm"
                onClick={() => {
                  setProblem(null);
                  void kanban.refetch().then(({ data: fresh }) => {
                    if (!fresh) return;
                    const moved = adopt(added, fresh.rows.map(toRow), edits);
                    setAdded(moved.added);
                    setEdits(moved.edits);
                  });
                }}
              >
                {tx.loadAgain}
              </Button>
            ) : undefined
          }
        >
          <ul className="m-0 list-none p-0">
            {problem.lines.map((l) => (
              <li key={l}>{l}</li>
            ))}
          </ul>
        </InlineAlert>
      ) : null}
      {behind.length ? (
        <InlineAlert
          tone="warning"
          title={tx.changedMeanwhile(behind.length)}
          className="mb-4"
          action={
            <Button size="sm" onClick={() => setEdits(keepMine(rows, edits))}>
              {tx.keepMine}
            </Button>
          }
        >
          <div
            tabIndex={0}
            role="region"
            aria-label={tx.changedMeanwhile(behind.length)}
            className="max-h-40 overflow-y-auto focus-visible:outline-2 focus-visible:outline-ring"
          >
            <ul className="m-0 list-none p-0">
              {behind.map((b) => (
                <li key={`${b.row.key}${b.date}`}>
                  {`${b.row.itemName} ${b.row.customerPartNo}, ${formatDay(b.date)}: ${tx.nowStored(formatNumber(b.now, ''))}`}
                </li>
              ))}
            </ul>
          </div>
        </InlineAlert>
      ) : null}
      {data?.truncated ? <InlineAlert tone="warning" title={tx.onlyFirstRows(data.rows.length)} className="mb-4" /> : null}
      <Card className="overflow-hidden">
        <div className="flex flex-wrap items-center gap-3 px-5 py-3 max-md:px-4">
          <div className="relative w-[300px] max-md:w-full">
            <Search aria-hidden="true" className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-ink-2" />
            <Input
              type="search"
              aria-label={tx.searchKanban}
              placeholder={tx.searchKanban}
              className="pl-9"
              value={q}
              onChange={(e) => {
                setQ(e.target.value);
                setPage(0);
              }}
            />
          </div>
          {customers.data ? (
            <Select
              aria-label={tx.customer}
              className="w-[220px] max-md:w-full"
              value={customer}
              onValueChange={(v) => go({ customer: v })}
              placeholder={tx.allCustomers}
              emptyLabel={tx.allCustomers}
              options={customers.data}
            />
          ) : null}
          <Stepper label={monthName} previous={tx.previousMonth} next={tx.nextMonth} onStep={(by) => go({ month: shiftMonth(month, by) })} />
          {count ? (
            <div className="ml-auto flex items-center gap-2 text-[13px] max-md:ml-0">
              <span role="status">{tx.changedDays(count)}</span>
              <Button size="sm" disabled={busy} onClick={discard}>
                {tx.discardChanges}
              </Button>
            </div>
          ) : null}
        </div>
        {kanban.isPending ? (
          <LoadingState title={tx.loadingKanban} />
        ) : !data ? (
          <ErrorState
            title={tx.kanbanNotLoaded}
            description={failureMessage(kanban.error)}
            action={
              <Button size="sm" onClick={() => void kanban.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        ) : visible.length === 0 ? (
          <EmptyState
            title={rows.length ? tx.noKanbanFound : tx.noKanban}
            action={
              !rows.length && editable ? (
                <Button size="sm" onClick={() => setPasting('')}>
                  {tx.pasteExcel}
                </Button>
              ) : undefined
            }
          />
        ) : phone ? (
          <>
            <div className="border-t border-line px-4 py-2">
              <Stepper
                label={current === today ? `${formatDay(current)} (${tx.todayMark})` : formatDay(current)}
                previous={tx.previousDay}
                next={tx.nextDay}
                disabled={[current === dates[0], current === dates[dates.length - 1]]}
                onStep={(by) => setDay(dates[dates.indexOf(current) + by] ?? current)}
              />
            </div>
            <KanbanCards {...table} date={current} />
          </>
        ) : (
          <KanbanTable {...table} dates={dates} />
        )}
        {pages > 1 ? (
          <nav aria-label={tx.page} className="flex items-center justify-end gap-2 border-t border-line px-5 py-2 text-[13px] max-md:px-4">
            <span className="tabular-nums">{tx.rowsOf(at * PAGE + 1, at * PAGE + visible.length, shown.length)}</span>
            <IconButton aria-label={tx.previousPage} disabled={at === 0} onClick={() => setPage(at - 1)}>
              <ChevronLeft aria-hidden="true" />
            </IconButton>
            <IconButton aria-label={tx.nextPage} disabled={at === pages - 1} onClick={() => setPage(at + 1)}>
              <ChevronRight aria-hidden="true" />
            </IconButton>
          </nav>
        ) : null}
      </Card>
      <AddPartDialog
        {...dialogs}
        open={adding}
        onOpenChange={setAdding}
        onAdd={(row) => {
          setAdded((list) => [row, ...list]);
          setQ('');
          setPage(0);
          setAdding(false);
        }}
      />
      <PasteDialog
        {...dialogs}
        month={month}
        today={today}
        initial={pasting ?? ''}
        open={pasting !== null}
        onOpenChange={(open) => (open ? undefined : setPasting(null))}
        onUse={usePasted}
      />
      <ConfirmDialog
        open={asking}
        onOpenChange={setAsking}
        title={tx.askKanbanReason(count)}
        description={tx.askKanbanReasonNote}
        confirmLabel={tx.save}
        reason={{ label: tx.reason, minLength: 3 }}
        onConfirm={save}
      />
      {guard.dialog}
    </EnterprisePage>
  );
}

function Stepper({
  label,
  previous,
  next,
  disabled = [false, false],
  onStep,
}: {
  label: string;
  previous: string;
  next: string;
  disabled?: [boolean, boolean];
  onStep: (by: -1 | 1) => void;
}) {
  return (
    <div className="flex items-center gap-1 max-md:justify-between">
      <IconButton aria-label={previous} disabled={disabled[0]} onClick={() => onStep(-1)} className="max-md:size-11">
        <ChevronLeft aria-hidden="true" />
      </IconButton>
      <span aria-live="polite" className="min-w-32 text-center text-[13.5px] font-semibold">
        {label}
      </span>
      <IconButton aria-label={next} disabled={disabled[1]} onClick={() => onStep(1)} className="max-md:size-11">
        <ChevronRight aria-hidden="true" />
      </IconButton>
    </div>
  );
}
