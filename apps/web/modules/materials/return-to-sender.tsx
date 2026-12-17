'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { ConfirmDialog, DomainStatusBadge, EnterprisePage, STATUS_CATALOGUE } from '@eora/features/patterns';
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
import { REASONS } from '@/modules/delivery/customer-returns';
import { MasterScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryAll, querySource } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { ApprovalPanel, when } from '@/modules/master/version-ui';
import { formatDay, formatQty } from '@/components/format';
import { unitPrecisionError } from './resources';
import { useSelfApproval } from '@/modules/admin/self-approval';

/*
 * A10 PR-4 (doc 45 §3.5, D-152 R-6): Materials → Return to Sender on the live API. The materials PIC asks to send defective
 * raw material back; the lot decides to whom (its owner customer, or the supplier of its receipt). Inventory control posts
 * or rejects the request on its page; nothing moves before that.
 */

type StockStatus = 'UNRESTRICTED' | 'BLOCKED';

type ReturnRow = {
  id: string;
  code: string;
  version: number;
  status: 'SUBMITTED' | 'REJECTED' | 'POSTED' | 'REVERSED';
  plantCode: string;
  effectiveDate: string;
  senderKind: 'supplier' | 'customer';
  senderCode: string;
  senderName: string;
  receiptCode: string | null;
  reasonCode: string;
  note: string | null;
  itemCode: string;
  itemName: string;
  lotNo: string | null;
  supplierLotNo: string | null;
  locationCode: string;
  stockStatus: StockStatus;
  qty: string;
  uomCode: string;
  requestedById: string;
  requestedByName: string | null;
  submittedAt: string;
  decidedByName: string | null;
  decidedAt: string | null;
  rejectReason: string | null;
};

type StockLine = {
  id: string;
  plantCode: string;
  locationCode: string;
  itemCode: string;
  lotNo: string | null;
  stockStatus: StockStatus;
  qty: string;
  uomCode: string;
  uomDecimals: number;
};

type Origin = { to: { kind: 'supplier' | 'customer'; id: string; code: string; name: string } | null; receiptDocNo: string | null };

const BASE = '/materials/return-to-sender';
const VIEW = 'materials.return_to_sender.view';
const CREATE = 'materials.return_to_sender.create';
const APPROVE = 'materials.return_to_sender.approve';
const reasonLabel = (code: string) => REASONS.find((r) => r.value === code)?.label ?? code;
const statusLabel = (s: StockStatus) => STATUS_CATALOGUE.stock[s]?.label ?? s;

export const RETURNS_TO_SENDER: MasterResource<ReturnRow> = {
  id: 'return-to-sender',
  resource: 'materials.returns_to_sender',
  permission: { view: VIEW, create: CREATE, label: 'returns to sender', alsoView: [APPROVE] },
  title: 'Return to Sender',
  itemLabel: 'returns',
  singular: 'return',
  createLabel: 'New return',
  createHref: `${BASE}?new=1`,
  openHref: (r) => `${BASE}?request=${r.id}`,
  searchPlaceholder: 'Search return or item…',
  rowLabel: (r) => `${r.code ?? 'return request'} ${r.itemCode} ${r.lotNo ?? 'no lot'}`,
  defaultSort: [{ id: 'submittedAt', desc: true }],
  filters: [
    PLANT_FILTER,
    {
      key: 'status',
      type: 'multiselect',
      source: 'static',
      label: 'Status',
      options: [
        { value: 'SUBMITTED', label: 'Submitted (waiting for approval)' },
        { value: 'POSTED', label: 'Posted' },
        { value: 'REJECTED', label: 'Rejected' },
        { value: 'REVERSED', label: 'Reversed' },
      ],
    },
    { key: 'reasonCode', type: 'multiselect', source: 'static', label: 'Reason', options: REASONS },
  ],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'submittedAt', header: 'Requested', lead: true, sortable: true, cell: (r) => when(r.submittedAt) },
    { id: 'code', header: 'Return', cell: (r) => (r.code ? <span className="font-mono">{r.code}</span> : '—') },
    { id: 'senderCode', header: 'Returned to', cell: (r) => r.senderCode, title: (r) => r.senderName },
    { id: 'itemName', header: 'Item name', textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'itemCode', header: 'Item code', sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'lotNo', header: 'Lot', cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : 'No lot') },
    { id: 'receiptCode', header: 'Receipt', cell: (r) => (r.receiptCode ? <span className="font-mono">{r.receiptCode}</span> : '—') },
    { id: 'qty', header: 'Quantity', numeric: true, critical: true, cell: (r) => formatQty(r.qty, r.uomCode) },
    { id: 'reasonCode', header: 'Reason', cell: (r) => reasonLabel(r.reasonCode), title: (r) => r.note ?? undefined },
    { id: 'status', header: 'Status', sortable: true, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Returns are requested on their own page.')),
  update: () => Promise.reject(new Error('A request is never edited: reject it and request again.')),
  readOnly: () => 'A request is never edited: reject it and request again.',
};

