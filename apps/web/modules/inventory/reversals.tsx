'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { api, call, useMe } from '@eora/features/auth';
import type { Option } from '@eora/features/data';
import { DataTable, DomainStatusBadge, EnterprisePage, type STATUS_CATALOGUE, type EoraColumn } from '@eora/features/patterns';
import {
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  ErrorState,
  InlineAlert,
  LoadingState,
  PermissionDeniedState,
  useText,
  text,
} from '@eora/ui';
import { TextScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { recordText } from '@/modules/master/text';
import { queryAll, querySource } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { ApprovalPanel, when } from '@/modules/master/version-ui';
import { Quantity } from '@/components/quantity';
import { formatDay } from '@/components/format';
import { labelOf, optionsOf } from '@/components/text/fields';
import { useSelfApproval } from '@/modules/admin/self-approval';
import { inventoryText, type InventoryTexts } from './text';

/*
 * M3 step 7 (doc 32 §1.7, doc 04 row 13, D-060, D-101): Inventory → Control → Reversals on the live API. Anyone who may
 * request corrections in the plant asks for the reversal of a posted document with a reason; a second person approves
 * (posts) or rejects it on the request's page, which shows the legs that will be negated.
 */

type Status = 'SUBMITTED' | 'REJECTED' | 'POSTED';
type StockStatus = keyof (typeof STATUS_CATALOGUE)['stock'];

export type ReversalRow = {
  id: string;
  code: string;
  version: number;
  status: Status;
  plantId: string;
  plantCode: string;
  effectiveDate: string;
  reason: string;
  originalId: string;
  originalCode: string;
  originalType: string;
  originalDate: string;
  /** The FG receipt that the QC release made, undone with it (D-171 R-3). */
  alsoReversesId?: string | null;
  alsoReversesCode?: string | null;
  requestedById: string;
  requestedByName: string | null;
  submittedAt: string;
  decidedByName: string | null;
  decidedAt: string | null;
  rejectReason: string | null;
  correction: boolean;
  evidence: string | null;
};

type Leg = {
  id: string;
  legNo: number;
  /** The document that posted it. */
  code: string;
  movementCode: string;
  locationCode: string;
  locationType: string;
  itemCode: string;
  lotNo: string | null;
  stockStatus: StockStatus;
  qty: string;
  uomCode: string;
};

type Submitted = { data: { documentId: string; replayed: boolean } };

type PostedDocument = {
  id: string;
  code: string;
  docType: string;
  status: 'POSTED' | 'REVERSED';
  reversible: boolean;
  reversalCode: string | null;
  reversalStatus: string | null;
};

/**
 * The posted document with exactly this number in the plants the user sees, looked up on the server (any history size).
 * Whether it may still be reversed is the server's answer: a retried request replays there before that check (D-101).
 */
async function findDocument(no: string): Promise<PostedDocument | string> {
  const number = no.trim().toUpperCase();
  const doc = (await queryAll<PostedDocument>('inventory.documents', { code: number }, undefined, 'code')).find((d) => d.code === number);
  return doc ?? text(inventoryText).noDocument(number);
}

const READ = ['inventory.reversal.view', 'inventory.reversal.request_correction', 'inventory.reversal.approve'] as const;
const statusOptions = (tx: InventoryTexts): Option[] => [
  { value: 'SUBMITTED', label: tx.submittedWaiting },
  { value: 'POSTED', label: tx.posted },
  { value: 'REJECTED', label: tx.rejected },
];

export const reversals = (tx: InventoryTexts): MasterResource<ReversalRow> => ({
  id: 'reversals',
  resource: 'inventory.reversals',
  permission: { view: READ[0], create: 'inventory.reversal.request_correction', label: tx.reversalsNoun, alsoView: READ.slice(1) },
  title: tx.reversals,
  itemLabel: tx.reversalsNoun,
  singular: tx.reversalRequestNoun,
  searchPlaceholder: tx.searchReversal,
  rowLabel: (r) => tx.reversalOf(r.code ?? tx.reversalRequestNoun, r.originalCode),
  openHref: (r) => `/inventory/reversals?request=${r.id}`,
  defaultSort: [{ id: 'submittedAt', desc: true }],
  filters: [
    PLANT_FILTER,
    { key: 'status', type: 'multiselect', source: 'static', label: tx.status, options: statusOptions(tx) },
    {
      key: 'originalType',
      type: 'multiselect',
      source: 'static',
      label: tx.documentType,
      options: optionsOf(tx.documentTypes).filter((t) => t.value !== 'REVERSAL'),
    },
  ],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    {
      id: 'submittedAt',
      header: tx.requested,
      lead: true,
      sortable: true,
      cell: (r) => when(r.submittedAt),
    },
    { id: 'code', header: tx.document, cell: (r) => (r.code ? <span className="font-mono">{r.code}</span> : '—') },
    { id: 'requestedByName', header: tx.requestedBy, cell: (r) => r.requestedByName ?? '—' },
    {
      id: 'originalCode',
      header: tx.reverses,
      sortable: true,
      cell: (r) => <span className="font-mono">{r.originalCode}</span>,
      sub: (r) => [labelOf(tx.documentTypes, r.originalType), r.alsoReversesCode].filter(Boolean).join(' + '),
    },
    { id: 'reason', header: tx.reason, cell: (r) => r.reason },
    { id: 'plantCode', header: tx.plant, sortable: true, cell: (r) => r.plantCode },
    { id: 'status', header: tx.status, sortable: true, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  fields: [
    {
      key: 'documentNo',
      label: tx.documentNumber,
      kind: 'text',
      required: true,
      code: true,
      codePattern: { pattern: /^[A-Z0-9/_-]*$/, message: tx.asPrintedRule },
      maxLength: 40,
      hint: tx.asPrintedHint,
    },
    { key: 'reason', label: tx.reason, kind: 'text', required: true, maxLength: 500, hint: tx.reasonHint },
    {
      key: 'evidence',
      label: tx.evidence,
      kind: 'text',
      maxLength: 200,
      hint: tx.evidenceHint,
    },
  ],
  blank: { documentNo: '', reason: '', evidence: '' },
  toForm: () => ({ documentNo: '', reason: '', evidence: '' }),
  check: async (v): Promise<Record<string, string>> => {
    const problems: Record<string, string> = {};
    if ((v.reason ?? '').trim().length < 3) problems.reason = tx.sayWhyWrong;
    const found = v.documentNo ? await findDocument(v.documentNo) : null;
    if (typeof found === 'string') problems.documentNo = found;
    return problems;
  },
  confirm: () => ({
    title: tx.askReversal,
    description: tx.askReversalNote,
    confirmLabel: tx.requestReversal,
  }),
  savedMessage: (result) => ((result as Submitted).data.replayed ? tx.alreadySent : tx.reversalRequested),
  savedNote: tx.requestListed,
  create: async (v, ctx) => {
    const found = await findDocument(v.documentNo!);
    if (typeof found === 'string') throw new Error(found);
    return call(() =>
      api.POST('/inventory/reversals', {
        params: { header: { 'Idempotency-Key': ctx.idempotencyKey } },
        body: { documentId: found.id, reason: v.reason!, evidence: v.evidence || null },
      }),
    );
  },
  update: () => Promise.reject(new Error('A request is never edited: reject it and request again.')),
});

const legColumns = (tx: InventoryTexts, both: boolean): EoraColumn<Leg>[] => [
  ...(both ? [{ id: 'code', header: tx.document, cell: (l: Leg) => <span className="font-mono">{l.code}</span> }] : []),
  { id: 'legNo', header: tx.leg, cell: (l) => l.legNo },
  {
    id: 'locationCode',
    header: tx.location,
    lead: true,
    cell: (l) => l.locationCode,
    sub: (l) => (l.locationType.startsWith('V_') ? tx.outsideStock : undefined),
  },
  { id: 'itemCode', header: tx.item, cell: (l) => <span className="font-mono">{l.itemCode}</span> },
  { id: 'lotNo', header: tx.lot, cell: (l) => l.lotNo ?? tx.withoutLot },
  { id: 'stockStatus', header: tx.status, cell: (l) => <DomainStatusBadge domain="stock" status={l.stockStatus} /> },
  { id: 'qty', header: tx.posted, numeric: true, cell: (l) => <Quantity value={l.qty} uom={l.uomCode} /> },
  {
    id: 'undo',
    header: tx.reversal,
    numeric: true,
    critical: true,
    cell: (l) => <Quantity value={l.qty.startsWith('-') ? l.qty.slice(1) : `-${l.qty}`} uom={l.uomCode} />,
  },
];

/** Inventory → Control → Reversals: the list, or one request's page with `?request=<id>`. */
export function ReversalsScreen() {
  const request = useSearchParams()?.get('request');
  return request ? <ReversalPage key={request} id={request} /> : <TextScreen texts={inventoryText} config={reversals} />;
}

function ReversalPage({ id }: { id: string }) {
  const tx = useText(inventoryText);
  const me = useMe();
  // D-167: the Supervisor in single-operator mode decides their own request too
  const selfOk = useSelfApproval();
  const permissions = me.data?.permissions ?? [];
  const canView = READ.some((p) => permissions.includes(p));
  // D-113, doc 54 W-11: a quality supervisor decides the reversal of a QC disposition or an FG recall, the inventory approver everything else
  const approves = (type: string | undefined) =>
    permissions.includes(
      type === 'QC_DISPOSITION' ? 'quality.disposition_release.approve' : type === 'FG_RECALL' ? 'quality.fg_recall.approve' : 'inventory.reversal.approve',
    );
  const router = useRouter();
  const client = useQueryClient();
  const [notice, setNotice] = React.useState<string | null>(null);
  // one key per approval attempt of this page: a retried approval replays instead of posting twice (ADR-0014)
  const key = React.useRef(`rev-approve-${id}-${crypto.randomUUID()}`);

  const row = useQuery({
    queryKey: ['master', 'inventory.reversals', 'one', id],
    queryFn: async ({ signal }) =>
      (await querySource<ReversalRow>('inventory.reversals').list({ filters: { id }, search: '', sort: [], page: 1, pageSize: 1, view: 'all' }, signal))
        .rows[0] ?? null,
    enabled: canView,
  });
  const originalId = row.data?.originalId;
  const undone = [row.data?.originalId, row.data?.alsoReversesId].filter((d): d is string => !!d);
  const canReadLegs = permissions.includes('inventory.stock.view');
  const legs = useQuery({
    queryKey: ['master', 'inventory.movements', 'of', originalId],
    queryFn: async ({ signal }) =>
      (
        await Promise.all(
          undone.map(
            async (documentId) =>
              (
                await querySource<Leg & { version: number }>('inventory.movements').list(
                  { filters: { documentId }, search: '', sort: [{ id: 'legNo', desc: false }], page: 1, pageSize: 100, view: 'all' },
                  signal,
                )
              ).rows,
          ),
        )
      ).flat(),
    enabled: !!originalId && canReadLegs,
  });

  if (me.isPending || (canView && row.isPending)) return <LoadingState title={tx.loadingReversal} />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.reversalsDenied} description={tx.reversalsDeniedNote} />
      </div>
    );
  }
  const r = row.data;
  if (row.isError || !r) {
    return (
      <div className="p-6 max-md:p-4">
        {row.isError ? (
          <ErrorState
            title={tx.reversalNotLoaded}
            description={tx.checkConnection}
            action={
              <Button size="sm" onClick={() => void row.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        ) : (
          <EmptyState
            title={tx.reversalNotFound}
            action={
              <Button size="sm" onClick={() => router.push('/inventory/reversals')}>
                {tx.backToReversals}
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const mine = me.data?.user.id === r.requestedById;
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: tx.reverses, value: <span className="font-mono">{r.originalCode}</span> },
    ...(r.alsoReversesCode ? [{ label: tx.undoneToo, value: <span className="font-mono">{r.alsoReversesCode}</span> }] : []),
    { label: tx.documentType, value: labelOf(tx.documentTypes, r.originalType) },
    { label: tx.postedFor, value: formatDay(r.originalDate) },
    { label: tx.plant, value: r.plantCode },
    { label: tx.reason, value: r.reason },
    { label: tx.reversalDay, value: formatDay(r.effectiveDate) },
    ...(r.correction ? [{ label: tx.closedMonth, value: tx.evidenceIs(r.evidence ?? '—') }] : []),
    ...(r.status === 'REJECTED' ? [{ label: tx.rejectedBecause, value: r.rejectReason ?? '—' }] : []),
  ];

  return (
    <EnterprisePage
      title={r.code ?? tx.reversalTitle(r.originalCode)}
      description={tx.undoes(labelOf(tx.documentTypes, r.originalType), r.originalCode, r.reason)}
      meta={<DomainStatusBadge domain="document" status={r.status} />}
      actions={
        <Button onClick={() => router.push('/inventory/reversals')}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          {tx.allReversals}
        </Button>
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
      {r.status === 'SUBMITTED' && mine && !selfOk ? (
        <InlineAlert tone="info" title={tx.youRequested} className="mb-4">
          {tx.anotherDecides}
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_320px] gap-4 max-lg:grid-cols-1">
        <div className="flex min-w-0 flex-col gap-4">
          <Card>
            <CardHeader>
              <CardTitle>{tx.request}</CardTitle>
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
          <Card>
            <CardHeader>
              <CardTitle>{tx.legsUndone}</CardTitle>
            </CardHeader>
            <CardContent>
              {!canReadLegs ? (
                <InlineAlert tone="warning" title={tx.legsHidden}>
                  {tx.legsHiddenNote}
                </InlineAlert>
              ) : legs.isError ? (
                <ErrorState
                  title={tx.legsNotLoaded}
                  description={tx.legsNeeded}
                  action={
                    <Button size="sm" onClick={() => void legs.refetch()}>
                      {tx.tryAgain}
                    </Button>
                  }
                />
              ) : !legs.data ? (
                <LoadingState title={tx.loadingLegs} />
              ) : (
                <DataTable
                  label={tx.legsOf(r.originalCode)}
                  columns={legColumns(tx, !!r.alsoReversesCode)}
                  rows={legs.data}
                  getRowId={(l) => l.id}
                  rowLabel={(l) => tx.legAt(l.legNo, l.itemCode, l.locationCode)}
                  status="ready"
                  sort={[]}
                  onSortChange={() => undefined}
                  empty={<EmptyState title={tx.noLegs} />}
                />
              )}
            </CardContent>
          </Card>
        </div>
        <ApprovalPanel
          label={tx.reversal}
          approval={{ kind: 'reversal', id: r.id }}
          record={{
            status: r.status === 'POSTED' ? 'APPROVED' : r.status,
            preparedByName: r.requestedByName,
            approvedByName: r.decidedByName,
            approvedAt: r.decidedAt,
          }}
          // the approver decides only with the legs in front of them (what the reversal undoes)
          can={{ view: true, create: false, submit: false, approve: approves(r.originalType) && (!mine || selfOk) && legs.isSuccess }}
          approvedNote={tx.postedAs(r.code ?? tx.aReversal, r.originalCode)}
          rejectNote={tx.rejectNote}
          act={async () => {
            const posted = await call(() =>
              api.POST('/inventory/reversals/{reversal}/approve', { params: { path: { reversal: id }, header: { 'Idempotency-Key': key.current } } }),
            );
            key.current = `rev-approve-${id}-${crypto.randomUUID()}`;
            return posted;
          }}
          reject={(why) => call(() => api.POST('/inventory/reversals/{reversal}/reject', { params: { path: { reversal: id } }, body: { reason: why } }))}
          onDone={(message) => {
            setNotice(message === text(recordText).words.approve.did(tx.reversal) ? tx.approvedAndPosted : message);
            void client.invalidateQueries({ queryKey: ['master'] });
          }}
        />
      </div>
    </EnterprisePage>
  );
}
