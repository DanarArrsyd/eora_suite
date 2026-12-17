'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { ConfirmDialog, DomainStatusBadge, EnterprisePage } from '@eora/features/patterns';
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  DatePicker,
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
import { formatDay, formatQty } from '@/components/format';
import { useSelfApproval } from '@/modules/admin/self-approval';

/*
 * A10 PR-1 (doc 45 §3.1–§3.4a, D-152): Delivery → Customer Returns on the live API. Goods of one shipment come back from
 * the customer, held at QC with their lot; the kanban stays fulfilled and a replacement obligation opens. Delivery or
 * planning changes its need date or asks to cancel it; a second person decides the cancellation (R-5).
 */

type IsoDate = `${number}-${number}-${number}`;

type ObligationStatus = 'OPEN' | 'PARTIALLY_REPLACED' | 'REPLACED' | 'CANCELLED' | 'VOIDED';

type ReturnRow = {
  id: string;
  code: string;
  version: number;
  status: 'POSTED' | 'REVERSED';
  plantCode: string;
  customerCode: string;
  customerName: string;
  shipmentCode: string;
  itemCode: string;
  itemName: string;
  qty: string;
  uomCode: string;
  reasonCode: string;
  reasonNote: string | null;
  customerDocNo: string | null;
  obligationStatus: ObligationStatus | null;
  needDate: string | null;
  postedByName: string | null;
  postedAt: string;
};

type Obligation = {
  id: string;
  status: ObligationStatus;
  qty: string;
  replacedQty: string;
  needDate: string;
  version: number;
  cancelReason: string | null;
  cancelRequestedById: string | null;
  cancelRequestedByName: string | null;
  cancelRequestedAt: string | null;
  cancelDecidedByName: string | null;
  cancelDecidedAt: string | null;
};

type ReturnDetail = {
  id: string;
  code: string;
  status: 'POSTED' | 'REVERSED';
  plantCode: string;
  customerCode: string;
  customerName: string;
  shipmentCode: string;
  itemCode: string;
  itemName: string;
  uomCode: string;
  reasonCode: string;
  reasonNote: string | null;
  customerDocNo: string | null;
  note: string | null;
  postedAt: string;
  postedByName: string | null;
  lines: { lotId: string | null; lotNo: string | null; locationCode: string; qty: string }[];
  obligation: Obligation | null;
};

type Returnable = {
  itemId: string;
  itemCode: string;
  itemName: string;
  lotId: string | null;
  lotNo: string | null;
  uomCode: string;
  uomDecimals: number;
  shippedQty: string;
  returnedQty: string;
  returnableQty: string;
};

const BASE = '/delivery/customer-returns';

export const REASONS = [
  { value: 'RUST', label: 'Rust' },
  { value: 'DENT', label: 'Dent / deformed' },
  { value: 'DIMENSION', label: 'Dimension / spec' },
  { value: 'SURFACE', label: 'Surface defect' },
  { value: 'WRONG_ITEM', label: 'Wrong item' },
  { value: 'QTY_DIFF', label: 'Quantity difference' },
  { value: 'OTHER', label: 'Other' },
];
const reasonLabel = (code: string) => REASONS.find((r) => r.value === code)?.label ?? code;

const OBLIGATION: Record<ObligationStatus, { label: string; tone: 'info' | 'warning' | 'success' | 'neutral' }> = {
  OPEN: { label: 'Open', tone: 'warning' },
  PARTIALLY_REPLACED: { label: 'Partially replaced', tone: 'info' },
  REPLACED: { label: 'Replaced', tone: 'success' },
  CANCELLED: { label: 'Cancelled', tone: 'neutral' },
  VOIDED: { label: 'Voided', tone: 'neutral' },
};
const obligationBadge = (s: ObligationStatus | null) => (s ? <Badge tone={OBLIGATION[s].tone}>{OBLIGATION[s].label}</Badge> : '—');

/** A quantity as an integer at the ledger's scale (numeric 20,6): comparisons without float drift. */
const scaled = (qty: string): bigint => {
  const [whole = '0', fraction = ''] = qty.split('.');
  return BigInt(whole + fraction.padEnd(6, '0').slice(0, 6));
};
const ifMatch = (version: number) => ({ 'If-Match': `"${version}"` });

