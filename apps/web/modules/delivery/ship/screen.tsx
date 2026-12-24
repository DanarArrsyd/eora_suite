'use client';

import * as React from 'react';
import Link from 'next/link';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ChevronDown, Truck } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { useMediaQuery } from '@eora/features/data';
import { ConfirmDialog, EnterprisePage } from '@eora/features/patterns';
import {
  Badge,
  Button,
  buttonVariants,
  Card,
  cn,
  DatePicker,
  EmptyState,
  ErrorState,
  Field,
  InlineAlert,
  Input,
  LoadingState,
  PermissionDeniedState,
  Select,
  todayIn,
  type IsoDate,
  useText,
} from '@eora/ui';
import { formatDay, formatNumber, formatQty } from '@/components/format';
import { deliveryText } from '../text';
import { hand, leaving, plain, problemOf, scaled, totalOf, type ByHand, type Due, type DueLine, type LineProblem, type Take, type Wanted } from './lots';

/*
 * A21 PR-4 (D-171, doc 57 §5): Delivery → Ship. What a customer is owed up to a day, proposed from the oldest FG; the user
 * corrects what really goes on the truck and ships once. Allocation, pick and shipment are posted together by the server.
 */

const BASE = '/delivery/ship';

/** One delivery in words: a part has a line per day on the same PO, so the day belongs to its name. */
const nameOf = (l: DueLine) => `${l.itemName} ${l.customerPoNo}, ${formatDay(l.requirementDate)}`;

