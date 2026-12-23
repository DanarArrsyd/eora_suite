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
  text,
  useText,
} from '@eora/ui';
import { TextScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryAll, querySource } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { ApprovalPanel, when } from '@/modules/master/version-ui';
import { unitPrecisionError } from '@/modules/materials/resources';
import { useSelfApproval } from '@/modules/admin/self-approval';
import { formatDay, formatQty } from '@/components/format';
import { labelOf, optionsOf } from '@/components/text/fields';
import { recordText } from '@/modules/master/text';
import { NgPlaceField, refusal, scaled } from './repair-parts';
import { qualityText, type QualityTexts } from './text';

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

export const fgRecalls = (tx: QualityTexts): MasterResource<RecallRow> => ({
  id: 'fg-recalls',
  resource: 'quality.fg_recalls',
  permission: { view: VIEW, create: CREATE, label: tx.recallNoun, alsoView: [APPROVE] },
  title: tx.fgBackToRepair,
  itemLabel: tx.requests,
  singular: tx.requestOne,
  createHref: `${BASE}?new=1`,
  openHref: (r) => `${BASE}?request=${r.id}`,
  searchPlaceholder: tx.searchRecall,
  rowLabel: (r) => `${r.code ?? tx.requestOne} ${r.itemCode} ${r.lotNo ?? tx.noLot}`,
  defaultSort: [{ id: 'submittedAt', desc: true }],
  filters: [
    PLANT_FILTER,
    {
      key: 'status',
      type: 'multiselect',
      source: 'static',
      label: tx.status,
      options: [
        { value: 'SUBMITTED', label: tx.submittedWaiting },
        { value: 'POSTED', label: tx.posted },
        { value: 'REJECTED', label: tx.rejected },
        { value: 'REVERSED', label: tx.reversed },
      ],
    },
    { key: 'reasonCode', type: 'multiselect', source: 'static', label: tx.reason, options: optionsOf(tx.ngReasons) },
  ],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'submittedAt', header: tx.requested, lead: true, sortable: true, cell: (r) => when(r.submittedAt) },
    { id: 'code', header: tx.document, cell: (r) => (r.code ? <span className="font-mono">{r.code}</span> : '—') },
    { id: 'itemName', header: tx.partName, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'itemCode', header: tx.partNo, sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'lotNo', header: tx.lot, cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : tx.withoutLot) },
    { id: 'locationCode', header: tx.from, cell: (r) => r.locationCode },
    { id: 'repairLocationCode', header: tx.repairArea, cell: (r) => r.repairLocationCode },
    { id: 'qty', header: tx.quantity, numeric: true, critical: true, cell: (r) => formatQty(r.qty, r.uomCode) },
    { id: 'reasonCode', header: tx.reason, cell: (r) => labelOf(tx.ngReasons, r.reasonCode), title: (r) => r.note ?? undefined },
    { id: 'status', header: tx.status, sortable: true, critical: true, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Requests are made on their own page.')),
  update: () => Promise.reject(new Error(tx.recallReadOnly)),
  readOnly: () => tx.recallReadOnly,
});

/** Quality → FG Back to Repair: the list, one request with `?request=<id>`, or the form with `?new=1`. */
export function FgRecallsScreen() {
  const params = useSearchParams();
  const id = params?.get('request');
  if (id) return <RequestPage key={id} id={id} />;
  return params?.get('new') ? <NewRequest /> : <TextScreen texts={qualityText} config={fgRecalls} />;
}

function BackButton() {
  const tx = useText(qualityText);
  const router = useRouter();
  return (
    <Button onClick={() => router.push(BASE)}>
      <ArrowLeft aria-hidden="true" className="size-4" />
      {tx.allRequests}
    </Button>
  );
}

function Denied() {
  const tx = useText(qualityText);
  return (
    <div className="p-6 max-md:p-4">
      <PermissionDeniedState title={tx.recallDenied} description={tx.recallDeniedNote} />
    </div>
  );
}

