'use client';

import * as React from 'react';
import Link from 'next/link';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Plus } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { api, call, useMe } from '@eora/features/auth';
import { useMediaQuery } from '@eora/features/data';
import { ConfirmDialog, DataTable, DomainStatusBadge, EnterprisePage, type EoraColumn } from '@eora/features/patterns';
import {
  Badge,
  Button,
  buttonVariants,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Field,
  InlineAlert,
  Input,
  LoadingState,
  PermissionDeniedState,
  Select,
  todayIn,
  useText,
} from '@eora/ui';
import type { paths } from '@eora/api-client';
import { attemptProblem, useAttempt } from '@/components/attempt';
import { LostAnswer } from '@/components/lost-answer';
import { formatDay, formatQty } from '@/components/format';
import { Quantity } from '@/components/quantity';
import { queryAll, querySource } from '@/modules/master/source';
import { when } from '@/modules/master/version-ui';
import { refusal } from '@/modules/quality/repair-parts';
import { unitPrecisionError, type InboundRow, type ReceiptRow, type StockRow } from './resources';
import type { ReturnRow } from './flow';
import { materialsText } from './text';

/*
 * A21 PR-5 (D-171, doc 57 §2): Materials → Incoming Material. What suppliers still bring, what waits for its incoming
 * release and what came in last, on one page. A delivery is received lot by lot against its scheduled line; receipts and
 * releases are the postings of the older screens, with their checks.
 */

const BASE = '/materials/incoming';
const RECENT = 10;

type ReceiptBody = NonNullable<paths['/inventory/receipts']['post']['requestBody']>['content']['application/json'];
type Posted = { data: { docNo: string; lotNo: string | null; replayed: boolean } };
const OPEN_LINES = ['master', 'materials.inbound_schedule', 'open'] as const;

