'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { ConfirmDialog, DataTable, DomainStatusBadge, EnterprisePage, type EoraColumn } from '@eora/features/patterns';
import {
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  ErrorState,
  Field,
  InlineAlert,
  Input,
  LoadingState,
  PermissionDeniedState,
  Select,
  Textarea,
  useText,
} from '@eora/ui';
import { TextScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryAll } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { when } from '@/modules/master/version-ui';
import { unitPrecisionError } from '@/modules/materials/resources';
import { NgPlaceField, OriginNote, refusal, scaled, useOrigins } from '@/modules/quality/repair-parts';
import { Quantity } from '@/components/quantity';
import { formatDay, formatQty } from '@/components/format';
import { labelOf, optionsOf } from '@/components/text/fields';
import { productionText, type ProductionTexts } from './text';

/*
 * A17 (doc 54 W-1..W-5, D-165): Production → Rework Orders on the live API. Goods in rework status are ordered for repair,
 * the repair team posts good and rejected pieces, good pieces wait for the final QC again. What nobody will repair is given
 * up by cancelling the rest of the order.
 */

type ReworkStatus = 'OPEN' | 'COMPLETED' | 'CANCELLED';

type ReworkRow = {
  id: string;
  code: string;
  version: number;
  status: ReworkStatus;
  plantCode: string;
  itemCode: string;
  itemName: string;
  lotNo: string | null;
  locationCode: string;
  customerReturn: boolean;
  qty: string;
  goodQty: string;
  rejectQty: string;
  remainingQty: string;
  uomCode: string;
  note: string | null;
  createdByName: string | null;
  createdAt: string;
};

type Result = {
  documentId: string;
  code: string;
  status: 'POSTED' | 'REVERSED';
  productionDate: string;
  /** Final QC, or for pieces of a process its line or a materials rack (D-173). */
  goodLocationCode?: string | null;
  goodQty: string;
  rejectQty: string;
  rejectReasonCode: string | null;
  rejectNote: string | null;
  note: string | null;
  postedByName: string | null;
  postedAt: string;
};

type ReworkOrder = Omit<ReworkRow, 'goodQty' | 'rejectQty'> & {
  /** Pieces of a process, not of a finished part. */
  ofProcess?: boolean;
  plantId: string;
  uomDecimals: number;
  postedQty: string;
  cancelReason: string | null;
  cancelledByName: string | null;
  cancelledAt: string | null;
  results: Result[];
};

type StockLine = {
  id: string;
  plantCode: string;
  locationCode: string;
  itemCode: string;
  itemName: string;
  lotNo: string | null;
  qty: string;
  uomCode: string;
  uomDecimals: number;
};

const BASE = '/production/rework-orders';
const VIEW = 'production.rework.view';
const CREATE = 'production.rework.create';
const POST = 'production.rework.post';

export const reworkOrders = (tx: ProductionTexts): MasterResource<ReworkRow> => ({
  id: 'rework-orders',
  resource: 'production.rework_orders',
  permission: { view: VIEW, create: CREATE, label: tx.reworkOrdersNoun },
  title: tx.reworkOrders,
  itemLabel: tx.reworkOrdersNoun,
  singular: tx.reworkOrderOne,
  createHref: `${BASE}?new=1`,
  openHref: (r) => `${BASE}?order=${r.id}`,
  searchPlaceholder: tx.searchRework,
  rowLabel: (r) => `${r.code} ${r.itemCode} ${r.lotNo ?? tx.noLot}`,
  defaultSort: [{ id: 'createdAt', desc: true }],
  filters: [
    PLANT_FILTER,
    {
      key: 'status',
      type: 'multiselect',
      source: 'static',
      label: tx.status,
      options: [
        { value: 'OPEN', label: tx.statusOpen },
        { value: 'COMPLETED', label: tx.completed },
        { value: 'CANCELLED', label: tx.cancelled },
      ],
    },
  ],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'code', header: tx.orderHeader, lead: true, sortable: true, cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'itemName', header: tx.partName, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'itemCode', header: tx.partNo, sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'lotNo', header: tx.lot, cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : tx.withoutLot) },
    { id: 'status', header: tx.status, sortable: true, critical: true, cell: (r) => <DomainStatusBadge domain="rework" status={r.status} /> },
    { id: 'qty', header: tx.ordered, numeric: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    { id: 'goodQty', header: tx.good, numeric: true, cell: (r) => <Quantity value={r.goodQty} uom={r.uomCode} /> },
    { id: 'rejectQty', header: tx.rejectedPieces, numeric: true, cell: (r) => <Quantity value={r.rejectQty} uom={r.uomCode} /> },
    { id: 'remainingQty', header: tx.toRepair, numeric: true, critical: true, cell: (r) => <Quantity value={r.remainingQty} uom={r.uomCode} /> },
    { id: 'locationCode', header: tx.repairArea, cell: (r) => r.locationCode },
    { id: 'origin', header: tx.origin, cell: (r) => (r.customerReturn ? tx.customerReturn : tx.fromProduction) },
    { id: 'createdAt', header: tx.created, sortable: true, cell: (r) => when(r.createdAt) },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Rework orders are made on their own page.')),
  update: () => Promise.reject(new Error(tx.reworkReadOnly)),
  readOnly: () => tx.reworkReadOnly,
});

