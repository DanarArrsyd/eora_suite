'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { api, call, useMe } from '@eora/features/auth';
import { ConfirmDialog, DomainStatusBadge, EnterprisePage } from '@eora/features/patterns';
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
import { queryAll, querySource } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { ApprovalPanel, when } from '@/modules/master/version-ui';
import { unitPrecisionError } from '@/modules/materials/resources';
import { useSelfApproval } from '@/modules/admin/self-approval';
import { formatDay, formatQty } from '@/components/format';
import { NgPlaceField, REASONS, reasonLabel, refusal, scaled } from './repair-parts';

/*
 * A17 (doc 54 W-11, D-165): Quality → FG Back to Repair on the live API. An inspector asks to move finished goods found
 * damaged from the FG warehouse to the repair area; a quality supervisor posts or rejects it. Nothing moves before that.
 */

type RecallRow = {
  id: string;
  code: string;
  version: number;
  status: 'SUBMITTED' | 'REJECTED' | 'POSTED' | 'REVERSED';
  plantCode: string;
  effectiveDate: string;
  reasonCode: string;
  note: string | null;
  itemCode: string;
  itemName: string;
  lotNo: string | null;
  ownerCode: string | null;
  locationCode: string;
  repairLocationCode: string;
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
  plantId: string;
  plantCode: string;
  locationCode: string;
  itemCode: string;
  itemName: string;
  lotNo: string | null;
  availableQty: string;
  uomCode: string;
  uomDecimals: number;
};

const BASE = '/quality/fg-recalls';
const VIEW = 'quality.fg_recall.view';
const CREATE = 'quality.fg_recall.create';
const APPROVE = 'quality.fg_recall.approve';

export const FG_RECALLS: MasterResource<RecallRow> = {
  id: 'fg-recalls',
  resource: 'quality.fg_recalls',
  permission: { view: VIEW, create: CREATE, label: 'FG back to repair', alsoView: [APPROVE] },
  title: 'FG Back to Repair',
  itemLabel: 'requests',
  singular: 'request',
  createHref: `${BASE}?new=1`,
  openHref: (r) => `${BASE}?request=${r.id}`,
  searchPlaceholder: 'Search document or part…',
  rowLabel: (r) => `${r.code ?? 'request'} ${r.itemCode} ${r.lotNo ?? 'no lot'}`,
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
    { id: 'code', header: 'Document', cell: (r) => (r.code ? <span className="font-mono">{r.code}</span> : '—') },
    { id: 'itemName', header: 'Part name', textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'itemCode', header: 'Part no.', sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'lotNo', header: 'Lot', cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : 'No lot') },
    { id: 'locationCode', header: 'From', cell: (r) => r.locationCode },
    { id: 'repairLocationCode', header: 'Repair area', cell: (r) => r.repairLocationCode },
    { id: 'qty', header: 'Quantity', numeric: true, critical: true, cell: (r) => formatQty(r.qty, r.uomCode) },
    { id: 'reasonCode', header: 'Reason', cell: (r) => reasonLabel(r.reasonCode), title: (r) => r.note ?? undefined },
    { id: 'status', header: 'Status', sortable: true, critical: true, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Requests are made on their own page.')),
  update: () => Promise.reject(new Error('A request is never edited: reject it and request again.')),
  readOnly: () => 'A request is never edited: reject it and request again.',
};

/** Quality → FG Back to Repair: the list, one request with `?request=<id>`, or the form with `?new=1`. */
export function FgRecallsScreen() {
  const params = useSearchParams();
  const id = params?.get('request');
  if (id) return <RequestPage key={id} id={id} />;
  return params?.get('new') ? <NewRequest /> : <MasterScreen config={FG_RECALLS} />;
}

function BackButton() {
  const router = useRouter();
  return (
    <Button onClick={() => router.push(BASE)}>
      <ArrowLeft aria-hidden="true" className="size-4" />
      All requests
    </Button>
  );
}

function Denied() {
  return (
    <div className="p-6 max-md:p-4">
      <PermissionDeniedState title="FG back to repair is not available for your roles" description="Ask a tenant administrator for a quality role." />
    </div>
  );
}