export function ShipScreen() {
  const tx = useText(deliveryText);
  const params = useSearchParams();
  const router = useRouter();
  const me = useMe();
  const asked = params?.get('date') ?? '';
  const today = todayIn(me.data?.tenants.find((t) => t.id === me.data?.activeTenantId)?.timezone ?? 'Asia/Jakarta');
  const date = /^\d{4}-\d{2}-\d{2}$/.test(asked) ? asked : today;
  const chosen = params?.get('customer') ?? '';
  const plant = me.data?.activePlantId || me.data?.plants[0]?.id || '';
  const canView = me.data?.permissions.includes('delivery.shipment.view') ?? false;

  const due = useQuery({
    queryKey: ['master', 'delivery.due', plant, date, chosen],
    queryFn: async () =>
      (
        (await call(() => api.GET('/delivery/due', { params: { query: { plantId: plant, date, ...(chosen ? { customerId: chosen } : {}) } } }))) as unknown as {
          data: Due;
        }
      ).data,
    enabled: canView && !!plant,
    refetchOnWindowFocus: false,
    refetchOnReconnect: false,
    placeholderData: (previous, query) => (query?.queryKey[3] === date && query?.queryKey[2] === plant ? previous : undefined),
  });
  const go = React.useCallback(
    (next: { date?: string; customer?: string }) => {
      const query = new URLSearchParams({ date: next.date ?? date });
      const who = next.customer ?? (next.date ? '' : chosen);
      if (who) query.set('customer', who);
      router.replace(`${BASE}?${query.toString()}`);
    },
    [router, date, chosen],
  );
  // the only customer of the day needs no choosing
  const only = due.data?.customers.length === 1 ? due.data.customers[0]!.id : '';
  React.useEffect(() => {
    if (!chosen && only) go({ customer: only });
  }, [chosen, only, go]);
  const [shipped, setShipped] = React.useState<string | null>(null);
  // kept here: when the shipment did post, its customer may be gone from the list, and the form with it
  const [unsure, setUnsure] = React.useState(false);

  if (me.isPending) return <LoadingState title={tx.loading} />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.shipScreenDenied} description={tx.askDeliveryRole} />
      </div>
    );
  }
  const customer = due.data?.customers.find((c) => c.id === chosen);

  return (
    <EnterprisePage title={tx.shipTitle}>
      {shipped ? (
        <InlineAlert
          tone="success"
          title={tx.wasShipped(shipped)}
          className="mb-4"
          action={
            <span className="flex gap-2">
              <Link href={`/delivery/shipments?q=${encodeURIComponent(shipped)}`} className={buttonVariants({ size: 'sm' })}>
                {tx.openShipment}
              </Link>
              <Button size="sm" onClick={() => setShipped(null)}>
                {tx.dismiss}
              </Button>
            </span>
          }
        />
      ) : null}
      {unsure ? (
        <InlineAlert
          tone="warning"
          title={tx.maybeShipped}
          className="mb-4"
          action={
            <Link href="/delivery/shipments" className={buttonVariants({ size: 'sm' })}>
              {tx.shipments}
            </Link>
          }
        />
      ) : null}
      <Card className="mb-4 grid grid-cols-[220px_minmax(0,420px)] gap-4 p-5 max-md:grid-cols-1 max-md:p-4">
        <div className="flex flex-col gap-1.5">
          <span aria-hidden="true" className="text-[13px] font-medium text-ink">
            {tx.dueUpTo}
          </span>
          <DatePicker
            label={tx.dueUpTo}
            value={date as IsoDate}
            today={(due.data?.plantToday ?? today) as IsoDate}
            clearable={false}
            onChange={(v) => go({ date: v })}
          />
        </div>
        <Field label={tx.customer}>
          {(control) => (
            <Select
              {...control}
              value={customer ? chosen : ''}
              onValueChange={(v) => go({ customer: v })}
              disabled={!due.data?.customers.length}
              placeholder={due.isPending ? tx.loadingDots : tx.chooseWho}
              options={(due.data?.customers ?? []).map((c) => ({ value: c.id, label: tx.customerDue(c.code, c.name, c.lines, c.lateLines) }))}
            />
          )}
        </Field>
      </Card>
      {due.isPending || due.isPlaceholderData ? (
        <Card>
          <LoadingState title={tx.loadingDue} />
        </Card>
      ) : !due.data ? (
        <Card>
          <ErrorState
            title={tx.dueNotLoaded}
            description={failureMessage(due.error)}
            action={
              <Button size="sm" onClick={() => void due.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        </Card>
      ) : !due.data.customers.length || !customer ? (
        <Card>
          <EmptyState title={due.data.customers.length ? tx.chooseWho : tx.nobodyDue} />
        </Card>
      ) : (
        <DueForm
          key={`${plant}|${date}|${chosen}`}
          due={due.data}
          plant={plant}
          customer={{ id: customer.id, code: customer.code }}
          canShip={me.data?.permissions.includes('delivery.shipment.post') ?? false}
          onShipped={(doc) => {
            setShipped(doc);
            setUnsure(false);
          }}
          onUnsure={setUnsure}
          onReload={() => void due.refetch()}
        />
      )}
    </EnterprisePage>
  );
}

type RowState = { line: DueLine; takes: Take[]; qty: string; problem: LineProblem | null; byHand: boolean; ready: string };

function DueForm({
  due,
  plant,
  customer,
  canShip,
  onShipped,
  onUnsure,
  onReload,
}: {
  due: Due;
  plant: string;
  customer: { id: string; code: string };
  canShip: boolean;
  onShipped: (doc: string) => void;
  /** Whether the last try may have been posted although its answer never came. */
  onUnsure: (unsure: boolean) => void;
  onReload: () => void;
}) {
  const tx = useText(deliveryText);
  const client = useQueryClient();
  const phone = useMediaQuery('(max-width: 767px)');
  const [wanted, setWanted] = React.useState<Wanted>({});
  const [byHand, setByHand] = React.useState<ByHand>({});
  const [open, setOpen] = React.useState<Record<string, boolean>>({});
  const [vehicle, setVehicle] = React.useState('');
  const [driver, setDriver] = React.useState('');
  const [note, setNote] = React.useState('');
  const [problem, setProblem] = React.useState<string[] | null>(null);
  const [asking, setAsking] = React.useState(false);
  // one key per attempt: a retry after a lost answer finds the first one instead of shipping twice (ADR-0014)
  const key = React.useRef(`dir-${crypto.randomUUID()}`);

  const lots = React.useMemo(() => hand(due.lines, due.stock, wanted, byHand), [due, wanted, byHand]);
  const rows: RowState[] = due.lines.map((line) => {
    const takes = lots[line.scheduleLineId]!;
    const chosen = byHand[line.scheduleLineId] !== undefined;
    const total = totalOf(takes, line.uomDecimals);
    return {
      line,
      takes,
      byHand: chosen,
      qty: chosen ? total : (wanted[line.scheduleLineId] ?? (total === '0' ? '' : total)),
      problem: problemOf(line, takes, wanted[line.scheduleLineId], chosen),
      ready: plain(takes.reduce((n, t) => n + scaled(t.there), 0n)),
    };
  });
  const going = rows.filter((r) => leaving(r.takes, r.line.uomDecimals).length > 0);
  const units = [...new Set(going.map((r) => r.line.uomCode))];
  const pieces = units
    .map((u) => formatQty(plain(going.filter((r) => r.line.uomCode === u).reduce((n, r) => n + scaled(totalOf(r.takes, r.line.uomDecimals)), 0n)), u))
    .join(' + ');

  const setQty = (line: DueLine, text: string) => {
    setWanted((w) => ({ ...w, [line.scheduleLineId]: text }));
    setByHand((h) => Object.fromEntries(Object.entries(h).filter(([id]) => id !== line.scheduleLineId)));
  };
  const setLot = (row: RowState, stock: string, text: string) =>
    setByHand((h) => ({ ...h, [row.line.scheduleLineId]: { ...Object.fromEntries(row.takes.map((t) => [t.stockLineId, t.qty])), [stock]: text } }));
  const oldest = (line: DueLine) => {
    setByHand((h) => Object.fromEntries(Object.entries(h).filter(([id]) => id !== line.scheduleLineId)));
    setWanted((w) => Object.fromEntries(Object.entries(w).filter(([id]) => id !== line.scheduleLineId)));
  };

  const ask = () => {
    const why = rows.some((r) => r.problem) ? tx.shipFix : going.length === 0 ? tx.shipOne : null;
    setProblem(why ? [why] : null);
    if (!why) setAsking(true);
  };
  const ship = async () => {
    try {
      const { data } = (await call(() =>
        api.POST('/delivery/direct-shipments', {
          params: { header: { 'Idempotency-Key': key.current } },
          body: {
            plantId: plant,
            customerId: customer.id,
            vehicleNo: vehicle.trim() || null,
            driverName: driver.trim() || null,
            note: note.trim() || null,
            lines: going.map((r) => ({
              scheduleLineId: r.line.scheduleLineId,
              stock: leaving(r.takes, r.line.uomDecimals).map((t) => ({ stockLineId: t.stockLineId, qty: t.qty })),
            })),
          },
        }),
      )) as unknown as { data: { docNo: string } };
      key.current = `dir-${crypto.randomUUID()}`;
      setWanted({});
      setByHand({});
      setVehicle('');
      setDriver('');
      setNote('');
      setProblem(null);
      onShipped(data.docNo);
      void client.invalidateQueries({ queryKey: ['master'] });
    } catch (e) {
      onUnsure(!(e instanceof ApiError) || e.status >= 500);
      if (e instanceof ApiError && e.code === 'IDEMPOTENCY_KEY_REUSED') {
        // the answer of an earlier try was lost and the entries were changed since: that shipment stands
        key.current = `dir-${crypto.randomUUID()}`;
        setProblem([tx.shippedBefore]);
      } else if (e instanceof ApiError && e.status === 422 && Object.keys(e.fieldErrors).length) {
        setProblem(
          Object.entries(e.fieldErrors).map(([field, message]) => {
            const at = /^lines\.(\d+)\./.exec(field);
            const row = at ? going[Number(at[1])] : undefined;
            return row ? `${nameOf(row.line)}: ${message}` : message;
          }),
        );
      } else setProblem([failureMessage(e, tx.couldNotShip)]);
      // someone else may have taken the goods: show what is there now, keep what was entered
      onReload();
    }
    setAsking(false);
  };

  const row = { canShip, setQty, setLot, oldest, open, setOpen, today: due.plantToday };
  return (
    <>
      {problem ? (
        <InlineAlert tone="danger" title={tx.notShipped} className="mb-4">
          <ul className="m-0 list-none p-0">
            {problem.map((p) => (
              <li key={p}>{p}</li>
            ))}
          </ul>
        </InlineAlert>
      ) : null}
      {due.truncated ? <InlineAlert tone="warning" title={tx.onlyFirstDue(due.lines.length)} className="mb-4" /> : null}
      <Card className="overflow-hidden">
        {phone ? (
          <ul aria-label={tx.dueList} className="m-0 flex list-none flex-col gap-3 p-4">
            {rows.map((r) => (
              <DueCard key={r.line.scheduleLineId} row={r} {...row} />
            ))}
          </ul>
        ) : (
          <DueTable rows={rows} {...row} />
        )}
        {canShip ? (
          <div className="grid grid-cols-[180px_220px_minmax(0,1fr)_auto] items-end gap-4 border-t border-line p-5 max-lg:grid-cols-2 max-md:grid-cols-1 max-md:p-4">
            <Field label={tx.vehicleNumber}>
              {(control) => <Input {...control} maxLength={30} autoComplete="off" value={vehicle} onChange={(e) => setVehicle(e.target.value)} />}
            </Field>
            <Field label={tx.driver}>
              {(control) => <Input {...control} maxLength={80} autoComplete="off" value={driver} onChange={(e) => setDriver(e.target.value)} />}
            </Field>
            <Field label={tx.note}>
              {(control) => <Input {...control} maxLength={500} autoComplete="off" value={note} onChange={(e) => setNote(e.target.value)} />}
            </Field>
            <div className="flex items-center justify-end gap-4 max-md:flex-col max-md:items-stretch">
              <span role="status" className="text-[13px] whitespace-nowrap text-ink-2 tabular-nums">
                {going.length ? tx.shipSummary(going.length, pieces) : ''}
              </span>
              <Button variant="primary" onClick={ask} className="max-md:h-11">
                <Truck aria-hidden="true" className="size-4" />
                {tx.ship}
              </Button>
            </div>
          </div>
        ) : null}
      </Card>
      <ConfirmDialog
        open={asking}
        onOpenChange={(v) => (v ? undefined : setAsking(false))}
        title={tx.askShipNow(going.length, customer.code)}
        description={`${pieces}${vehicle.trim() ? tx.onVehicle(vehicle.trim()) : ''}. ${tx.shipNowNote}`}
        confirmLabel={tx.ship}
        onConfirm={ship}
      />
    </>
  );
}

type RowProps = {
  canShip: boolean;
  today: string;
  setQty: (line: DueLine, text: string) => void;
  setLot: (row: RowState, stock: string, text: string) => void;
  oldest: (line: DueLine) => void;
  open: Record<string, boolean>;
  setOpen: React.Dispatch<React.SetStateAction<Record<string, boolean>>>;
};

function QtyInput({ row, setQty, className }: { row: RowState; setQty: RowProps['setQty']; className?: string }) {
  const tx = useText(deliveryText);
  const id = React.useId();
  const { line, problem } = row;
  return (
    <>
      <Input
        aria-label={tx.shipQtyOf(nameOf(line))}
        aria-invalid={problem ? true : undefined}
        aria-describedby={problem ? id : undefined}
        inputMode={line.uomDecimals === 0 ? 'numeric' : 'decimal'}
        autoComplete="off"
        className={cn('text-right tabular-nums', className)}
        value={row.qty}
        onFocus={(e) => e.target.select()}
        onChange={(e) => setQty(line, e.target.value.trim())}
      />
      {problem ? (
        <p id={id} className="m-0 mt-1 text-xs text-stat-err-fg">
          {tx.shipProblems[problem]}
        </p>
      ) : null}
    </>
  );
}

function LotsButton({ row, open, setOpen }: { row: RowState } & Pick<RowProps, 'open' | 'setOpen'>) {
  const tx = useText(deliveryText);
  const id = row.line.scheduleLineId;
  if (!row.takes.length) return <span className="text-stat-warn-fg">{tx.noFgForIt}</span>;
  return (
    <Button
      size="sm"
      className="max-md:h-11"
      aria-expanded={!!open[id]}
      aria-label={tx.lotsOf(nameOf(row.line))}
      onClick={() => setOpen((o) => ({ ...o, [id]: !o[id] }))}
    >
      {tx.lotCount(leaving(row.takes, row.line.uomDecimals).length)}
      <ChevronDown aria-hidden="true" className={cn('size-4 transition-transform', open[id] && 'rotate-180')} />
    </Button>
  );
}

/** Every lot the line may take from, oldest first; typing here replaces the proposal of this line. */
function Lots({ row, canShip, setLot, oldest }: { row: RowState } & Pick<RowProps, 'canShip' | 'setLot' | 'oldest'>) {
  const tx = useText(deliveryText);
  return (
    <div className="flex flex-col gap-2">
      <ul aria-label={tx.lotsOf(nameOf(row.line))} className="m-0 flex list-none flex-col gap-2 p-0">
        {row.takes.map((t) => (
          <li key={t.stockLineId} className="grid grid-cols-[minmax(0,1fr)_120px] items-center gap-3">
            <span className="min-w-0 text-[13px] text-ink-2 tabular-nums">
              {t.gone ? (
                tx.lotGone
              ) : (
                <>
                  <span className="font-mono text-ink">{t.lotNo ?? tx.noLot}</span> · {t.locationCode}
                  {t.staged ? ` (${tx.stagedLot})` : ''} · {tx.lotThere(formatNumber(t.there, ''))}
                </>
              )}
            </span>
            {canShip ? (
              <Input
                aria-label={tx.lotQtyOf(t.lotNo ?? tx.noLot, t.locationCode)}
                inputMode={row.line.uomDecimals === 0 ? 'numeric' : 'decimal'}
                autoComplete="off"
                className="text-right tabular-nums"
                value={t.qty}
                onFocus={(e) => e.target.select()}
                onChange={(e) => setLot(row, t.stockLineId, e.target.value.trim())}
              />
            ) : (
              <span className="text-right tabular-nums">{t.qty}</span>
            )}
          </li>
        ))}
      </ul>
      {row.byHand ? (
        <Button size="sm" className="self-start" onClick={() => oldest(row.line)}>
          {tx.oldestAgain}
        </Button>
      ) : null}
    </div>
  );
}

function DueDay({ day, today }: { day: string; today: string }) {
  const tx = useText(deliveryText);
  return (
    <span className="inline-flex items-center gap-2 whitespace-nowrap">
      {formatDay(day)}
      {day < today ? <Badge tone="danger">{tx.late}</Badge> : null}
    </span>
  );
}

function DueTable({ rows, ...p }: { rows: readonly RowState[] } & RowProps) {
  const tx = useText(deliveryText);
  const th = 'h-9 border-b border-line bg-subtle px-3 text-left text-xs font-semibold whitespace-nowrap text-ink-2';
  const td = 'border-b border-line px-3 py-1.5 align-top';
  return (
    <div
      tabIndex={0}
      role="region"
      aria-label={tx.dueList}
      className="overflow-x-auto focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
    >
      <table className="w-full border-separate border-spacing-0 text-[12.5px]" aria-label={tx.dueList}>
        <thead>
          <tr>
            {[tx.partName, tx.partNo, tx.poNo, tx.due].map((h) => (
              <th key={h} scope="col" className={th}>
                {h}
              </th>
            ))}
            {[tx.leftToShip, tx.ready].map((h) => (
              <th key={h} scope="col" className={cn(th, 'text-right')}>
                {h}
              </th>
            ))}
            <th scope="col" className={cn(th, 'w-36 text-right')}>
              {tx.shipQty}
            </th>
            <th scope="col" className={th}>
              {tx.lots}
            </th>
          </tr>
        </thead>
        <tbody>
          {rows.map((r) => {
            const { line } = r;
            return (
              <React.Fragment key={line.scheduleLineId}>
                <tr>
                  <th scope="row" title={line.itemName} className={cn(td, 'max-w-[260px] truncate pt-3 text-left font-medium')}>
                    {line.itemName}
                  </th>
                  <td className={cn(td, 'pt-3 font-mono whitespace-nowrap')}>{line.customerPartNo}</td>
                  <td className={cn(td, 'pt-3 whitespace-nowrap')}>{line.customerPoNo}</td>
                  <td className={cn(td, 'pt-3')}>
                    <DueDay day={line.requirementDate} today={p.today} />
                  </td>
                  <td className={cn(td, 'pt-3 text-right font-semibold tabular-nums')}>{formatNumber(line.outstandingQty, '')}</td>
                  <td className={cn(td, 'pt-3 text-right tabular-nums')}>{formatNumber(r.ready, '')}</td>
                  <td className={cn(td, 'text-right')}>{p.canShip ? <QtyInput row={r} setQty={p.setQty} /> : <span className="tabular-nums">{r.qty}</span>}</td>
                  <td className={cn(td, 'pt-2')}>
                    <LotsButton row={r} open={p.open} setOpen={p.setOpen} />
                  </td>
                </tr>
                {p.open[line.scheduleLineId] ? (
                  <tr>
                    <td colSpan={8} className="border-b border-line bg-subtle px-3 py-3">
                      <div className="ml-auto w-full max-w-lg">
                        <Lots row={r} canShip={p.canShip} setLot={p.setLot} oldest={p.oldest} />
                      </div>
                    </td>
                  </tr>
                ) : null}
              </React.Fragment>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

function DueCard({ row, ...p }: { row: RowState } & RowProps) {
  const tx = useText(deliveryText);
  const { line } = row;
  return (
    <li className="rounded-lg border border-line p-3">
      <p className="m-0 font-semibold break-words">{line.itemName}</p>
      <dl className="mt-1 mb-3 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-0.5 text-[13px]">
        <dt className="text-ink-2">{tx.partNo}</dt>
        <dd className="m-0 font-mono break-all">{line.customerPartNo}</dd>
        <dt className="text-ink-2">{tx.poNo}</dt>
        <dd className="m-0 break-all">{line.customerPoNo}</dd>
        <dt className="text-ink-2">{tx.due}</dt>
        <dd className="m-0">
          <DueDay day={line.requirementDate} today={p.today} />
        </dd>
        <dt className="text-ink-2">{tx.leftToShip}</dt>
        <dd className="m-0 font-semibold tabular-nums">{formatNumber(line.outstandingQty, '')}</dd>
        <dt className="text-ink-2">{tx.ready}</dt>
        <dd className="m-0 tabular-nums">{formatNumber(row.ready, '')}</dd>
      </dl>
      <div className="flex items-start gap-3">
        <div className="min-w-0 flex-1">
          {p.canShip ? <QtyInput row={row} setQty={p.setQty} /> : <p className="m-0 text-lg font-semibold tabular-nums">{row.qty}</p>}
        </div>
        <LotsButton row={row} open={p.open} setOpen={p.setOpen} />
      </div>
      {p.open[line.scheduleLineId] ? (
        <div className="mt-3 border-t border-line pt-3">
          <Lots row={row} canShip={p.canShip} setLot={p.setLot} oldest={p.oldest} />
        </div>
      ) : null}
    </li>
  );
}