function NewRequest() {
  const tx = useText(qualityText);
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

  if (me.isPending) return <LoadingState title={tx.loading} />;
  if (!canCreate) return <Denied />;

  const line = (stock.data ?? []).find((l) => l.id === lineId);
  const check = (): string | null => {
    if (!line) return tx.chooseFgGoods;
    if (!/^\d+(\.\d+)?$/.test(qty) || scaled(qty) <= 0n) return tx.aboveZero;
    const precision = unitPrecisionError(qty, line.uomCode, line.uomDecimals);
    if (precision) return precision;
    if (scaled(qty) > scaled(line.availableQty)) return tx.onlyFree(formatQty(line.availableQty, line.uomCode));
    if (!reason) return tx.chooseReasonDot;
    if (reason === 'OTHER' && note.trim().length < 3) return tx.explainOther;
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
    <EnterprisePage title={tx.newRecall} actions={<BackButton />}>
      {problem ? (
        <InlineAlert tone="danger" title={tx.notRequested} className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      {stock.isError ? (
        <InlineAlert
          tone="danger"
          title={tx.fgNotLoaded}
          className="mb-4"
          action={
            <Button size="sm" onClick={() => void stock.refetch()}>
              {tx.tryAgain}
            </Button>
          }
        />
      ) : null}
      <Card>
        <CardHeader>
          <CardTitle>{tx.goodsToRepair}</CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
            <Field label={tx.fgStock} required hint={tx.fgStockHint} className="col-span-2 max-md:col-span-1">
              {(control) => (
                <Select
                  {...control}
                  value={lineId}
                  onValueChange={(v) => {
                    setLineId(v);
                    setReworkLocationId('');
                    setProblem(null);
                  }}
                  placeholder={stock.isPending ? tx.loadingDots : stock.isError ? tx.fgNotLoaded : stock.data.length === 0 ? tx.noFreeFg : tx.choosePartLot}
                  options={(stock.data ?? []).map((l) => ({
                    value: l.id,
                    label: tx.fgOption(l.itemCode, l.itemName, l.lotNo ?? tx.noLot, l.plantCode, l.locationCode, formatQty(l.availableQty, l.uomCode)),
                  }))}
                />
              )}
            </Field>
            <Field label={line ? tx.quantityIn(line.uomCode) : tx.quantity} required>
              {(control) => <Input {...control} inputMode="decimal" className="tabular-nums" value={qty} onChange={(e) => setQty(e.target.value.trim())} />}
            </Field>
            <Field label={tx.reason} required>
              {(control) => <Select {...control} value={reason} onValueChange={setReason} placeholder={tx.chooseTheReason} options={optionsOf(tx.ngReasons)} />}
            </Field>
            {line ? (
              <NgPlaceField label={tx.repairArea} kind="rework" plantId={line.plantId} value={reworkLocationId} onValueChange={setReworkLocationId} />
            ) : null}
            <Field label={tx.note} required={reason === 'OTHER'} className="col-span-2 max-md:col-span-1">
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
              {tx.requestRepair}
            </Button>
          </div>
        </CardContent>
      </Card>
      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={line ? tx.askMove(formatQty(qty || '0', line.uomCode), line.itemCode) : tx.askRepair}
        description={tx.recallMovesLater}
        confirmLabel={tx.requestRepair}
        onConfirm={async () => {
          try {
            await send();
          } catch (e) {
            setProblem(refusal(e, tx.couldNotSend));
          }
        }}
      />
    </EnterprisePage>
  );
}

function RequestPage({ id }: { id: string }) {
  const tx = useText(qualityText);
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

  if (me.isPending || (canView && row.isPending)) return <LoadingState title={tx.loadingRequest} />;
  if (!canView) return <Denied />;
  const r = row.data;
  if (row.isError || !r) {
    return (
      <div className="p-6 max-md:p-4">
        {row.isError ? (
          <ErrorState
            title={tx.requestNotLoaded}
            description={tx.checkConnection}
            action={
              <Button size="sm" onClick={() => void row.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        ) : (
          <EmptyState
            title={tx.requestNotFound}
            action={
              <Button size="sm" onClick={() => router.push(BASE)}>
                {tx.backToRequests}
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const mine = me.data?.user.id === r.requestedById;
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: tx.part, value: `${r.itemCode} · ${r.itemName}` },
    { label: tx.lot, value: r.lotNo ?? tx.withoutLot },
    ...(r.ownerCode ? [{ label: tx.owner, value: r.ownerCode }] : []),
    { label: tx.from, value: `${r.plantCode} / ${r.locationCode}` },
    { label: tx.repairArea, value: r.repairLocationCode },
    { label: tx.quantity, value: <span className="font-semibold tabular-nums">{formatQty(r.qty, r.uomCode)}</span> },
    { label: tx.reason, value: labelOf(tx.ngReasons, r.reasonCode) },
    { label: tx.note, value: r.note ?? '—' },
    { label: tx.day, value: formatDay(r.effectiveDate) },
    ...(r.status === 'REJECTED' ? [{ label: tx.rejectedBecause, value: r.rejectReason ?? '—' }] : []),
  ];

  return (
    <EnterprisePage
      title={r.code ?? tx.repairRequest(r.itemCode)}
      description={tx.fromTo(formatQty(r.qty, r.uomCode), r.locationCode, r.repairLocationCode)}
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
              {tx.dismiss}
            </Button>
          }
        />
      ) : null}
      {r.status === 'SUBMITTED' && mine && !selfOk ? (
        <InlineAlert tone="info" title={tx.youRequested} className="mb-4">
          {tx.anotherDecides}
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_320px] gap-4 max-lg:grid-cols-1">
        <Card>
          <CardHeader>
            <CardTitle>{tx.goodsToRepair}</CardTitle>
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
          label={tx.request}
          approval={{ kind: 'fg_recall', id: r.id }}
          record={{
            status: r.status === 'POSTED' || r.status === 'REVERSED' ? 'APPROVED' : r.status,
            preparedByName: r.requestedByName,
            approvedByName: r.decidedByName,
            approvedAt: r.decidedAt,
          }}
          can={{ view: true, create: false, submit: false, approve: canApprove && (!mine || selfOk) }}
          approvedNote={r.status === 'REVERSED' ? tx.recallReversed : tx.recallPosted(r.code)}
          rejectNote={tx.recallRejectNote}
          act={async () => {
            const posted = await call(() =>
              api.POST('/quality/fg-recalls/{recall}/approve', { params: { path: { recall: id }, header: { 'Idempotency-Key': key.current } } }),
            );
            key.current = `frc-approve-${id}-${crypto.randomUUID()}`;
            return posted;
          }}
          reject={(why) => call(() => api.POST('/quality/fg-recalls/{recall}/reject', { params: { path: { recall: id } }, body: { reason: why } }))}
          onDone={(message) => {
            setNotice(message === text(recordText).words.approve.did(tx.request) ? tx.recallApproved : message);
            void client.invalidateQueries({ queryKey: ['master'] });
          }}
        />
      </div>
    </EnterprisePage>
  );
}