/** Materials → Return to Sender: the list, one request with `?request=<id>`, or the form with `?new=1`. */
export function ReturnToSenderScreen() {
  const params = useSearchParams();
  const id = params?.get('request');
  if (id) return <RequestPage key={id} id={id} />;
  return params?.get('new') ? <NewReturn /> : <MasterScreen config={RETURNS_TO_SENDER} />;
}

function refusal(e: unknown, fallback: string): string {
  if (e instanceof ApiError) {
    const errors = (e.problem as { errors?: Record<string, string[]> } | undefined)?.errors;
    const first = errors ? Object.values(errors)[0]?.[0] : undefined;
    if (first) return first;
  }
  return failureMessage(e, fallback);
}

/** A quantity as an integer at the ledger's scale (numeric 20,6): comparisons without float drift. */
const scaled = (qty: string): bigint => {
  const [whole = '0', fraction = ''] = qty.split('.');
  return BigInt(whole + fraction.padEnd(6, '0').slice(0, 6));
};

function BackButton() {
  const router = useRouter();
  return (
    <Button onClick={() => router.push(BASE)}>
      <ArrowLeft aria-hidden="true" className="size-4" />
      All returns
    </Button>
  );
}

function Denied() {
  return (
    <div className="p-6 max-md:p-4">
      <PermissionDeniedState
        title="Returns to sender are not available for your roles"
        description="Ask a tenant administrator for a materials or inventory control role."
      />
    </div>
  );
}