export const CUSTOMER_RETURNS: MasterResource<ReturnRow> = {
  id: 'customer-returns',
  resource: 'delivery.customer_returns',
  permission: { view: 'delivery.customer_return.view', create: 'delivery.customer_return.post', label: 'customer returns' },
  title: 'Customer Returns',
  itemLabel: 'returns',
  singular: 'return',
  createLabel: 'Receive return',
  createHref: `${BASE}?new=1`,
  openHref: (r) => `${BASE}?return=${r.id}`,
  searchPlaceholder: 'Search return or item…',
  rowLabel: (r) => `${r.code} ${r.itemCode}`,
  defaultSort: [{ id: 'postedAt', desc: true }],
  filters: [
    PLANT_FILTER,
    {
      key: 'obligationStatus',
      type: 'multiselect',
      source: 'static',
      label: 'Replacement',
      options: (Object.keys(OBLIGATION) as ObligationStatus[]).map((k) => ({ value: k, label: OBLIGATION[k].label })),
    },
    { key: 'reasonCode', type: 'multiselect', source: 'static', label: 'Reason', options: REASONS },
  ],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'postedAt', header: 'Received', lead: true, sortable: true, cell: (r) => when(r.postedAt) },
    { id: 'code', header: 'Return', cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'customerCode', header: 'Customer', cell: (r) => r.customerCode },
    { id: 'shipmentCode', header: 'Shipment', cell: (r) => <span className="font-mono">{r.shipmentCode}</span> },
    { id: 'itemName', header: 'Item name', textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'itemCode', header: 'Item code', sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'qty', header: 'Returned', numeric: true, cell: (r) => formatQty(r.qty, r.uomCode) },
    { id: 'reasonCode', header: 'Reason', cell: (r) => reasonLabel(r.reasonCode), title: (r) => r.reasonNote ?? undefined },
    { id: 'obligationStatus', header: 'Replacement', cell: (r) => obligationBadge(r.obligationStatus) },
    { id: 'needDate', header: 'Replace by', sortable: true, cell: (r) => (r.needDate ? formatDay(r.needDate) : '—') },
    { id: 'status', header: 'Status', cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Returns are received on their own page.')),
  update: () => Promise.reject(new Error('A posted return is corrected by its reversal.')),
  readOnly: () => 'A posted return is corrected by its reversal.',
};

/** Delivery → Customer Returns: the list, a return with `?return=<id>`, or the receive page with `?new=1`. */
export function CustomerReturnsScreen() {
  const params = useSearchParams();
  const id = params?.get('return');
  if (id) return <ReturnPage id={id} />;
  return params?.get('new') ? <ReceivePage /> : <MasterScreen config={CUSTOMER_RETURNS} />;
}

function refusal(e: unknown, fallback: string): string {
  if (e instanceof ApiError) {
    const errors = (e.problem as { errors?: Record<string, string[]> } | undefined)?.errors;
    const first = errors ? Object.values(errors)[0]?.[0] : undefined;
    if (first) return first;
  }
  return failureMessage(e, fallback);
}

