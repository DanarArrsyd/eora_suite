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
} from '@eora/ui';
import { MasterScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryAll } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { when } from '@/modules/master/version-ui';
import { unitPrecisionError } from '@/modules/materials/resources';
import { NgPlaceField, OriginNote, REASONS, reasonLabel, refusal, scaled, useOrigins } from '@/modules/quality/repair-parts';
import { Quantity } from '@/components/quantity';
import { formatDay, formatQty } from '@/components/format';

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
  goodQty: string;
  rejectQty: string;
  rejectReasonCode: string | null;
  rejectNote: string | null;
  note: string | null;
  postedByName: string | null;
  postedAt: string;
};

type ReworkOrder = Omit<ReworkRow, 'goodQty' | 'rejectQty'> & {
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

export const REWORK_ORDERS: MasterResource<ReworkRow> = {
  id: 'rework-orders',
  resource: 'production.rework_orders',
  permission: { view: VIEW, create: CREATE, label: 'rework orders' },
  title: 'Rework Orders',
  itemLabel: 'rework orders',
  singular: 'rework order',
  createHref: `${BASE}?new=1`,
  openHref: (r) => `${BASE}?order=${r.id}`,
  searchPlaceholder: 'Search order, part or lot…',
  rowLabel: (r) => `${r.code} ${r.itemCode} ${r.lotNo ?? 'no lot'}`,
  defaultSort: [{ id: 'createdAt', desc: true }],
  filters: [
    PLANT_FILTER,
    {
      key: 'status',
      type: 'multiselect',
      source: 'static',
      label: 'Status',
      options: [
        { value: 'OPEN', label: 'Open' },
        { value: 'COMPLETED', label: 'Completed' },
        { value: 'CANCELLED', label: 'Cancelled' },
      ],
    },
  ],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'code', header: 'Order', lead: true, sortable: true, cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'itemName', header: 'Part name', textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'itemCode', header: 'Part no.', sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'lotNo', header: 'Lot', cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : 'No lot') },
    { id: 'status', header: 'Status', sortable: true, critical: true, cell: (r) => <DomainStatusBadge domain="rework" status={r.status} /> },
    { id: 'qty', header: 'Ordered', numeric: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    { id: 'goodQty', header: 'Good', numeric: true, cell: (r) => <Quantity value={r.goodQty} uom={r.uomCode} /> },
    { id: 'rejectQty', header: 'Rejected', numeric: true, cell: (r) => <Quantity value={r.rejectQty} uom={r.uomCode} /> },
    { id: 'remainingQty', header: 'To repair', numeric: true, critical: true, cell: (r) => <Quantity value={r.remainingQty} uom={r.uomCode} /> },
    { id: 'locationCode', header: 'Repair area', cell: (r) => r.locationCode },
    { id: 'origin', header: 'Origin', cell: (r) => (r.customerReturn ? 'Customer return' : 'Production') },
    { id: 'createdAt', header: 'Created', sortable: true, cell: (r) => when(r.createdAt) },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Rework orders are made on their own page.')),
  update: () => Promise.reject(new Error('A rework order is never edited: cancel it and make another.')),
  readOnly: () => 'A rework order is never edited: cancel it and make another.',
};

/** Production → Rework Orders: the list, one order with `?order=<id>`, or the form with `?new=1`. */
export function ReworkOrdersScreen() {
  const params = useSearchParams();
  const id = params?.get('order');
  if (id) return <OrderPage key={id} id={id} />;
  return params?.get('new') ? <NewOrder /> : <MasterScreen config={REWORK_ORDERS} />;
}

function BackButton() {
  const router = useRouter();
  return (
    <Button onClick={() => router.push(BASE)}>
      <ArrowLeft aria-hidden="true" className="size-4" />
      All rework orders
    </Button>
  );
}

function Denied() {
  return (
    <div className="p-6 max-md:p-4">
      <PermissionDeniedState
        title="Rework orders are not available for your roles"
        description="Ask a tenant administrator for a repair, production leader or quality role."
      />
    </div>
  );
}