function NewReturn() {
  const me = useMe();
  const canCreate = (me.data?.permissions ?? []).includes(CREATE);
  const router = useRouter();
  const client = useQueryClient();
  const [lineId, setLineId] = React.useState('');
  const [supplierId, setSupplierId] = React.useState('');
  const [qty, setQty] = React.useState('');
  const [reason, setReason] = React.useState('');
  const [note, setNote] = React.useState('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [confirming, setConfirming] = React.useState(false);
  // one key per request attempt: a retried request answers with the one already sent (ADR-0014)
  const key = React.useRef(`rts-${crypto.randomUUID()}`);

  const stock = useQuery({
    queryKey: ['master', 'inventory.stock', 'returnable-to-sender'],
    queryFn: ({ signal }) =>
      queryAll<StockLine>(
        'inventory.stock',
        { locationType: 'RM_WAREHOUSE', stockStatus: ['UNRESTRICTED', 'BLOCKED'], itemType: ['RAW', 'CONSUMABLE'] },
        signal,
        'itemCode',
      ),
    enabled: canCreate,
  });
  const origin = useQuery({
    queryKey: ['inventory', 'returns-to-sender', 'origin', lineId],
    queryFn: async () =>
      ((await call(() => api.GET('/inventory/returns-to-sender/origin', { params: { query: { stockLineId: lineId } } }))) as unknown as { data: Origin }).data,
    enabled: canCreate && !!lineId,
    retry: false,
  });
  const askSupplier = origin.data !== undefined && origin.data.to === null;
  const suppliers = useQuery({
    queryKey: ['master', 'core.suppliers', 'active'],
    queryFn: ({ signal }) => queryAll<{ id: string; code: string; name: string }>('core.suppliers', { status: 'ACTIVE' }, signal, 'code'),
    enabled: askSupplier,
  });

  if (me.isPending) return <LoadingState title="Loading" />;
  if (!canCreate) return <Denied />;

  const line = (stock.data ?? []).find((l) => l.id === lineId);
  const to = origin.data?.to ?? (suppliers.data ?? []).find((s) => s.id === supplierId) ?? null;
  // what the form needs and could not read, with the way to read it again
  const refused = origin.error instanceof ApiError && origin.error.status === 422;
  const failed = stock.isError
    ? { title: 'Stock could not be loaded', query: stock }
    : origin.isError
      ? { title: refused ? 'This stock cannot be returned' : 'The sender could not be read', query: origin }
      : askSupplier && suppliers.isError
        ? { title: 'Suppliers could not be loaded', query: suppliers }
        : null;
  const check = (): string | null => {
    if (!line) return 'Choose the stock line.';
    if (origin.isError) return refusal(origin.error, 'The sender of this stock could not be read. Try again.');
    if (!origin.data) return 'Wait until the sender of this stock is shown.';
    if (!to) return 'Choose the supplier it goes back to.';
    if (!/^\d+(\.\d+)?$/.test(qty) || scaled(qty) <= 0n) return 'Enter a quantity above zero.';
    const precision = unitPrecisionError(qty, line.uomCode, line.uomDecimals);
    if (precision) return precision;
    if (scaled(qty) > scaled(line.qty)) return `Only ${formatQty(line.qty, line.uomCode)} is on hand there.`;
    if (!reason) return 'Choose the reason.';
    if (reason === 'OTHER' && note.trim().length < 3) return 'Explain it when the reason is Other.';
    return null;
  };
  const send = async () => {
    const r = (await call(() =>
      api.POST('/inventory/returns-to-sender', {
        params: { header: { 'Idempotency-Key': key.current } },
        body: { stockLineId: lineId, qty, reasonCode: reason as 'RUST', note: note.trim() || null, supplierId: askSupplier ? supplierId : null },
      }),
    )) as unknown as { data: { documentId: string } };
    key.current = `rts-${crypto.randomUUID()}`;
    void client.invalidateQueries({ queryKey: ['master'] });
    router.push(`${BASE}?request=${r.data.documentId}`);
  };

  return (
    <EnterprisePage title="New return to sender" actions={<BackButton />}>
      {problem ? (
        <InlineAlert tone="danger" title="Not requested" className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      {failed ? (
        <InlineAlert
          tone="danger"
          title={failed.title}
          className="mb-4"
          action={
            failed.query === origin && refused ? undefined : (
              <Button
                size="sm"
                onClick={() => {
                  setProblem(null);
                  void failed.query.refetch();
                }}
              >
                Try again
              </Button>
            )
          }
        >
          {refusal(failed.query.error, 'It could not be read.')}
        </InlineAlert>
      ) : null}
      <Card>
        <CardHeader>
          <CardTitle>Return</CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
            <Field label="Stock line" required className="col-span-2 max-md:col-span-1">
              {(control) => (
                <Select
                  {...control}
                  value={lineId}
                  onValueChange={(v) => {
                    setLineId(v);
                    setSupplierId('');
                    setProblem(null);
                  }}
                  placeholder={
                    stock.isPending
                      ? 'Loading…'
                      : stock.isError
                        ? 'Stock could not be loaded'
                        : stock.data.length === 0
                          ? 'No raw material to return'
                          : 'Choose the material'
                  }
                  options={(stock.data ?? []).map((l) => ({
                    value: l.id,
                    label: `${l.itemCode} · ${l.lotNo ?? 'no lot'} · ${l.plantCode} / ${l.locationCode} · ${statusLabel(l.stockStatus)} · ${formatQty(l.qty, l.uomCode)}`,
                  }))}
                />
              )}
            </Field>
            {lineId && !askSupplier && !origin.isError ? (
              <div role="status" className="col-span-2 text-[13.5px] max-md:col-span-1">
                <dl className="m-0 flex flex-wrap gap-x-8 gap-y-1">
                  <div className="flex gap-2">
                    <dt className="text-ink-2">Returned to</dt>
                    <dd className="m-0 font-medium text-ink">{to ? `${to.code} · ${to.name}` : 'Loading…'}</dd>
                  </div>
                  <div className="flex gap-2">
                    <dt className="text-ink-2">Receipt</dt>
                    <dd className="m-0 font-mono text-ink">{origin.data?.receiptDocNo ?? '—'}</dd>
                  </div>
                </dl>
              </div>
            ) : null}
            {askSupplier ? (
              <Field label="Returned to" required hint="EORA has no receipt of this stock." className="col-span-2 max-md:col-span-1">
                {(control) => (
                  <Select
                    {...control}
                    value={supplierId}
                    onValueChange={setSupplierId}
                    placeholder={
                      suppliers.isPending
                        ? 'Loading…'
                        : suppliers.isError
                          ? 'Suppliers could not be loaded'
                          : suppliers.data.length === 0
                            ? 'No active supplier'
                            : 'Choose the supplier'
                    }
                    options={(suppliers.data ?? []).map((s) => ({ value: s.id, label: `${s.code} · ${s.name}` }))}
                  />
                )}
              </Field>
            ) : null}
            <Field label={line ? `Quantity (${line.uomCode})` : 'Quantity'} required>
              {(control) => <Input {...control} inputMode="decimal" className="tabular-nums" value={qty} onChange={(e) => setQty(e.target.value.trim())} />}
            </Field>
            <Field label="Reason" required>
              {(control) => <Select {...control} value={reason} onValueChange={setReason} placeholder="Choose the reason" options={REASONS} />}
            </Field>
            <Field label="Note" required={reason === 'OTHER'} className="col-span-2 max-md:col-span-1">
              {(control) => <Textarea {...control} rows={2} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}
            </Field>
          </div>
          <div className="mt-4 flex justify-end">
            <Button
              variant="primary"
              onClick={() => {
                const p = check();
                setProblem(p);
                if (!p) setConfirming(true);
              }}
            >
              Request return
            </Button>
          </div>
        </CardContent>
      </Card>
      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={line && to ? `Return ${formatQty(qty || '0', line.uomCode)} of ${line.itemCode} to ${to.code}?` : 'Request this return?'}
        description="Stock changes only after inventory control approves it."
        confirmLabel="Request return"
        onConfirm={async () => {
          try {
            await send();
          } catch (e) {
            setProblem(refusal(e, 'The return could not be requested. Try again.'));
          }
        }}
      />
    </EnterprisePage>
  );
}

function RequestPage({ id }: { id: string }) {
  const me = useMe();
  // D-167: the Supervisor in single-operator mode decides their own request too
  const selfOk = useSelfApproval();
  const permissions = me.data?.permissions ?? [];
  const canApprove = permissions.includes(APPROVE);
  const canView = permissions.includes(VIEW) || canApprove;
  const router = useRouter();
  const client = useQueryClient();
  const [notice, setNotice] = React.useState<string | null>(null);
  // one key per approval attempt of this page: a retried approval replays instead of posting twice (ADR-0014)
  const key = React.useRef(`rts-approve-${id}-${crypto.randomUUID()}`);
  const row = useQuery({
    queryKey: ['master', 'materials.returns_to_sender', 'one', id],
    queryFn: async ({ signal }) =>
      (await querySource<ReturnRow>('materials.returns_to_sender').list({ filters: { id }, search: '', sort: [], page: 1, pageSize: 1, view: 'all' }, signal))
        .rows[0] ?? null,
    enabled: canView,
  });

  if (me.isPending || (canView && row.isPending)) return <LoadingState title="Loading return" />;
  if (!canView) return <Denied />;
  const r = row.data;
  if (row.isError || !r) {
    return (
      <div className="p-6 max-md:p-4">
        {row.isError ? (
          <ErrorState
            title="The return could not be loaded"
            description="Check your connection and try again."
            action={
              <Button size="sm" onClick={() => void row.refetch()}>
                Try again
              </Button>
            }
          />
        ) : (
          <EmptyState
            title="Return not found in your plants"
            action={
              <Button size="sm" onClick={() => router.push(BASE)}>
                Back to returns
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const mine = me.data?.user.id === r.requestedById;
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: r.senderKind === 'customer' ? 'Returned to (owner)' : 'Returned to (supplier)', value: `${r.senderCode} · ${r.senderName}` },
    { label: 'Receipt', value: r.receiptCode ?? '—' },
    { label: 'Item', value: `${r.itemCode} · ${r.itemName}` },
    { label: 'Lot', value: r.lotNo ? `${r.lotNo}${r.supplierLotNo ? ` (supplier ${r.supplierLotNo})` : ''}` : 'No lot' },
    { label: 'Location', value: `${r.plantCode} / ${r.locationCode}` },
    { label: 'Stock status', value: <DomainStatusBadge domain="stock" status={r.stockStatus} /> },
    { label: 'Quantity', value: <span className="font-semibold tabular-nums">{formatQty(r.qty, r.uomCode)}</span> },
    { label: 'Reason', value: reasonLabel(r.reasonCode) },
    { label: 'Note', value: r.note ?? '—' },
    { label: 'Day', value: formatDay(r.effectiveDate) },
    ...(r.status === 'REJECTED' ? [{ label: 'Rejected because', value: r.rejectReason ?? '—' }] : []),
  ];

  return (
    <EnterprisePage
      title={r.code ?? `${r.itemCode} return request`}
      description={`${formatQty(r.qty, r.uomCode)} ${r.itemCode} · ${r.senderCode}`}
      meta={<DomainStatusBadge domain="document" status={r.status} />}
      actions={<BackButton />}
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
      {r.status === 'SUBMITTED' && mine && !selfOk ? (
        <InlineAlert tone="info" title="You requested this return" className="mb-4">
          Another person approves or rejects it.
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_320px] gap-4 max-lg:grid-cols-1">
        <Card>
          <CardHeader>
            <CardTitle>Return</CardTitle>
          </CardHeader>
          <CardContent>
            <dl className="m-0 grid grid-cols-[160px_minmax(0,1fr)] gap-x-4 gap-y-2.5 text-[13.5px] max-sm:grid-cols-1 max-sm:gap-y-1">
              {facts.map((f) => (
                <React.Fragment key={f.label}>
                  <dt className="text-ink-2 max-sm:mt-2">{f.label}</dt>
                  <dd className="m-0 text-ink">{f.value}</dd>
                </React.Fragment>
              ))}
            </dl>
          </CardContent>
        </Card>
        <ApprovalPanel
          label="Return"
          approval={{ kind: 'return_to_sender', id: r.id }}
          record={{
            status: r.status === 'POSTED' || r.status === 'REVERSED' ? 'APPROVED' : r.status,
            preparedByName: r.requestedByName,
            approvedByName: r.decidedByName,
            approvedAt: r.decidedAt,
          }}
          can={{ view: true, create: false, submit: false, approve: canApprove && (!mine || selfOk) }}
          approvedNote={`Posted as ${r.code ?? 'a return'}. A posted return is corrected by its reversal.`}
          rejectNote="Nothing changes in stock. The requester sees the reason and can request again."
          act={async () => {
            const posted = (await call(() =>
              api.POST('/inventory/returns-to-sender/{return}/approve', {
                params: { path: { return: id }, header: { 'Idempotency-Key': key.current } },
              }),
            )) as { data: { docNo: string } };
            key.current = `rts-approve-${id}-${crypto.randomUUID()}`;
            return posted;
          }}
          reject={(why) => call(() => api.POST('/inventory/returns-to-sender/{return}/reject', { params: { path: { return: id } }, body: { reason: why } }))}
          onDone={(message) => {
            setNotice(message.replace(/approved$/, 'approved and posted'));
            void client.invalidateQueries({ queryKey: ['master'] });
          }}
        />
      </div>
    </EnterprisePage>
  );
}