function ReceivePage() {
  const me = useMe();
  const canPost = (me.data?.permissions ?? []).includes('delivery.customer_return.post');
  const router = useRouter();
  const client = useQueryClient();
  const [customerId, setCustomerId] = React.useState('');
  const [shipmentId, setShipmentId] = React.useState('');
  const [itemId, setItemId] = React.useState('');
  const [qty, setQty] = React.useState<Record<string, string>>({});
  const [reason, setReason] = React.useState('');
  const [reasonNote, setReasonNote] = React.useState('');
  const [customerDocNo, setCustomerDocNo] = React.useState('');
  const [needDate, setNeedDate] = React.useState<IsoDate | ''>('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [confirming, setConfirming] = React.useState(false);
  // one key per return attempt: a retried post replays instead of receiving twice (ADR-0014)
  const key = React.useRef(`crt-${crypto.randomUUID()}`);

  const customers = useQuery({
    queryKey: ['master', 'core.customers', 'active'],
    queryFn: ({ signal }) => queryAll<{ id: string; code: string; name: string }>('core.customers', { status: 'ACTIVE' }, signal, 'code'),
    enabled: canPost,
  });
  const shipments = useQuery({
    queryKey: ['master', 'delivery.shipments', 'posted', customerId],
    queryFn: ({ signal }) =>
      queryAll<{ id: string; code: string; postedAt: string; shipped: string | null }>('delivery.shipments', { customerId, status: 'POSTED' }, signal, 'code'),
    enabled: canPost && !!customerId,
  });
  const returnable = useQuery({
    queryKey: ['master', 'delivery.returnable', shipmentId],
    queryFn: async () =>
      (await call(() => api.GET('/delivery/shipments/{shipment}/returnable', { params: { path: { shipment: shipmentId } } }))) as unknown as {
        data: { lines: Returnable[] };
      },
    enabled: canPost && !!shipmentId,
  });

  if (me.isPending) return <LoadingState title="Loading" />;
  if (!canPost) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState
          title="Customer returns are not available for your roles"
          description="Ask a tenant administrator for a delivery or FG warehouse role."
        />
      </div>
    );
  }

  const lines = returnable.data?.data.lines ?? [];
  const items = Array.from(new Map(lines.map((l) => [l.itemId, l])).values());
  const lots = lines.filter((l) => l.itemId === itemId);
  const lotKey = (l: Returnable) => l.lotId ?? '';
  const chosen = lots.filter((l) => (qty[lotKey(l)] ?? '') !== '');
  const item = items.find((i) => i.itemId === itemId);
  const total = chosen.reduce((sum, l) => sum + Number(qty[lotKey(l)]), 0);
  const check = (): string | null => {
    if (!shipmentId) return 'Choose the shipment the goods came from.';
    if (!itemId) return 'Choose the returned item.';
    if (chosen.length === 0) return 'Enter the returned quantity of at least one lot.';
    for (const l of chosen) {
      const q = qty[lotKey(l)]!;
      const name = l.lotNo ?? 'no lot';
      if (!/^\d+(\.\d+)?$/.test(q) || scaled(q) <= 0n) return `${name}: enter a quantity above zero.`;
      const precision = unitPrecisionError(q, l.uomCode, l.uomDecimals);
      if (precision) return `${name}: ${precision}`;
      if (scaled(q) > scaled(l.returnableQty)) return `${name}: at most ${formatQty(l.returnableQty, l.uomCode)} can still come back from this shipment.`;
    }
    if (!reason) return 'Choose the reason.';
    if (reason === 'OTHER' && reasonNote.trim().length < 3) return 'Explain it when the reason is Other.';
    return null;
  };
  const post = async () => {
    const r = (await call(() =>
      api.POST('/delivery/customer-returns', {
        params: { header: { 'Idempotency-Key': key.current } },
        body: {
          shipmentId,
          itemId,
          reasonCode: reason as 'RUST',
          reasonNote: reasonNote.trim() || null,
          customerDocNo: customerDocNo.trim() || null,
          needDate: needDate || null,
          lines: chosen.map((l) => ({ lotId: l.lotId, qty: qty[lotKey(l)]! })),
        },
      }),
    )) as unknown as { data: { documentId: string } };
    key.current = `crt-${crypto.randomUUID()}`;
    void client.invalidateQueries({ queryKey: ['master'] });
    router.push(`${BASE}?return=${r.data.documentId}`);
  };

  return (
    <EnterprisePage
      title="Receive return"
      actions={
        <Button onClick={() => router.push(BASE)}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          All returns
        </Button>
      }
    >
      {problem ? (
        <InlineAlert tone="danger" title="Not received" className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      <Card className="mb-4">
        <CardHeader>
          <CardTitle>Return</CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
            <Field label="Customer" required>
              {(control) => (
                <Select
                  {...control}
                  value={customerId}
                  onValueChange={(v) => {
                    setCustomerId(v);
                    setShipmentId('');
                    setItemId('');
                    setQty({});
                  }}
                  placeholder={customers.isPending ? 'Loading…' : 'Choose a customer'}
                  options={(customers.data ?? []).map((c) => ({ value: c.id, label: `${c.code} · ${c.name}` }))}
                />
              )}
            </Field>
            <Field label="Shipment" required>
              {(control) => (
                <Select
                  {...control}
                  value={shipmentId}
                  disabled={!customerId}
                  onValueChange={(v) => {
                    setShipmentId(v);
                    setItemId('');
                    setQty({});
                  }}
                  placeholder={!customerId ? 'Choose the customer first' : shipments.isPending ? 'Loading…' : 'Choose a shipment'}
                  options={(shipments.data ?? []).map((s) => ({ value: s.id, label: `${s.code} · ${formatDay(s.postedAt.slice(0, 10))}` }))}
                />
              )}
            </Field>
            <Field label="Item" required>
              {(control) => (
                <Select
                  {...control}
                  value={itemId}
                  disabled={!shipmentId}
                  onValueChange={(v) => {
                    setItemId(v);
                    setQty({});
                  }}
                  placeholder={!shipmentId ? 'Choose the shipment first' : returnable.isPending ? 'Loading…' : 'Choose the item'}
                  options={items.map((i) => ({ value: i.itemId, label: `${i.itemCode} · ${i.itemName}` }))}
                />
              )}
            </Field>
            <Field label="Reason" required>
              {(control) => <Select {...control} value={reason} onValueChange={setReason} placeholder="Choose the reason" options={REASONS} />}
            </Field>
            <Field label="Reason note" required={reason === 'OTHER'} className="col-span-2 max-md:col-span-1">
              {(control) => <Textarea {...control} rows={2} maxLength={500} value={reasonNote} onChange={(e) => setReasonNote(e.target.value)} />}
            </Field>
            <Field label="Customer document">
              {(control) => <Input {...control} maxLength={60} value={customerDocNo} onChange={(e) => setCustomerDocNo(e.target.value)} />}
            </Field>
            <div className="flex flex-col gap-1.5">
              <span aria-hidden="true" className="text-[13px] font-medium text-ink">
                Replace by
              </span>
              <DatePicker label="Replace by" value={needDate} onChange={(v) => setNeedDate(v as IsoDate | '')} placeholder="Today" />
            </div>
          </div>
        </CardContent>
      </Card>

      {itemId ? (
        <Card>
          <CardHeader>
            <CardTitle>Returned lots of {item?.itemCode}</CardTitle>
          </CardHeader>
          <CardContent>
            {lots.length === 0 ? (
              <EmptyState title="This shipment delivered nothing more of this item" />
            ) : (
              <ul className="m-0 flex list-none flex-col divide-y divide-line p-0">
                {lots.map((l) => (
                  <li key={lotKey(l)} className="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_160px] items-center gap-3 py-3 first:pt-0 max-md:grid-cols-1">
                    <span className="font-mono text-[13.5px] text-ink">{l.lotNo ?? 'no lot'}</span>
                    <span className="text-[13px] text-ink-2 tabular-nums">
                      {formatQty(l.shippedQty, l.uomCode)} shipped · {formatQty(l.returnableQty, l.uomCode)} returnable
                    </span>
                    <Field label={`Returned (${l.uomCode})`}>
                      {(control) => (
                        <Input
                          {...control}
                          aria-label={`Returned of lot ${l.lotNo ?? 'no lot'} (${l.uomCode})`}
                          inputMode="decimal"
                          className="tabular-nums"
                          value={qty[lotKey(l)] ?? ''}
                          onChange={(e) => setQty({ ...qty, [lotKey(l)]: e.target.value.trim() })}
                        />
                      )}
                    </Field>
                  </li>
                ))}
              </ul>
            )}
            <div className="mt-4 flex justify-end">
              <Button
                variant="primary"
                disabled={lots.length === 0}
                onClick={() => {
                  const why = check();
                  setProblem(why);
                  if (!why) setConfirming(true);
                }}
              >
                Receive return
              </Button>
            </div>
          </CardContent>
        </Card>
      ) : null}

      <ConfirmDialog
        open={confirming}
        onOpenChange={(v) => (v ? undefined : setConfirming(false))}
        title={`Receive ${total} ${item?.uomCode ?? ''} of ${item?.itemCode ?? 'the item'} back on hold?`}
        description="It waits at QC on hold; a replacement obligation opens."
        confirmLabel="Receive return"
        onConfirm={async () => {
          try {
            await post();
          } catch (e) {
            setProblem(refusal(e, 'The return could not be posted.'));
          }
          setConfirming(false);
        }}
      />
    </EnterprisePage>
  );
}

function ReturnPage({ id }: { id: string }) {
  const me = useMe();
  // D-167: the Supervisor in single-operator mode decides their own request too
  const selfOk = useSelfApproval();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('delivery.customer_return.view');
  const canChange = permissions.includes('delivery.replacement.create');
  const canShip = permissions.includes('delivery.shipment.view');
  const canDecide = permissions.includes('delivery.replacement.approve');
  const router = useRouter();
  const client = useQueryClient();
  const [needDate, setNeedDate] = React.useState<IsoDate | ''>('');
  const [reason, setReason] = React.useState('');
  const [action, setAction] = React.useState<'date' | 'ask' | 'approve' | 'reject' | null>(null);
  const [problem, setProblem] = React.useState<string | null>(null);
  const query = useQuery({
    queryKey: ['master', 'delivery.customer_returns', 'one', id],
    queryFn: async () =>
      (await call(() => api.GET('/delivery/customer-returns/{return}', { params: { path: { return: id } } }))) as unknown as { data: ReturnDetail },
    enabled: canView,
    retry: false,
  });
  const r = query.data?.data;

  if (me.isPending || (canView && query.isPending)) return <LoadingState title="Loading return" />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title="Customer returns are not available for your roles" description="Ask a tenant administrator for a delivery role." />
      </div>
    );
  }
  if (!r) {
    return (
      <div className="p-6 max-md:p-4">
        {query.error instanceof ApiError && [403, 404].includes(query.error.status) ? (
          <EmptyState
            title="Return not found in your plants"
            action={
              <Button size="sm" onClick={() => router.push(BASE)}>
                Back to returns
              </Button>
            }
          />
        ) : (
          <ErrorState
            title="The return could not be loaded"
            description="Check your connection and try again."
            action={
              <Button size="sm" onClick={() => void query.refetch()}>
                Try again
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const o = r.obligation;
  const asked = o?.cancelRequestedById !== null && o?.cancelRequestedById !== undefined;
  const mine = asked && o?.cancelRequestedById === me.data?.user?.id;
  const open = o?.status === 'OPEN';
  const run = async (what: NonNullable<typeof action>) => {
    if (!o) return;
    const path = { params: { path: { obligation: o.id } }, headers: ifMatch(o.version) };
    try {
      if (what === 'date') await call(() => api.PATCH('/delivery/replacement-obligations/{obligation}', { ...path, body: { needDate: needDate as string } }));
      if (what === 'ask')
        await call(() => api.POST('/delivery/replacement-obligations/{obligation}/actions/request-cancel', { ...path, body: { reason: reason.trim() } }));
      if (what === 'approve') await call(() => api.POST('/delivery/replacement-obligations/{obligation}/actions/approve-cancel', path));
      if (what === 'reject')
        await call(() => api.POST('/delivery/replacement-obligations/{obligation}/actions/reject-cancel', { ...path, body: { reason: reason.trim() } }));
      setProblem(null);
      setReason('');
      setNeedDate('');
      void client.invalidateQueries({ queryKey: ['master'] });
    } catch (e) {
      setProblem(refusal(e, 'The obligation could not be changed.'));
    }
    setAction(null);
  };

  return (
    <EnterprisePage
      title={r.code}
      description={`${r.customerCode} · ${r.shipmentCode} · ${r.itemCode}`}
      meta={<DomainStatusBadge domain="document" status={r.status} />}
      actions={
        <Button onClick={() => router.push(BASE)}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          All returns
        </Button>
      }
    >
      {problem ? (
        <InlineAlert tone="danger" title="Not changed" className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      <Card className="mb-4">
        <CardHeader>
          <CardTitle>Returned goods</CardTitle>
        </CardHeader>
        <CardContent>
          <dl className="m-0 grid grid-cols-[180px_minmax(0,1fr)] gap-x-4 gap-y-2 text-[13.5px] max-md:grid-cols-1">
            <dt className="text-ink-2">Customer</dt>
            <dd className="m-0">{`${r.customerCode} · ${r.customerName}`}</dd>
            <dt className="text-ink-2">Item</dt>
            <dd className="m-0">{`${r.itemCode} · ${r.itemName}`}</dd>
            <dt className="text-ink-2">Reason</dt>
            <dd className="m-0">{reasonLabel(r.reasonCode) + (r.reasonNote ? ` — ${r.reasonNote}` : '')}</dd>
            <dt className="text-ink-2">Customer document</dt>
            <dd className="m-0">{r.customerDocNo ?? '—'}</dd>
            <dt className="text-ink-2">Received</dt>
            <dd className="m-0">{`${when(r.postedAt)}${r.postedByName ? ` by ${r.postedByName}` : ''}`}</dd>
          </dl>
          <div className="mt-4 overflow-x-auto" tabIndex={0} role="region" aria-label="Returned lots table">
            <table className="w-full border-collapse text-[13.5px]" aria-label="Returned lots">
              <thead>
                <tr className="border-b border-line text-left text-ink-2">
                  <th className="px-2 py-2 font-medium">Lot</th>
                  <th className="px-2 py-2 font-medium">Held at</th>
                  <th className="px-2 py-2 text-right font-medium">Quantity</th>
                </tr>
              </thead>
              <tbody>
                {r.lines.map((l, i) => (
                  <tr key={i} className="border-b border-line">
                    <td className="px-2 py-2 font-mono">{l.lotNo ?? 'no lot'}</td>
                    <td className="px-2 py-2">{l.locationCode}</td>
                    <td className="px-2 py-2 text-right tabular-nums">{formatQty(l.qty, r.uomCode)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>

      {o ? (
        <Card>
          <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
            <CardTitle>Replacement</CardTitle>
            <div className="flex flex-wrap items-center gap-2">
              {obligationBadge(o.status)}
              {canShip && !asked && (o.status === 'OPEN' || o.status === 'PARTIALLY_REPLACED') ? (
                <Button size="sm" onClick={() => router.push(`/delivery/allocation-pick?replacement=${o.id}`)}>
                  Allocate & pick
                </Button>
              ) : null}
            </div>
          </CardHeader>
          <CardContent>
            <dl className="m-0 grid grid-cols-[180px_minmax(0,1fr)] gap-x-4 gap-y-2 text-[13.5px] max-md:grid-cols-1">
              <dt className="text-ink-2">Owed</dt>
              <dd className="m-0 tabular-nums">{formatQty(o.qty, r.uomCode)}</dd>
              <dt className="text-ink-2">Replaced</dt>
              <dd className="m-0 tabular-nums">{formatQty(o.replacedQty, r.uomCode)}</dd>
              <dt className="text-ink-2">Replace by</dt>
              <dd className="m-0">{formatDay(o.needDate)}</dd>
              {asked ? (
                <>
                  <dt className="text-ink-2">Cancellation asked</dt>
                  <dd className="m-0">{`${o.cancelReason ?? ''} — ${o.cancelRequestedByName ?? ''}`}</dd>
                </>
              ) : null}
              {o.status === 'CANCELLED' ? (
                <>
                  <dt className="text-ink-2">Cancelled by</dt>
                  <dd className="m-0">{o.cancelDecidedByName ?? '—'}</dd>
                </>
              ) : null}
            </dl>
            {open && canChange ? (
              <div className="mt-4 grid grid-cols-[220px_auto] items-end gap-3 max-md:grid-cols-1">
                <div className="flex flex-col gap-1.5">
                  <span aria-hidden="true" className="text-[13px] font-medium text-ink">
                    New replace-by date
                  </span>
                  <DatePicker label="New replace-by date" value={needDate} onChange={(v) => setNeedDate(v as IsoDate | '')} />
                </div>
                <div>
                  <Button disabled={!needDate} onClick={() => setAction('date')}>
                    Change date
                  </Button>
                </div>
              </div>
            ) : null}
            {open && ((canChange && !asked) || (canDecide && asked && (!mine || selfOk))) ? (
              <Field label={asked ? 'Reason to refuse' : 'Reason to cancel'} className="mt-4">
                {(control) => <Textarea {...control} rows={2} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />}
              </Field>
            ) : null}
            <div className="mt-3 flex flex-wrap justify-end gap-2">
              {open && canChange && !asked ? (
                <Button variant="danger-outline" disabled={reason.trim().length < 3} onClick={() => setAction('ask')}>
                  Ask to cancel
                </Button>
              ) : null}
              {open && canDecide && asked && (!mine || selfOk) ? (
                <>
                  <Button variant="danger-outline" disabled={reason.trim().length < 3} onClick={() => setAction('reject')}>
                    Refuse cancellation
                  </Button>
                  <Button variant="primary" onClick={() => setAction('approve')}>
                    Cancel obligation
                  </Button>
                </>
              ) : null}
            </div>
          </CardContent>
        </Card>
      ) : null}

      <ConfirmDialog
        open={action !== null}
        onOpenChange={(v) => (v ? undefined : setAction(null))}
        title={
          action === 'date'
            ? `Replace ${r.code} by ${needDate ? formatDay(needDate) : ''}?`
            : action === 'ask'
              ? `Ask to cancel the replacement of ${r.code}?`
              : action === 'approve'
                ? `Cancel the replacement of ${r.code}?`
                : `Refuse to cancel the replacement of ${r.code}?`
        }
        description={action === 'approve' ? 'Nothing more is owed to the customer for this return.' : 'The obligation keeps its history.'}
        confirmLabel={action === 'date' ? 'Change date' : action === 'ask' ? 'Ask to cancel' : action === 'approve' ? 'Cancel obligation' : 'Refuse'}
        tone={action === 'approve' || action === 'ask' ? 'danger' : undefined}
        onConfirm={() => run(action!)}
      />
    </EnterprisePage>
  );
}