function NewOrder() {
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

  if (me.isPending) return <LoadingState title="Loading" />;
  if (!canCreate) return <Denied />;

  const line = (stock.data ?? []).find((l) => l.id === lineId);
  const check = (): string | null => {
    if (!line) return 'Choose the goods to repair.';
    if (!/^\d+(\.\d+)?$/.test(qty) || scaled(qty) <= 0n) return 'Enter a quantity above zero.';
    const precision = unitPrecisionError(qty, line.uomCode, line.uomDecimals);
    if (precision) return precision;
    if (scaled(qty) > scaled(line.qty)) return `Only ${formatQty(line.qty, line.uomCode)} waits for repair there.`;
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
      setProblem(refusal(e, 'The rework order could not be made. Try again.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <EnterprisePage title="New rework order" actions={<BackButton />}>
      {problem ? (
        <InlineAlert tone="danger" title="Not created" className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      {stock.isError ? (
        <InlineAlert
          tone="danger"
          title="Goods to repair could not be loaded"
          className="mb-4"
          action={
            <Button size="sm" onClick={() => void stock.refetch()}>
              Try again
            </Button>
          }
        />
      ) : null}
      {line ? <OriginNote origins={origins.data} uom={line.uomCode} verb="Order" /> : null}
      <Card>
        <CardHeader>
          <CardTitle>Repair</CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
            <Field label="Goods to repair" required className="col-span-2 max-md:col-span-1">
              {(control) => (
                <Select
                  {...control}
                  value={lineId}
                  onValueChange={(v) => {
                    setLineId(v);
                    setProblem(null);
                  }}
                  placeholder={
                    stock.isPending
                      ? 'Loading…'
                      : stock.isError
                        ? 'Goods could not be loaded'
                        : stock.data.length === 0
                          ? 'Nothing waits for repair'
                          : 'Choose the part and lot'
                  }
                  options={(stock.data ?? []).map((l) => ({
                    value: l.id,
                    label: `${l.itemCode} · ${l.itemName} · ${l.lotNo ?? 'no lot'} · ${l.plantCode} / ${l.locationCode} · ${formatQty(l.qty, l.uomCode)}`,
                  }))}
                />
              )}
            </Field>
            <Field label={line ? `Quantity (${line.uomCode})` : 'Quantity'} required>
              {(control) => <Input {...control} inputMode="decimal" className="tabular-nums" value={qty} onChange={(e) => setQty(e.target.value.trim())} />}
            </Field>
            <Field label="Note" className="col-span-2 max-md:col-span-1">
              {(control) => <Textarea {...control} rows={2} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}
            </Field>
          </div>
          <div className="mt-4 flex justify-end">
            <Button variant="primary" disabled={saving} onClick={() => void save()}>
              Create rework order
            </Button>
          </div>
        </CardContent>
      </Card>
    </EnterprisePage>
  );
}

function OrderPage({ id }: { id: string }) {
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

  if (me.isPending || (canView && order.isPending)) return <LoadingState title="Loading rework order" />;
  if (!canView) return <Denied />;
  const r = order.data;
  if (!r) {
    const missing = order.error instanceof ApiError && order.error.status === 404;
    return (
      <div className="p-6 max-md:p-4">
        {missing ? (
          <EmptyState
            title="Rework order not found in your plants"
            action={
              <Button size="sm" onClick={() => router.push(BASE)}>
                Back to rework orders
              </Button>
            }
          />
        ) : (
          <ErrorState
            title="The rework order could not be loaded"
            description="Check your connection and try again."
            action={
              <Button size="sm" onClick={() => void order.refetch()}>
                Try again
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
      ['Good', good],
      ['Rejected', reject],
    ] as const) {
      if (!v) continue;
      if (!/^\d+(\.\d+)?$/.test(v)) return `${label}: enter a quantity in ${r.uomCode}.`;
      const precision = unitPrecisionError(v, r.uomCode, r.uomDecimals);
      if (precision) return `${label}: ${precision}`;
      total += scaled(v);
    }
    if (total <= 0n) return 'Enter what was repaired: good, rejected or both.';
    if (total > scaled(r.remainingQty)) return `Only ${formatQty(r.remainingQty, r.uomCode)} of this order is left to repair.`;
    if (rejects && !reason) return 'Choose why the pieces are rejected.';
    if (rejects && reason === 'OTHER' && rejectNote.trim().length < 3) return 'Explain the rejected pieces when the reason is Other.';
    if (rejects && rejectNote.trim() !== '' && rejectNote.trim().length < 3) return 'Explain the rejected pieces in at least 3 characters, or leave it empty.';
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
        ? `${posted.data.docNo} was already posted; nothing new was posted`
        : `${posted.data.docNo} posted${toQc ? '; the good pieces wait for the final QC' : ''}`,
    );
  };

  const columns: EoraColumn<Result>[] = [
    { id: 'code', header: 'Result', lead: true, cell: (p) => <span className="font-mono">{p.code}</span>, sub: (p) => formatDay(p.productionDate) },
    { id: 'goodQty', header: 'Good', numeric: true, critical: true, cell: (p) => <Quantity value={p.goodQty} uom={r.uomCode} /> },
    { id: 'rejectQty', header: 'Rejected', numeric: true, critical: true, cell: (p) => <Quantity value={p.rejectQty} uom={r.uomCode} /> },
    {
      id: 'reason',
      header: 'Reject reason',
      cell: (p) => (p.rejectReasonCode ? `${reasonLabel(p.rejectReasonCode)}${p.rejectNote ? `: ${p.rejectNote}` : ''}` : '—'),
    },
    { id: 'postedBy', header: 'Posted by', cell: (p) => p.postedByName ?? '—', title: (p) => when(p.postedAt) },
    { id: 'status', header: 'Status', cell: (p) => <DomainStatusBadge domain="document" status={p.status} /> },
  ];
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: 'Part', value: `${r.itemCode} · ${r.itemName}` },
    { label: 'Lot', value: r.lotNo ?? 'No lot' },
    { label: 'Repair area', value: `${r.plantCode} / ${r.locationCode}` },
    { label: 'Origin', value: r.customerReturn ? 'Customer return: a second person approves its release after QC' : 'Production' },
    { label: 'Ordered', value: formatQty(r.qty, r.uomCode) },
    { label: 'Repaired so far', value: formatQty(r.postedQty, r.uomCode) },
    ...(open ? [{ label: 'Left to repair', value: <span className="font-semibold tabular-nums">{formatQty(r.remainingQty, r.uomCode)}</span> }] : []),
    { label: 'Created', value: `${when(r.createdAt)}${r.createdByName ? ` · ${r.createdByName}` : ''}` },
    ...(r.note ? [{ label: 'Note', value: r.note }] : []),
    ...(r.cancelReason
      ? [
          { label: 'Cancelled', value: `${when(r.cancelledAt)}${r.cancelledByName ? ` · ${r.cancelledByName}` : ''}` },
          { label: 'Cancelled because', value: r.cancelReason },
        ]
      : []),
  ];

  return (
    <EnterprisePage
      title={r.code}
      description={`${r.itemCode} · ${r.lotNo ?? 'no lot'}`}
      meta={<DomainStatusBadge domain="rework" status={r.status} />}
      actions={
        <div className="flex flex-wrap gap-2">
          <BackButton />
          {open && permissions.includes(CREATE) ? (
            <Button variant="danger-outline" onClick={() => setAsk('cancel')}>
              Cancel order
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
              Dismiss
            </Button>
          }
        />
      ) : null}
      {problem ? (
        <InlineAlert tone="danger" title="Not posted" className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_320px] gap-4 max-lg:grid-cols-1">
        <div className="flex min-w-0 flex-col gap-4">
          {canPost ? (
            <Card>
              <CardHeader>
                <CardTitle>Post repair result</CardTitle>
              </CardHeader>
              <CardContent>
                <p className="m-0 mb-3 text-[13px] text-ink-2">Good pieces wait for the final QC. What you do not enter stays to repair.</p>
                <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
                  <Field label={`Good (${r.uomCode})`}>
                    {(control) => (
                      <Input {...control} inputMode="decimal" className="tabular-nums" value={good} onChange={(e) => setGood(e.target.value.trim())} />
                    )}
                  </Field>
                  <Field label={`Rejected (${r.uomCode})`}>
                    {(control) => (
                      <Input {...control} inputMode="decimal" className="tabular-nums" value={reject} onChange={(e) => setReject(e.target.value.trim())} />
                    )}
                  </Field>
                  {rejects ? (
                    <>
                      <Field label="Reject reason" required>
                        {(control) => <Select {...control} value={reason} onValueChange={setReason} placeholder="Choose the reason" options={REASONS} />}
                      </Field>
                      <Field label="Reject note" required={reason === 'OTHER'}>
                        {(control) => <Input {...control} maxLength={500} value={rejectNote} onChange={(e) => setRejectNote(e.target.value)} />}
                      </Field>
                      <NgPlaceField kind="reject" plantId={r.plantId} value={ngLocationId} onValueChange={setNgLocationId} />
                    </>
                  ) : null}
                  <Field label="Note" className="col-span-2 max-md:col-span-1">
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
                    Post result
                  </Button>
                </div>
              </CardContent>
            </Card>
          ) : null}
          <Card>
            <CardHeader>
              <CardTitle>Results</CardTitle>
            </CardHeader>
            <CardContent>
              <DataTable
                label={`Results of ${r.code}`}
                columns={columns}
                rows={r.results}
                getRowId={(p) => p.documentId}
                rowLabel={(p) => `${p.code} good ${p.goodQty} rejected ${p.rejectQty}`}
                status="ready"
                sort={[]}
                onSortChange={() => undefined}
                empty={<EmptyState title="Nothing repaired yet" />}
              />
            </CardContent>
          </Card>
        </div>
        <Card>
          <CardHeader>
            <CardTitle>Rework order</CardTitle>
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
        title={`Post good ${good || 0}, rejected ${reject || 0} ${r.uomCode} for ${r.code}?`}
        description="A posted result is corrected only by its reversal."
        confirmLabel="Post result"
        onConfirm={async () => {
          try {
            await post();
          } catch (e) {
            setProblem(refusal(e, 'The result could not be posted. Try again.'));
          }
          setAsk(null);
        }}
      />
      <ConfirmDialog
        open={ask === 'cancel'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Cancel ${r.code}?`}
        description={`${formatQty(r.remainingQty, r.uomCode)} stays in the repair area without an order. Results already posted stay.`}
        confirmLabel="Cancel order"
        tone="danger"
        reason={{ label: 'Reason', minLength: 3 }}
        onConfirm={async (why) => {
          await call(() =>
            api.POST('/production/rework-orders/{order}/actions/cancel', {
              params: { path: { order: id } },
              headers: { 'If-Match': `"${r.version}"` },
              body: { reason: why ?? '' },
            }),
          ).catch((e: unknown) => {
            throw new Error(failureMessage(e, 'The rework order could not be cancelled.'));
          });
          setAsk(null);
          changed(`${r.code} cancelled`);
        }}
      />
    </EnterprisePage>
  );
}