function NewRequest() {
  const me = useMe();
  const canCreate = (me.data?.permissions ?? []).includes(CREATE);
  const router = useRouter();
  const client = useQueryClient();
  const [lineId, setLineId] = React.useState('');
  const [qty, setQty] = React.useState('');
  const [reason, setReason] = React.useState('');
  const [note, setNote] = React.useState('');
  const [reworkLocationId, setReworkLocationId] = React.useState('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [confirming, setConfirming] = React.useState(false);
  // one key per request attempt: a retried request answers with the one already sent (ADR-0014)
  const key = React.useRef(`frc-${crypto.randomUUID()}`);
  const stock = useQuery({
    queryKey: ['master', 'inventory.stock', 'fg-recall'],
    queryFn: async ({ signal }) =>
      (
        await queryAll<StockLine>('inventory.stock', { locationType: 'FG_WAREHOUSE', stockStatus: 'UNRESTRICTED', itemType: 'FINISHED' }, signal, 'itemCode')
      ).filter((l) => Number(l.availableQty) > 0),
    enabled: canCreate,
  });

  if (me.isPending) return <LoadingState title="Loading" />;
  if (!canCreate) return <Denied />;

  const line = (stock.data ?? []).find((l) => l.id === lineId);
  const check = (): string | null => {
    if (!line) return 'Choose the goods in the FG warehouse.';
    if (!/^\d+(\.\d+)?$/.test(qty) || scaled(qty) <= 0n) return 'Enter a quantity above zero.';
    const precision = unitPrecisionError(qty, line.uomCode, line.uomDecimals);
    if (precision) return precision;
    if (scaled(qty) > scaled(line.availableQty)) return `Only ${formatQty(line.availableQty, line.uomCode)} is free there; deliveries hold the rest.`;
    if (!reason) return 'Choose the reason.';
    if (reason === 'OTHER' && note.trim().length < 3) return 'Explain it when the reason is Other.';
    return null;
  };
  const send = async () => {
    const r = (await call(() =>
      api.POST('/quality/fg-recalls', {
        params: { header: { 'Idempotency-Key': key.current } },
        body: { stockLineId: lineId, qty, reasonCode: reason as 'VISUAL', note: note.trim() || null, reworkLocationId: reworkLocationId || null },
      }),
    )) as unknown as { data: { documentId: string } };
    key.current = `frc-${crypto.randomUUID()}`;
    void client.invalidateQueries({ queryKey: ['master'] });
    router.push(`${BASE}?request=${r.data.documentId}`);
  };

  return (
    <EnterprisePage title="New request: FG back to repair" actions={<BackButton />}>
      {problem ? (
        <InlineAlert tone="danger" title="Not requested" className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      {stock.isError ? (
        <InlineAlert
          tone="danger"
          title="FG stock could not be loaded"
          className="mb-4"
          action={
            <Button size="sm" onClick={() => void stock.refetch()}>
              Try again
            </Button>
          }
        />
      ) : null}
      <Card>
        <CardHeader>
          <CardTitle>Goods to repair</CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
            <Field
              label="FG stock"
              required
              hint="Only goods no delivery holds. Release an allocation or put picked goods back first."
              className="col-span-2 max-md:col-span-1"
            >
              {(control) => (
                <Select
                  {...control}
                  value={lineId}
                  onValueChange={(v) => {
                    setLineId(v);
                    setReworkLocationId('');
                    setProblem(null);
                  }}
                  placeholder={
                    stock.isPending
                      ? 'Loading…'
                      : stock.isError
                        ? 'FG stock could not be loaded'
                        : stock.data.length === 0
                          ? 'No free FG stock'
                          : 'Choose the part and lot'
                  }
                  options={(stock.data ?? []).map((l) => ({
                    value: l.id,
                    label: `${l.itemCode} · ${l.itemName} · ${l.lotNo ?? 'no lot'} · ${l.plantCode} / ${l.locationCode} · ${formatQty(l.availableQty, l.uomCode)} free`,
                  }))}
                />
              )}
            </Field>
            <Field label={line ? `Quantity (${line.uomCode})` : 'Quantity'} required>
              {(control) => <Input {...control} inputMode="decimal" className="tabular-nums" value={qty} onChange={(e) => setQty(e.target.value.trim())} />}
            </Field>
            <Field label="Reason" required>
              {(control) => <Select {...control} value={reason} onValueChange={setReason} placeholder="Choose the reason" options={REASONS} />}
            </Field>
            {line ? (
              <NgPlaceField label="Repair area" kind="rework" plantId={line.plantId} value={reworkLocationId} onValueChange={setReworkLocationId} />
            ) : null}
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
              Request repair
            </Button>
          </div>
        </CardContent>
      </Card>
      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={line ? `Move ${formatQty(qty || '0', line.uomCode)} of ${line.itemCode} to repair?` : 'Request repair?'}
        description="Nothing moves or is reserved until a quality supervisor approves it."
        confirmLabel="Request repair"
        onConfirm={async () => {
          try {
            await send();
          } catch (e) {
            setProblem(refusal(e, 'The request could not be sent. Try again.'));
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
  const key = React.useRef(`frc-approve-${id}-${crypto.randomUUID()}`);
  const row = useQuery({
    queryKey: ['master', 'quality.fg_recalls', 'one', id],
    queryFn: async ({ signal }) =>
      (await querySource<RecallRow>('quality.fg_recalls').list({ filters: { id }, search: '', sort: [], page: 1, pageSize: 1, view: 'all' }, signal)).rows[0] ??
      null,
    enabled: canView,
  });

  if (me.isPending || (canView && row.isPending)) return <LoadingState title="Loading request" />;
  if (!canView) return <Denied />;
  const r = row.data;
  if (row.isError || !r) {
    return (
      <div className="p-6 max-md:p-4">
        {row.isError ? (
          <ErrorState
            title="The request could not be loaded"
            description="Check your connection and try again."
            action={
              <Button size="sm" onClick={() => void row.refetch()}>
                Try again
              </Button>
            }
          />
        ) : (
          <EmptyState
            title="Request not found in your plants"
            action={
              <Button size="sm" onClick={() => router.push(BASE)}>
                Back to requests
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const mine = me.data?.user.id === r.requestedById;
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: 'Part', value: `${r.itemCode} · ${r.itemName}` },
    { label: 'Lot', value: r.lotNo ?? 'No lot' },
    ...(r.ownerCode ? [{ label: 'Owner', value: r.ownerCode }] : []),
    { label: 'From', value: `${r.plantCode} / ${r.locationCode}` },
    { label: 'Repair area', value: r.repairLocationCode },
    { label: 'Quantity', value: <span className="font-semibold tabular-nums">{formatQty(r.qty, r.uomCode)}</span> },
    { label: 'Reason', value: reasonLabel(r.reasonCode) },
    { label: 'Note', value: r.note ?? '—' },
    { label: 'Day', value: formatDay(r.effectiveDate) },
    ...(r.status === 'REJECTED' ? [{ label: 'Rejected because', value: r.rejectReason ?? '—' }] : []),
  ];

  return (
    <EnterprisePage
      title={r.code ?? `${r.itemCode} repair request`}
      description={`${formatQty(r.qty, r.uomCode)} from ${r.locationCode} to ${r.repairLocationCode}`}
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
        <InlineAlert tone="info" title="You made this request" className="mb-4">
          Another person approves or rejects it.
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_320px] gap-4 max-lg:grid-cols-1">
        <Card>
          <CardHeader>
            <CardTitle>Goods to repair</CardTitle>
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
          label="Request"
          approval={{ kind: 'fg_recall', id: r.id }}
          record={{
            status: r.status === 'POSTED' || r.status === 'REVERSED' ? 'APPROVED' : r.status,
            preparedByName: r.requestedByName,
            approvedByName: r.decidedByName,
            approvedAt: r.decidedAt,
          }}
          can={{ view: true, create: false, submit: false, approve: canApprove && (!mine || selfOk) }}
          approvedNote={
            r.status === 'REVERSED'
              ? 'Reversed: the goods are back in the FG warehouse.'
              : `Posted as ${r.code}. The goods wait for a rework order; a reversal is decided by a quality supervisor.`
          }
          rejectNote="Nothing moves. The requester sees the reason and can request again."
          act={async () => {
            const posted = await call(() =>
              api.POST('/quality/fg-recalls/{recall}/approve', { params: { path: { recall: id }, header: { 'Idempotency-Key': key.current } } }),
            );
            key.current = `frc-approve-${id}-${crypto.randomUUID()}`;
            return posted;
          }}
          reject={(why) => call(() => api.POST('/quality/fg-recalls/{recall}/reject', { params: { path: { recall: id } }, body: { reason: why } }))}
          onDone={(message) => {
            setNotice(message.replace(/approved$/, 'approved: the goods are in the repair area'));
            void client.invalidateQueries({ queryKey: ['master'] });
          }}
        />
      </div>
    </EnterprisePage>
  );
}