/** Production → Rework Orders: the list, one order with `?order=<id>`, or the form with `?new=1`. */
export function ReworkOrdersScreen() {
  const params = useSearchParams();
  const id = params?.get('order');
  if (id) return <OrderPage key={id} id={id} />;
  return params?.get('new') ? <NewOrder /> : <TextScreen texts={productionText} config={reworkOrders} />;
}

function BackButton() {
  const tx = useText(productionText);
  const router = useRouter();
  return (
    <Button onClick={() => router.push(BASE)}>
      <ArrowLeft aria-hidden="true" className="size-4" />
      {tx.allReworkOrders}
    </Button>
  );
}

function Denied() {
  const tx = useText(productionText);
  return (
    <div className="p-6 max-md:p-4">
      <PermissionDeniedState title={tx.reworkDenied} description={tx.reworkDeniedNote} />
    </div>
  );
}

function NewOrder() {
  const tx = useText(productionText);
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canCreate = permissions.includes(CREATE);
  const router = useRouter();
  const client = useQueryClient();
  const [lineId, setLineId] = React.useState('');
  const [qty, setQty] = React.useState('');
  const [note, setNote] = React.useState('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [saving, setSaving] = React.useState(false);
  // one key per attempt: a retried order answers with the one already made (ADR-0014)
  const key = React.useRef(`rwo-${crypto.randomUUID()}`);
  const stock = useQuery({
    queryKey: ['master', 'inventory.stock', 'rework'],
    queryFn: ({ signal }) => queryAll<StockLine>('inventory.stock', { locationType: 'NG_AREA', stockStatus: 'REWORK' }, signal, 'itemCode'),
    enabled: canCreate,
  });
  const origins = useOrigins(lineId, canCreate && permissions.includes('quality.inspection.view'));

  if (me.isPending) return <LoadingState title={tx.loading} />;
  if (!canCreate) return <Denied />;

  const line = (stock.data ?? []).find((l) => l.id === lineId);
  const check = (): string | null => {
    if (!line) return tx.chooseGoods;
    if (!/^\d+(\.\d+)?$/.test(qty) || scaled(qty) <= 0n) return tx.aboveZero;
    const precision = unitPrecisionError(qty, line.uomCode, line.uomDecimals);
    if (precision) return precision;
    if (scaled(qty) > scaled(line.qty)) return tx.onlyWaits(formatQty(line.qty, line.uomCode));
    return null;
  };
  const save = async () => {
    const why = check();
    setProblem(why);
    if (why) return;
    setSaving(true);
    try {
      const made = (await call(() =>
        api.POST('/production/rework-orders', {
          params: { header: { 'Idempotency-Key': key.current } },
          body: { stockLineId: lineId, qty, note: note.trim() || null },
        }),
      )) as unknown as { data: { id: string } };
      key.current = `rwo-${crypto.randomUUID()}`;
      void client.invalidateQueries({ queryKey: ['master'] });
      router.push(`${BASE}?order=${made.data.id}`);
    } catch (e) {
      setProblem(refusal(e, tx.couldNotMake));
    } finally {
      setSaving(false);
    }
  };

  return (
    <EnterprisePage title={tx.newReworkOrder} actions={<BackButton />}>
      {problem ? (
        <InlineAlert tone="danger" title={tx.notCreated} className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      {stock.isError ? (
        <InlineAlert
          tone="danger"
          title={tx.goodsNotLoaded}
          className="mb-4"
          action={
            <Button size="sm" onClick={() => void stock.refetch()}>
              {tx.tryAgain}
            </Button>
          }
        />
      ) : null}
      {line ? <OriginNote origins={origins.data} uom={line.uomCode} verb={tx.orderVerb} /> : null}
      <Card>
        <CardHeader>
          <CardTitle>{tx.repair}</CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
            <Field label={tx.goodsToRepair} required className="col-span-2 max-md:col-span-1">
              {(control) => (
                <Select
                  {...control}
                  value={lineId}
                  onValueChange={(v) => {
                    setLineId(v);
                    setProblem(null);
                  }}
                  placeholder={
                    stock.isPending ? tx.loadingDots : stock.isError ? tx.goodsNotLoadedShort : stock.data.length === 0 ? tx.nothingWaits : tx.choosePartLot
                  }
                  options={(stock.data ?? []).map((l) => ({
                    value: l.id,
                    label: `${l.itemCode} · ${l.itemName} · ${l.lotNo ?? tx.noLot} · ${l.plantCode} / ${l.locationCode} · ${formatQty(l.qty, l.uomCode)}`,
                  }))}
                />
              )}
            </Field>
            <Field label={line ? tx.quantityIn(line.uomCode) : tx.quantity} required>
              {(control) => <Input {...control} inputMode="decimal" className="tabular-nums" value={qty} onChange={(e) => setQty(e.target.value.trim())} />}
            </Field>
            <Field label={tx.note} className="col-span-2 max-md:col-span-1">
              {(control) => <Textarea {...control} rows={2} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}
            </Field>
          </div>
          <div className="mt-4 flex justify-end">
            <Button variant="primary" disabled={saving} onClick={() => void save()}>
              {tx.createReworkOrder}
            </Button>
          </div>
        </CardContent>
      </Card>
    </EnterprisePage>
  );
}

function OrderPage({ id }: { id: string }) {
  const tx = useText(productionText);
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canView = [VIEW, CREATE, POST].some((p) => permissions.includes(p));
  const router = useRouter();
  const client = useQueryClient();
  const [good, setGood] = React.useState('');
  const [reject, setReject] = React.useState('');
  const [reason, setReason] = React.useState('');
  const [rejectNote, setRejectNote] = React.useState('');
  const [ngLocationId, setNgLocationId] = React.useState('');
  const [note, setNote] = React.useState('');
  const [notice, setNotice] = React.useState<string | null>(null);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [ask, setAsk] = React.useState<null | 'post' | 'cancel'>(null);
  // one key per attempt: a retried result replays instead of posting twice (ADR-0014)
  const key = React.useRef(`rwk-${crypto.randomUUID()}`);
  const order = useQuery({
    queryKey: ['master', 'production.rework_orders', 'one', id],
    queryFn: async () =>
      ((await call(() => api.GET('/production/rework-orders/{order}', { params: { path: { order: id } } }))) as unknown as { data: ReworkOrder }).data,
    enabled: canView,
    retry: (count, e) => !(e instanceof ApiError && e.status === 404) && count < 2,
  });

  if (me.isPending || (canView && order.isPending)) return <LoadingState title={tx.loadingRework} />;
  if (!canView) return <Denied />;
  const r = order.data;
  if (!r) {
    const missing = order.error instanceof ApiError && order.error.status === 404;
    return (
      <div className="p-6 max-md:p-4">
        {missing ? (
          <EmptyState
            title={tx.reworkNotFound}
            action={
              <Button size="sm" onClick={() => router.push(BASE)}>
                {tx.backToRework}
              </Button>
            }
          />
        ) : (
          <ErrorState
            title={tx.reworkNotLoaded}
            description={tx.checkConnection}
            action={
              <Button size="sm" onClick={() => void order.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const open = r.status === 'OPEN';
  const canPost = open && permissions.includes(POST);
  const rejects = Number(reject) > 0;
  const check = (): string | null => {
    let total = 0n;
    for (const [label, v] of [
      [tx.good, good],
      [tx.rejectedPieces, reject],
    ] as const) {
      if (!v) continue;
      if (!/^\d+(\.\d+)?$/.test(v)) return tx.enterQtyIn(label, r.uomCode);
      const precision = unitPrecisionError(v, r.uomCode, r.uomDecimals);
      if (precision) return tx.itemProblem(label, precision);
      total += scaled(v);
    }
    if (total <= 0n) return tx.enterRepaired;
    if (total > scaled(r.remainingQty)) return tx.onlyLeft(formatQty(r.remainingQty, r.uomCode));
    if (rejects && !reason) return tx.chooseWhyRejected;
    if (rejects && reason === 'OTHER' && rejectNote.trim().length < 3) return tx.explainRejected;
    if (rejects && rejectNote.trim() !== '' && rejectNote.trim().length < 3) return tx.explainRejected3;
    return null;
  };
  const changed = (message: string) => {
    setNotice(message);
    setProblem(null);
    void client.invalidateQueries({ queryKey: ['master'] });
  };
  const post = async () => {
    const posted = (await call(() =>
      api.POST('/production/rework-orders/{order}/postings', {
        params: { path: { order: id }, header: { 'Idempotency-Key': key.current } },
        body: {
          goodQty: good || null,
          rejectQty: rejects ? reject : null,
          rejectReasonCode: rejects ? (reason as 'BURR') : null,
          rejectNote: rejects ? rejectNote.trim() || null : null,
          ...(rejects && ngLocationId ? { ngLocationId } : {}),
          note: note.trim() || null,
        },
      }),
    )) as unknown as { data: { docNo: string; replayed: boolean } };
    key.current = `rwk-${crypto.randomUUID()}`;
    const toQc = Number(good) > 0;
    setGood('');
    setReject('');
    setReason('');
    setRejectNote('');
    setNgLocationId('');
    setNote('');
    changed(
      posted.data.replayed
        ? tx.resultAlready(posted.data.docNo)
        : tx.resultPosted(posted.data.docNo, toQc ? (r.ofProcess ? tx.goodToProcess : tx.goodToQc) : ''),
    );
  };

  const columns: EoraColumn<Result>[] = [
    { id: 'code', header: tx.result, lead: true, cell: (p) => <span className="font-mono">{p.code}</span>, sub: (p) => formatDay(p.productionDate) },
    { id: 'goodQty', header: tx.good, numeric: true, critical: true, cell: (p) => <Quantity value={p.goodQty} uom={r.uomCode} /> },
    { id: 'goodLocationCode', header: tx.goodWentTo, cell: (p) => <span className="font-mono">{p.goodLocationCode ?? '—'}</span> },
    { id: 'rejectQty', header: tx.rejectedPieces, numeric: true, critical: true, cell: (p) => <Quantity value={p.rejectQty} uom={r.uomCode} /> },
    {
      id: 'reason',
      header: tx.rejectReason,
      cell: (p) => (p.rejectReasonCode ? `${labelOf(tx.ngReasons, p.rejectReasonCode)}${p.rejectNote ? `: ${p.rejectNote}` : ''}` : '—'),
    },
    { id: 'postedBy', header: tx.postedBy, cell: (p) => p.postedByName ?? '—', title: (p) => when(p.postedAt) },
    { id: 'status', header: tx.status, cell: (p) => <DomainStatusBadge domain="document" status={p.status} /> },
  ];
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: tx.part, value: `${r.itemCode} · ${r.itemName}` },
    { label: tx.lot, value: r.lotNo ?? tx.withoutLot },
    { label: tx.repairArea, value: `${r.plantCode} / ${r.locationCode}` },
    { label: tx.origin, value: r.customerReturn ? tx.originReturn : tx.fromProduction },
    { label: tx.ordered, value: formatQty(r.qty, r.uomCode) },
    { label: tx.repairedSoFar, value: formatQty(r.postedQty, r.uomCode) },
    ...(open ? [{ label: tx.leftToRepair, value: <span className="font-semibold tabular-nums">{formatQty(r.remainingQty, r.uomCode)}</span> }] : []),
    { label: tx.created, value: `${when(r.createdAt)}${r.createdByName ? ` · ${r.createdByName}` : ''}` },
    ...(r.note ? [{ label: tx.note, value: r.note }] : []),
    ...(r.cancelReason
      ? [
          { label: tx.cancelled, value: `${when(r.cancelledAt)}${r.cancelledByName ? ` · ${r.cancelledByName}` : ''}` },
          { label: tx.cancelledBecause, value: r.cancelReason },
        ]
      : []),
  ];

  return (
    <EnterprisePage
      title={r.code}
      description={`${r.itemCode} · ${r.lotNo ?? tx.noLot}`}
      meta={<DomainStatusBadge domain="rework" status={r.status} />}
      actions={
        <div className="flex flex-wrap gap-2">
          <BackButton />
          {open && permissions.includes(CREATE) ? (
            <Button variant="danger-outline" onClick={() => setAsk('cancel')}>
              {tx.cancelOrder}
            </Button>
          ) : null}
        </div>
      }
    >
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
      {problem ? (
        <InlineAlert tone="danger" title={tx.notPosted} className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_320px] gap-4 max-lg:grid-cols-1">
        <div className="flex min-w-0 flex-col gap-4">
          {canPost ? (
            <Card>
              <CardHeader>
                <CardTitle>{tx.postRepairResult}</CardTitle>
              </CardHeader>
              <CardContent>
                <p className="m-0 mb-3 text-[13px] text-ink-2">{r.ofProcess ? tx.goodBackToProcess : tx.goodToFinalQc}</p>
                <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
                  <Field label={tx.goodIn(r.uomCode)}>
                    {(control) => (
                      <Input {...control} inputMode="decimal" className="tabular-nums" value={good} onChange={(e) => setGood(e.target.value.trim())} />
                    )}
                  </Field>
                  <Field label={tx.rejectedIn(r.uomCode)}>
                    {(control) => (
                      <Input {...control} inputMode="decimal" className="tabular-nums" value={reject} onChange={(e) => setReject(e.target.value.trim())} />
                    )}
                  </Field>
                  {rejects ? (
                    <>
                      <Field label={tx.rejectReason} required>
                        {(control) => (
                          <Select {...control} value={reason} onValueChange={setReason} placeholder={tx.chooseTheReason} options={optionsOf(tx.ngReasons)} />
                        )}
                      </Field>
                      <Field label={tx.rejectNote} required={reason === 'OTHER'}>
                        {(control) => <Input {...control} maxLength={500} value={rejectNote} onChange={(e) => setRejectNote(e.target.value)} />}
                      </Field>
                      <NgPlaceField kind="reject" plantId={r.plantId} value={ngLocationId} onValueChange={setNgLocationId} />
                    </>
                  ) : null}
                  <Field label={tx.note} className="col-span-2 max-md:col-span-1">
                    {(control) => <Input {...control} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}
                  </Field>
                </div>
                <div className="mt-4 flex justify-end">
                  <Button
                    variant="primary"
                    onClick={() => {
                      const why = check();
                      setProblem(why);
                      if (!why) setAsk('post');
                    }}
                  >
                    {tx.postResult}
                  </Button>
                </div>
              </CardContent>
            </Card>
          ) : null}
          <Card>
            <CardHeader>
              <CardTitle>{tx.results}</CardTitle>
            </CardHeader>
            <CardContent>
              <DataTable
                label={tx.resultsOf(r.code)}
                columns={columns}
                rows={r.results}
                getRowId={(p) => p.documentId}
                rowLabel={(p) => tx.resultRow(p.code, p.goodQty, p.rejectQty)}
                status="ready"
                sort={[]}
                onSortChange={() => undefined}
                empty={<EmptyState title={tx.nothingRepaired} />}
              />
            </CardContent>
          </Card>
        </div>
        <Card>
          <CardHeader>
            <CardTitle>{tx.reworkOrder}</CardTitle>
          </CardHeader>
          <CardContent>
            <dl className="m-0 grid grid-cols-1 gap-y-1 text-[13.5px]">
              {facts.map((f) => (
                <React.Fragment key={f.label}>
                  <dt className="mt-2 text-ink-2 first:mt-0">{f.label}</dt>
                  <dd className="m-0 text-ink">{f.value}</dd>
                </React.Fragment>
              ))}
            </dl>
          </CardContent>
        </Card>
      </div>

      <ConfirmDialog
        open={ask === 'post'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askPostResult(good || 0, reject || 0, r.uomCode, r.code)}
        description={tx.resultCorrection}
        confirmLabel={tx.postResult}
        onConfirm={async () => {
          try {
            await post();
          } catch (e) {
            setProblem(refusal(e, tx.couldNotPostResult));
          }
          setAsk(null);
        }}
      />
      <ConfirmDialog
        open={ask === 'cancel'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askCancelOrder(r.code)}
        description={tx.cancelOrderNote(formatQty(r.remainingQty, r.uomCode))}
        confirmLabel={tx.cancelOrder}
        tone="danger"
        reason={{ label: tx.reason, minLength: 3 }}
        onConfirm={async (why) => {
          await call(() =>
            api.POST('/production/rework-orders/{order}/actions/cancel', {
              params: { path: { order: id } },
              headers: { 'If-Match': `"${r.version}"` },
              body: { reason: why ?? '' },
            }),
          ).catch((e: unknown) => {
            throw new Error(failureMessage(e, tx.couldNotCancel));
          });
          setAsk(null);
          changed(tx.orderCancelled(r.code));
        }}
      />
    </EnterprisePage>
  );
}