export function IncomingScreen() {
  const tx = useText(materialsText);
  const params = useSearchParams();
  const router = useRouter();
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const may = (p: string) => permissions.includes(p);
  const sees = { due: may('materials.inbound_schedule.view'), blocked: may('materials.incoming_release.view'), received: may('materials.receipt.view') };
  const plant = me.data?.activePlantId || me.data?.plants[0]?.id || '';
  const today = todayIn(me.data?.tenants.find((t) => t.id === me.data?.activeTenantId)?.timezone ?? 'Asia/Jakarta');
  const receiving = params?.get('line') ?? '';
  const [notice, setNotice] = React.useState<string | null>(null);
  const phone = useMediaQuery('(max-width: 767px)');

  const due = useQuery({
    queryKey: [...OPEN_LINES, plant],
    queryFn: ({ signal }) =>
      queryAll<InboundRow>('materials.inbound_schedule', { plantId: plant, status: ['OPEN', 'PARTIALLY_RECEIVED'] }, signal, 'expectedDate'),
    enabled: sees.due && !!plant,
  });

  if (me.isPending) return <LoadingState title={tx.loading} />;
  if (!plant || (!sees.due && !sees.blocked && !sees.received)) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.incoming.denied} description={tx.incoming.deniedNote} />
      </div>
    );
  }
  const back = () => router.push(BASE);
  if (receiving && sees.due && may('materials.receipt.post')) {
    const line = due.data?.find((l) => l.id === receiving);
    if (due.isPending) return <LoadingState title={tx.incoming.loading} />;
    if (line)
      return (
        <ReceivePage
          key={line.id}
          line={line}
          onComplete={(message) => {
            setNotice(message);
            back();
          }}
        />
      );
    if (due.data)
      return (
        <div className="p-6 max-md:p-4">
          <EmptyState
            title={tx.incoming.lineGone}
            action={
              <Button size="sm" onClick={back}>
                {tx.incoming.backToList}
              </Button>
            }
          />
        </div>
      );
  }

  const act: EoraColumn<InboundRow>[] = may('materials.receipt.post')
    ? [
        {
          id: 'act',
          header: tx.receive,
          hideHeader: true,
          critical: true,
          cell: (r: InboundRow) => (
            <Button
              size="sm"
              variant="primary"
              className="max-md:h-11"
              aria-label={`${tx.receive} ${r.itemName} ${r.code}`}
              onClick={() => router.push(`${BASE}?line=${r.id}`)}
            >
              {tx.receive}
            </Button>
          ),
        },
      ]
    : [];
  const columns: EoraColumn<InboundRow>[] = [
    { id: 'itemName', header: tx.materialName, lead: true, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    // beside the material, so it never scrolls out of sight; at the foot of a card on a phone
    ...(phone ? [] : act),
    {
      id: 'expectedDate',
      header: tx.expected,
      cell: (r) => (
        <span className="inline-flex items-center gap-2 whitespace-nowrap">
          {formatDay(r.expectedDate)}
          {r.expectedDate < today ? <Badge tone="danger">{tx.incoming.late}</Badge> : null}
        </span>
      ),
    },
    { id: 'supplierName', header: tx.supplier, cell: (r) => r.supplierName },
    { id: 'ownerCode', header: tx.owner, cell: (r) => r.ownerCode ?? tx.company, title: (r) => r.ownerName ?? undefined },
    { id: 'code', header: tx.inboundLine, cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'qty', header: tx.scheduled, numeric: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    { id: 'outstandingQty', header: tx.outstanding, numeric: true, critical: true, cell: (r) => <Quantity value={r.outstandingQty} uom={r.uomCode} /> },
    ...(phone ? act : []),
  ];

  return (
    <EnterprisePage
      title={tx.incoming.title}
      actions={
        <div className="flex flex-wrap gap-2">
          {may('materials.inbound_schedule.create') ? (
            <Link href="/materials/inbound-schedule?new=1" className={buttonVariants({})}>
              <Plus aria-hidden="true" className="size-4" />
              {tx.addLine}
            </Link>
          ) : null}
          {may('materials.receipt.post') ? (
            <Link href="/materials/rm-receipts?new=1" className={buttonVariants({})}>
              {tx.incoming.withoutSchedule}
            </Link>
          ) : null}
        </div>
      }
    >
      <div role="status">
        {notice ? (
          <InlineAlert
            tone="success"
            title={notice}
            className="mb-4"
            action={
              <Button size="sm" onClick={() => setNotice(null)}>
                {tx.dismiss}
              </Button>
            }
          />
        ) : null}
      </div>
      <div className="flex flex-col gap-4">
        {sees.due ? (
          <Card>
            <CardHeader>
              <CardTitle>{tx.incoming.due}</CardTitle>
            </CardHeader>
            <CardContent>
              <DataTable
                label={tx.incoming.due}
                columns={columns}
                rows={due.data ?? []}
                getRowId={(r) => r.id}
                rowLabel={(r) => `${r.itemName} ${r.code}`}
                status={due.isError ? 'error' : due.isPending ? 'loading' : 'ready'}
                error={due.error}
                onRetry={() => void due.refetch()}
                skeletonRows={3}
                sort={[]}
                onSortChange={() => undefined}
                empty={<EmptyState title={tx.incoming.nothingDue} />}
              />
            </CardContent>
          </Card>
        ) : null}
        {may('materials.return.view') ? <BackFromProduction plant={plant} canReceive={may('materials.return.post')} /> : null}
        {sees.blocked ? <WaitingRelease plant={plant} canRelease={may('materials.incoming_release.post')} onReleased={setNotice} /> : null}
        {sees.received ? <Recent plant={plant} /> : null}
      </div>
    </EnterprisePage>
  );
}

function ReceivePage({ line: l, onComplete }: { line: InboundRow; onComplete: (message: string) => void }) {
  const tx = useText(materialsText);
  const client = useQueryClient();
  const [entered, setEntered] = React.useState<string | null>(null);
  const [place, setPlace] = React.useState('');
  const [supplierLot, setSupplierLot] = React.useState('');
  const [note, setNote] = React.useState('');
  const [received, setReceived] = React.useState<string[]>([]);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [asking, setAsking] = React.useState(false);
  const [busy, setBusy] = React.useState(false);
  const attempt = useAttempt<ReceiptBody>('rcv');
  const expected = React.useRef('');
  const item = useQuery({
    queryKey: ['master', 'core.items', 'one', l.itemId],
    queryFn: async ({ signal }) => (await queryAll<{ lotControlled: boolean }>('core.items', { id: l.itemId }, signal))[0] ?? null,
  });
  const places = useQuery({
    queryKey: ['master', 'core.locations', 'receiving', l.plantId],
    queryFn: ({ signal }) =>
      queryAll<{ id: string; code: string; name: string }>('core.locations', { plantId: l.plantId, locationType: 'RM_WAREHOUSE', status: 'ACTIVE' }, signal),
  });
  // the usual delivery is what is still expected; several coils are entered one by one
  const qty = entered ?? l.outstandingQty;
  const at = place || (places.data?.length === 1 ? places.data[0]!.id : '');
  const lots = item.data?.lotControlled ?? false;
  const more = /^\d+(\.\d+)?$/.test(qty) && Number(qty) > Number(l.outstandingQty);

  const check = (): string | null => {
    if (!/^\d{1,12}(\.\d{1,6})?$/.test(qty) || Number(qty) <= 0) return tx.aboveZero;
    return unitPrecisionError(qty, l.uomCode, l.uomDecimals) ?? (at ? null : tx.incoming.choosePlace);
  };
  const request = (): ReceiptBody => ({
    plantId: l.plantId,
    supplierId: l.supplierId,
    ownerCustomerId: l.ownerCustomerId,
    itemId: l.itemId,
    locationId: at,
    qty,
    supplierLotNo: (lots && supplierLot.trim()) || null,
    inboundLineId: l.id,
    note: note.trim() || null,
  });
  const receive = async (what: ReceiptBody) => {
    setBusy(true);
    setProblem(null);
    setEntered(what.qty);
    // a retry completes what was expected when it was sent: the figures may include it by now
    if (!attempt.lost) expected.current = l.outstandingQty;
    let done = false;
    try {
      const { data } = (await attempt.run(what, (key, body) =>
        call(() => api.POST('/inventory/receipts', { params: { header: { 'Idempotency-Key': key } }, body })),
      )) as Posted;
      const told = data.replayed ? tx.alreadyPosted(data.docNo) : tx.incoming.wasReceived(formatQty(what.qty, l.uomCode), data.lotNo ?? data.docNo);
      if (Number(what.qty) >= Number(expected.current)) {
        void client.invalidateQueries({ queryKey: ['master'] });
        onComplete(told);
        return;
      }
      done = true;
      setReceived((all) => [...all, told]);
      setSupplierLot('');
      setNote('');
    } catch (e) {
      setProblem(attemptProblem(e, tx.incoming.couldNotReceive));
    }
    // the next lot is entered against what is expected now; the dialog need not wait for it
    void client.invalidateQueries({ queryKey: ['master'] }).then(() => {
      if (done) setEntered(null);
      setBusy(false);
    });
  };

  const facts = [
    { label: tx.supplier, value: l.supplierName },
    { label: tx.owner, value: l.ownerCode ?? tx.company },
    { label: tx.expected, value: formatDay(l.expectedDate) },
    { label: tx.scheduled, value: formatQty(l.qty, l.uomCode) },
    { label: tx.received, value: formatQty(l.receivedQty, l.uomCode) },
    { label: tx.outstanding, value: formatQty(l.outstandingQty, l.uomCode) },
    ...(l.note ? [{ label: tx.note, value: l.note }] : []),
  ];
  return (
    <EnterprisePage
      title={tx.receiveReturn(l.itemName)}
      description={`${l.code} · ${l.itemCode}`}
      actions={
        <Link href={BASE} className={buttonVariants({})}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          {tx.incoming.backToList}
        </Link>
      }
    >
      <div role="status">
        {received.length ? (
          <InlineAlert tone="success" title={tx.incoming.enterNext} className="mb-4">
            <ul className="m-0 list-none p-0">
              {received.map((r) => (
                <li key={r}>{r}</li>
              ))}
            </ul>
          </InlineAlert>
        ) : null}
      </div>
      <Card>
        <CardContent className="pt-5">
          <dl className="m-0 mb-5 grid grid-cols-6 gap-x-4 gap-y-3 border-b border-line pb-5 text-[13.5px] max-lg:grid-cols-3 max-md:grid-cols-2">
            {facts.map((f) => (
              <div key={f.label}>
                <dt className="text-ink-2">{f.label}</dt>
                <dd className="m-0 break-words text-ink tabular-nums">{f.value}</dd>
              </div>
            ))}
          </dl>
          <form
            aria-label={tx.receive}
            onSubmit={(e) => {
              e.preventDefault();
              const why = check();
              setProblem(why);
              if (!why) setAsking(true);
            }}
          >
            <fieldset disabled={busy || attempt.lost !== null} className="m-0 grid min-w-0 grid-cols-2 gap-4 border-0 p-0 max-md:grid-cols-1">
              <Field label={`${tx.quantity} (${l.uomCode})`} required hint={more ? tx.incoming.moreThanExpected : lots ? tx.incoming.oneLot : undefined}>
                {(control) => (
                  <Input
                    {...control}
                    inputMode={l.uomDecimals === 0 ? 'numeric' : 'decimal'}
                    autoComplete="off"
                    className="tabular-nums"
                    value={qty}
                    onFocus={(e) => e.target.select()}
                    onChange={(e) => setEntered(e.target.value.trim())}
                  />
                )}
              </Field>
              <Field label={tx.putAwayAt} required>
                {(control) => (
                  <Select
                    {...control}
                    value={at}
                    onValueChange={setPlace}
                    placeholder={places.isPending ? tx.loadingLocations : places.isError ? tx.locationsNotLoaded : tx.chooseMaterialsLocation}
                    options={(places.data ?? []).map((p) => ({ value: p.id, label: `${p.code} · ${p.name}` }))}
                  />
                )}
              </Field>
              {lots ? (
                <Field label={tx.supplierLotOrHeat} hint={tx.incoming.onTheLabel}>
                  {(control) => <Input {...control} maxLength={60} autoComplete="off" value={supplierLot} onChange={(e) => setSupplierLot(e.target.value)} />}
                </Field>
              ) : null}
              <Field label={tx.note}>
                {(control) => <Input {...control} maxLength={500} autoComplete="off" value={note} onChange={(e) => setNote(e.target.value)} />}
              </Field>
            </fieldset>
            {attempt.lost ? (
              <LostAnswer busy={busy} detail={problem} onRetry={() => void receive(attempt.lost!)} className="mt-4" />
            ) : item.isError && !item.data ? (
              <InlineAlert
                tone="danger"
                title={tx.incoming.itemNotLoaded}
                className="mt-4"
                action={
                  <Button size="sm" onClick={() => void item.refetch()}>
                    {tx.tryAgain}
                  </Button>
                }
              />
            ) : problem ? (
              <InlineAlert tone="danger" title={tx.incoming.notReceived} className="mt-4">
                {problem}
              </InlineAlert>
            ) : null}
            <div className="mt-4 flex justify-end">
              <Button type="submit" variant="primary" className="max-md:h-11 max-md:w-full" disabled={!item.data || busy || attempt.lost !== null}>
                {tx.receive}
              </Button>
            </div>
          </form>
        </CardContent>
      </Card>
      <ConfirmDialog
        open={asking}
        onOpenChange={setAsking}
        title={tx.askReceive(formatQty(qty, l.uomCode))}
        description={more ? `${tx.incoming.moreThanExpected} ${tx.receiptNote}` : tx.receiptNote}
        confirmLabel={tx.receive}
        onConfirm={async () => {
          await receive(request());
          setAsking(false);
        }}
      />
    </EnterprisePage>
  );
}

/** Material that may not be used before someone releases it (D-062): all of a lot here, part of it on its own page. */
function WaitingRelease({ plant, canRelease, onReleased }: { plant: string; canRelease: boolean; onReleased: (message: string) => void }) {
  const tx = useText(materialsText);
  const client = useQueryClient();
  const [asked, setAsked] = React.useState<StockRow | null>(null);
  const key = React.useRef('');
  const blocked = useQuery({
    queryKey: ['master', 'inventory.stock', 'blocked', plant],
    queryFn: ({ signal }) =>
      queryAll<StockRow>('inventory.stock', { plantId: plant, stockStatus: 'BLOCKED', locationType: 'RM_WAREHOUSE' }, signal, 'lotCreatedAt'),
    enabled: !!plant,
  });
  const release = async () => {
    const r = asked!;
    try {
      const { data } = (await call(() =>
        api.POST('/inventory/incoming-releases', {
          params: { header: { 'Idempotency-Key': key.current } },
          body: { plantId: r.plantId, itemId: r.itemId, lotId: r.lotId, lines: [{ locationId: r.locationId, qty: r.qty }], note: null },
        }),
      )) as Posted;
      onReleased(data.replayed ? tx.alreadyReleased(data.docNo) : tx.wasReleased(data.docNo, data.lotNo ? `, lot ${data.lotNo}` : ''));
    } catch (e) {
      throw new Error(refusal(e, tx.incoming.couldNotRelease));
    } finally {
      void client.invalidateQueries({ queryKey: ['master'] });
    }
  };
  const columns: EoraColumn<StockRow>[] = [
    { id: 'itemName', header: tx.materialName, lead: true, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'lotNo', header: tx.lot, cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : tx.withoutLot) },
    { id: 'supplierLotNo', header: tx.supplierLot, cell: (r) => r.supplierLotNo ?? '—' },
    { id: 'locationCode', header: tx.location, cell: (r) => r.locationCode },
    { id: 'qty', header: tx.quantity, numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    ...(canRelease
      ? [
          {
            id: 'act',
            header: tx.release,
            hideHeader: true,
            critical: true,
            cell: (r: StockRow) => (
              <Button
                size="sm"
                className="max-md:h-11"
                aria-label={`${tx.release} ${r.itemName} ${r.lotNo ?? tx.noLot}`}
                onClick={() => {
                  key.current = `rel-${crypto.randomUUID()}`;
                  setAsked(r);
                }}
              >
                {tx.release}
              </Button>
            ),
          },
        ]
      : []),
  ];
  return (
    <Card>
      <CardHeader className="flex-row items-center justify-between gap-3">
        <CardTitle>{tx.incoming.waiting}</CardTitle>
        {canRelease && blocked.data?.length ? (
          <Link href="/materials/incoming-release" className="text-[13px] text-link hover:underline">
            {tx.incoming.releasePart}
          </Link>
        ) : null}
      </CardHeader>
      <CardContent>
        <DataTable
          label={tx.incoming.waiting}
          columns={columns}
          rows={blocked.data ?? []}
          getRowId={(r) => r.id}
          rowLabel={(r) => `${r.itemName} ${r.lotNo ?? tx.noLot}`}
          status={blocked.isError ? 'error' : blocked.isPending ? 'loading' : 'ready'}
          error={blocked.error}
          onRetry={() => void blocked.refetch()}
          skeletonRows={2}
          sort={[]}
          onSortChange={() => undefined}
          empty={<EmptyState title={tx.incoming.nothingWaits} />}
        />
      </CardContent>
      <ConfirmDialog
        open={asked !== null}
        onOpenChange={(v) => (v ? undefined : setAsked(null))}
        title={asked ? tx.askRelease(asked.qty, asked.uomCode, asked.locationCode) : ''}
        description={asked ? `${asked.itemName} ${asked.lotNo ?? ''}. ${tx.releaseNote}` : ''}
        confirmLabel={tx.release}
        onConfirm={release}
      />
    </Card>
  );
}

/** Returns waiting for the warehouse (D-173 (3)), oldest first; nothing is shown while there are none. */
function BackFromProduction({ plant, canReceive }: { plant: string; canReceive: boolean }) {
  const tx = useText(materialsText);
  const router = useRouter();
  const phone = useMediaQuery('(max-width: 767px)');
  const waiting = useQuery({
    queryKey: ['master', 'materials.returns', 'waiting', plant],
    queryFn: ({ signal }) => queryAll<ReturnRow>('materials.returns', { plantId: plant, status: ['SUBMITTED'] }, signal, 'submittedAt'),
  });
  if (!waiting.isError && !waiting.data?.length) return null;
  const act: EoraColumn<ReturnRow> = {
    id: 'act',
    header: tx.receive,
    hideHeader: true,
    critical: true,
    cell: (r) => (
      <Button
        size="sm"
        variant={canReceive ? 'primary' : undefined}
        className="max-md:h-11"
        aria-label={`${canReceive ? tx.receive : tx.seeReturn} ${r.itemName} ${r.lotNo ?? tx.noLot}`}
        onClick={() => router.push(`/materials/material-return?request=${r.id}`)}
      >
        {canReceive ? tx.receive : tx.seeReturn}
      </Button>
    ),
  };
  const columns: EoraColumn<ReturnRow>[] = [
    { id: 'itemName', header: tx.materialName, lead: true, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    ...(phone ? [] : [act]),
    {
      id: 'askedQty',
      header: tx.quantity,
      numeric: true,
      critical: true,
      cell: (r) => <Quantity value={r.askedQty} uom={r.uomCode} />,
      sub: (r) => (r.nothingLeft ? tx.countedToEnd : undefined),
    },
    { id: 'lotNo', header: tx.lot, cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : tx.withoutLot) },
    { id: 'workCenterCode', header: tx.workCenter, cell: (r) => r.workCenterCode },
    { id: 'workOrderCode', header: tx.workOrder, cell: (r) => <span className="font-mono">{r.workOrderCode}</span> },
    { id: 'submittedAt', header: tx.asked, cell: (r) => when(r.submittedAt) },
    { id: 'requestedByName', header: tx.askedBy, cell: (r) => r.requestedByName ?? '—' },
    ...(phone ? [act] : []),
  ];
  return (
    <Card>
      <CardHeader>
        <CardTitle>{tx.incoming.returns}</CardTitle>
      </CardHeader>
      <CardContent className="flex flex-col gap-3">
        <p className="m-0 text-[13px] text-ink-2">{tx.incoming.returnsNote}</p>
        <DataTable
          label={tx.incoming.returns}
          columns={columns}
          rows={waiting.data ?? []}
          getRowId={(r) => r.id}
          rowLabel={(r) => `${r.itemName} ${r.lotNo ?? tx.noLot}`}
          status={waiting.isError ? 'error' : 'ready'}
          error={waiting.error}
          onRetry={() => void waiting.refetch()}
          sort={[]}
          onSortChange={() => undefined}
          empty={null}
        />
      </CardContent>
    </Card>
  );
}

function Recent({ plant }: { plant: string }) {
  const tx = useText(materialsText);
  const recent = useQuery({
    queryKey: ['master', 'inventory.receipts', 'recent', plant],
    queryFn: ({ signal }) =>
      querySource<ReceiptRow>('inventory.receipts').list(
        { filters: { plantId: plant }, search: '', sort: [{ id: 'postedAt', desc: true }], page: 1, pageSize: RECENT, view: '' },
        signal,
      ),
    enabled: !!plant,
  });
  const columns: EoraColumn<ReceiptRow>[] = [
    { id: 'itemName', header: tx.materialName, lead: true, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'postedAt', header: tx.received, cell: (r) => when(r.postedAt) },
    { id: 'supplierName', header: tx.supplier, cell: (r) => r.supplierName ?? '—' },
    { id: 'lotNo', header: tx.lot, cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : tx.withoutLot) },
    { id: 'supplierLotNo', header: tx.supplierLot, cell: (r) => r.supplierLotNo ?? '—' },
    { id: 'locationCode', header: tx.location, cell: (r) => r.locationCode },
    { id: 'qty', header: tx.quantity, numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    { id: 'status', header: tx.status, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ];
  return (
    <Card>
      <CardHeader className="flex-row items-center justify-between gap-3">
        <CardTitle>{tx.incoming.recent}</CardTitle>
        <Link href="/materials/rm-receipts" className="text-[13px] text-link hover:underline">
          {tx.incoming.allReceipts}
        </Link>
      </CardHeader>
      <CardContent>
        <DataTable
          label={tx.incoming.recent}
          columns={columns}
          rows={recent.data?.rows ?? []}
          getRowId={(r) => r.id}
          rowLabel={(r) => `${r.itemName} ${r.code}`}
          status={recent.isError ? 'error' : recent.isPending ? 'loading' : 'ready'}
          error={recent.error}
          onRetry={() => void recent.refetch()}
          skeletonRows={3}
          sort={[]}
          onSortChange={() => undefined}
          empty={<EmptyState title={tx.incoming.nothingReceived} />}
        />
      </CardContent>
    </Card>
  );
}
