'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Plus, Trash2 } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { api, ApiError, call, failureMessage, useMe } from '@eora/features/auth';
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
  useText,
  text,
} from '@eora/ui';
import { MasterEditor } from '@/modules/master/editor';
import { TextScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryAll, querySource } from '@/modules/master/source';
import type { FormValues, MasterResource } from '@/modules/master/types';
import { when } from '@/modules/master/version-ui';
import { plain, scaled } from '@/modules/delivery/ship/lots';
import { causeOptions, differenceBody } from '@/modules/production/floor/difference';
import { productionText } from '@/modules/production/text';
import { proposeIssue, type ProposedOwner } from './propose';
import { unitPrecisionError } from './resources';
import { ownerLabel } from '@/modules/inventory/owner';
import { attemptProblem, useAttempt } from '@/components/attempt';
import { LostAnswer } from '@/components/lost-answer';
import { Quantity } from '@/components/quantity';
import { labelOf } from '@/components/text/fields';
import { formatQty, formatDay } from '@/components/format';
import { useSelfApproval } from '@/modules/admin/self-approval';
import { materialsText, type MaterialsTexts } from './text';

/*
 * M4 step 3 (doc 33 §1.3, D-110, doc 04 rows 3 and 6): Materials → Material Issue and Material Return, Inventory →
 * Material at Production, on the live API. Materials issues a released work order's materials (several lots, one work
 * center of its routing) — material moves to the work center, nothing is consumed. Production asks for a return;
 * materials receives what it weighed or counted into a raw-material rack, or refuses it with the reason.
 */

type IssueRow = {
  id: string;
  code: string;
  version: number;
  status: 'POSTED' | 'REVERSED';
  plantCode: string;
  workOrderId: string;
  workOrderCode: string;
  itemCode: string;
  itemName: string;
  workCenterCode: string;
  lines: number;
  productionDate: string;
  note: string | null;
  postedByName: string | null;
  postedAt: string;
};

type ReturnStatus = 'SUBMITTED' | 'REJECTED' | 'POSTED' | 'REVERSED';

export type ReturnRow = {
  id: string;
  code: string;
  docNo: string | null;
  version: number;
  status: ReturnStatus;
  plantId: string;
  plantCode: string;
  workOrderId: string;
  workOrderCode: string;
  workCenterCode: string;
  fromLocationCode: string;
  itemCode: string;
  itemName: string;
  lotNo: string | null;
  askedQty: string;
  /** Pieces of a process counted to the end (D-173 (7)): what is not found of `countedAgainstQty` is taken off the line. */
  nothingLeft?: boolean;
  countedAgainstQty?: string | null;
  receivedQty: string | null;
  differenceQty: string | null;
  uomCode: string;
  uomDecimals: number;
  toLocationCode: string | null;
  note: string | null;
  effectiveDate: string;
  requestedById: string;
  requestedByName: string | null;
  submittedAt: string;
  decidedByName: string | null;
  decidedAt: string | null;
  rejectReason: string | null;
};

type AtProductionRow = {
  id: string;
  code: string;
  version: number;
  plantId: string;
  plantCode: string;
  workCenterId: string;
  workCenterCode: string;
  locationCode: string;
  workOrderId: string;
  workOrderCode: string;
  workOrderStatus: string;
  itemId: string;
  itemCode: string;
  itemName: string;
  lotId: string | null;
  lotNo: string | null;
  qty: string;
  uomCode: string;
  uomDecimals: number;
  lastMovedAt: string;
};

type Posted = { data: { documentId: string; docNo: string; replayed: boolean } };
type Submitted = { data: { documentId: string; replayed: boolean } };

const issueStatus = (tx: MaterialsTexts) => [
  { value: 'POSTED', label: tx.posted },
  { value: 'REVERSED', label: tx.reversed },
];

export const materialIssues = (tx: MaterialsTexts): MasterResource<IssueRow> => ({
  id: 'material-issue',
  resource: 'materials.issues',
  permission: { view: 'materials.issue.view', create: 'materials.issue.post', label: tx.issuesNoun },
  title: tx.materialIssue,
  itemLabel: tx.issues,
  singular: tx.issueOne,
  createLabel: tx.issueMaterial,
  createHref: '/materials/material-issue?new=1',
  searchPlaceholder: tx.searchIssue,
  rowLabel: (r) => `${r.code} ${r.workOrderCode} ${r.workCenterCode}`,
  openHref: (r) => `/ppic/work-orders?order=${r.workOrderId}`,
  defaultSort: [{ id: 'postedAt', desc: true }],
  filters: [PLANT_FILTER, { key: 'status', type: 'multiselect', source: 'static', label: tx.status, options: issueStatus(tx) }],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    {
      id: 'postedAt',
      header: tx.issued,
      lead: true,
      sortable: true,
      cell: (r) => when(r.postedAt),
    },
    { id: 'code', header: tx.issue, cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'workOrderCode', header: tx.workOrder, sortable: true, cell: (r) => <span className="font-mono">{r.workOrderCode}</span> },
    { id: 'itemCode', header: tx.partNo, cell: (r) => r.itemCode },
    { id: 'workCenterCode', header: tx.workCenter, cell: (r) => r.workCenterCode },
    { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
    { id: 'lines', header: tx.linesHeader, numeric: true, cell: (r) => r.lines },
    { id: 'postedByName', header: tx.by, cell: (r) => r.postedByName ?? '—' },
    { id: 'status', header: tx.status, sortable: true, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Issues are made on their own page.')),
  update: () => Promise.reject(new Error(tx.issueCorrection)),
  readOnly: () => tx.issueCorrection,
});

/** Materials → Material Issue: the list, or the issue page with `?new=1` (optionally `&wo=<id>`). */
export function MaterialIssueScreen() {
  const params = useSearchParams();
  const wo = params?.get('wo') ?? '';
  return params?.get('new') || wo ? <IssuePage key={wo} initialWo={wo} /> : <TextScreen texts={materialsText} config={materialIssues} />;
}

/** A work order as its page reads it: its materials and the work centers they may go to. */
export type WorkOrder = {
  id: string;
  code: string;
  status: string;
  /** Production customer (own, or of the delivery served): only its customer material may be issued (D-135). */
  customerCode?: string | null;
  plantId: string;
  plantCode: string;
  itemCode: string;
  itemName: string;
  qty: string;
  uomCode: string;
  dueDate: string;
  materials: {
    lineNo: number;
    itemId: string;
    itemCode: string;
    itemName: string;
    uomCode: string;
    requiredQty: string;
    issuedQty: string;
    atProductionQty: string;
    /** The unit issued, at-production and issue quantities are in: the material's base unit (the ledger posts in it). */
    baseUomCode: string;
    /** With several processes the line of the one that uses it, the only one it is issued to (doc 58 P-4). */
    workCenterId?: string | null;
  }[];
  /** Pieces of a process put away for this work order, at the work center that works on them (D-173). */
  leftovers?: { itemId: string; itemCode: string; itemName: string; uomCode: string; workCenterId: string; openQty: string }[];
  workCenters: { id: string; code: string; name: string; opSeq: number }[];
  /** The counted processes, when the work order has several (D-173). */
  stages?: { workCenterId: string }[];
};

type StockLine = {
  ownerCode?: string | null;
  ownership?: 'OWN' | 'CUSTOMER';
  id: string;
  locationId: string;
  locationCode: string;
  lotId: string | null;
  lotNo: string | null;
  availableQty: string;
  uomCode: string;
  uomDecimals: number;
};
type Line = { key: string; stockId: string; qty: string };
type IssueBody = {
  workOrderId: string;
  workCenterId: string;
  note: string | null;
  lines: { itemId: string; lotId: string | null; fromLocationId: string; qty: string }[];
};

/** What goes to one work center: the materials used there and the pieces of a process put away for it. */
export const materialsAt = (o: WorkOrder, workCenter: string): WorkOrder => ({
  ...o,
  materials: [
    ...(o.leftovers ?? [])
      .filter((l) => l.workCenterId === workCenter)
      .map((l, i) => ({ ...l, lineNo: -1 - i, requiredQty: l.openQty, issuedQty: '0', atProductionQty: '0', baseUomCode: l.uomCode })),
    ...o.materials.filter((m) => !m.workCenterId || m.workCenterId === workCenter),
  ],
});

function IssuePage({ initialWo }: { initialWo: string }) {
  const tx = useText(materialsText);
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canIssue = permissions.includes('materials.issue.post') && permissions.includes('materials.issue.create');
  const router = useRouter();
  const [woId, setWoId] = React.useState(initialWo);
  const [wcId, setWcId] = React.useState('');
  const [notice, setNotice] = React.useState<string | null>(null);
  // the order as it was offered when an answer never came: the issue may have posted, and the order read again then lacks the
  // leftovers it took. The form keeps what was sent until it is known.
  const [sent, setSent] = React.useState<WorkOrder | null>(null);
  const lost = sent !== null;

  const released = useQuery({
    queryKey: ['master', 'planning.work_orders', 'released'],
    queryFn: ({ signal }) =>
      queryAll<{ id: string; code: string; itemCode: string; qty: string; uomCode: string; dueDate: string }>(
        'planning.work_orders',
        { status: ['RELEASED', 'IN_PROGRESS'] },
        signal,
      ),
    enabled: canIssue,
  });
  const order = useQuery({
    queryKey: ['master', 'planning.work_orders', 'one', woId],
    queryFn: async () => (await call(() => api.GET('/planning/work-orders/{order}', { params: { path: { order: woId } } }))) as unknown as { data: WorkOrder },
    enabled: canIssue && !!woId,
    retry: false,
  });
  const o = order.data?.data;
  // default to the first operation's work center (D-110)
  const workCenter = wcId || o?.workCenters[0]?.id || '';
  const offered = sent ?? (o ? materialsAt(o, workCenter) : null);
  if (me.isPending) return <LoadingState title={tx.loading} />;
  if (!canIssue) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.issueDenied} description={tx.issueDeniedNote} />
      </div>
    );
  }

  return (
    <EnterprisePage
      title={tx.issueMaterial}
      actions={
        <Button onClick={() => router.push('/materials/material-issue')}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          {tx.allIssues}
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
        >
          {tx.issuedNote}
        </InlineAlert>
      ) : null}
      <Card className="mb-4">
        <CardHeader>
          <CardTitle>{tx.workOrder}</CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
            <Field
              label={tx.releasedWorkOrder}
              required
              hint={o ? tx.orderHint(o.itemCode, o.itemName, formatQty(o.qty, o.uomCode), formatDay(o.dueDate)) : undefined}
            >
              {(control) => (
                <Select
                  {...control}
                  value={woId}
                  disabled={lost}
                  onValueChange={(v) => {
                    setWoId(v);
                    setWcId('');
                  }}
                  placeholder={released.isPending ? tx.loadingDots : tx.chooseWorkOrder}
                  options={(released.data ?? []).map((w) => ({ value: w.id, label: `${w.code} · ${w.itemCode} · ${formatQty(w.qty, w.uomCode)}` }))}
                />
              )}
            </Field>
            <Field label={tx.toWorkCenter} required hint={tx.routingOrder}>
              {(control) => (
                <Select
                  {...control}
                  value={workCenter}
                  onValueChange={setWcId}
                  disabled={!o || lost}
                  placeholder={tx.chooseWorkCenter}
                  options={(o?.workCenters ?? []).map((w) => ({ value: w.id, label: `${w.code} · ${w.name} (op ${w.opSeq})` }))}
                />
              )}
            </Field>
          </div>
          {woId && order.isError ? <p className="mt-3 text-[13px] text-stat-err-fg">{tx.orderNotLoaded}</p> : null}
        </CardContent>
      </Card>

      {offered && offered.materials.length === 0 ? (
        <EmptyState title={tx.nothingUsedHere} />
      ) : offered ? (
        // another process may take other materials: what was entered for the first one does not go along
        <IssueForm
          key={`${issueKey(offered)}|${offered.stages?.length ? workCenter : ''}`}
          order={offered}
          workCenter={workCenter}
          onIssued={setNotice}
          onLost={(isLost) => setSent(isLost ? offered : null)}
        />
      ) : woId && order.isPending ? (
        <LoadingState title={tx.loadingWorkOrder} />
      ) : (
        <EmptyState title={tx.chooseReleasedOne} />
      )}
    </EnterprisePage>
  );
}

/** The order with the materials offered: they differ between the processes of one work order. */
const issueKey = (o: WorkOrder) => [o.id, ...o.materials.map((m) => m.itemId).sort()].join('|');

/**
 * The lots of a work order's materials that go to one of its work centers: on the Material Issue page and, with the oldest
 * lots proposed, on the Production page of an SPK line (D-171, doc 57 §6).
 */
export function IssueForm({
  order: o,
  workCenter,
  propose,
  onIssued,
  onLost,
}: {
  order: WorkOrder;
  workCenter: string;
  /** Propose the oldest lots, of this owner only when one is given (D-135, D-141); without it the user picks every lot. */
  propose?: { owner: ProposedOwner };
  onIssued: (message: string) => void;
  /** Whether it is unknown if the last issue was saved: the order must stay chosen meanwhile. */
  onLost?: (lost: boolean) => void;
}) {
  const tx = useText(materialsText);
  const client = useQueryClient();
  const verb = propose ? tx.takeMaterial : tx.issueMaterial;
  const [entered, setEntered] = React.useState<Record<string, Line[]> | null>(null);
  const [note, setNote] = React.useState('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [confirming, setConfirming] = React.useState(false);
  const [busy, setBusy] = React.useState(false);
  const attempt = useAttempt<IssueBody>('iss');
  const frozen = attempt.lost !== null;
  React.useEffect(() => onLost?.(frozen), [frozen, onLost]);
  const stock = useQuery({
    queryKey: ['master', 'inventory.stock', 'issue', issueKey(o)],
    queryFn: async ({ signal }) => {
      const rows = await queryAll<StockLine & { itemId: string }>(
        'inventory.stock',
        { plantId: o.plantId, itemId: o.materials.map((m) => m.itemId), locationType: 'RM_WAREHOUSE', stockStatus: 'UNRESTRICTED' },
        signal,
        // oldest lot first, in the list and in the proposal
        'lotCreatedAt',
      );
      return rows.reduce<Record<string, StockLine[]>>((acc, r) => ({ ...acc, [r.itemId]: [...(acc[r.itemId] ?? []), r] }), {});
    },
    enabled: o.materials.length > 0,
  });

  // customer material serves its own customer only (D-135): other customers' lots are not offered
  const stockOf = (itemId: string) => (stock.data?.[itemId] ?? []).filter((s) => s.ownership !== 'CUSTOMER' || s.ownerCode === o.customerCode);
  const proposed = Object.fromEntries(
    Object.entries(proposeIssue(o.materials, stockOf, propose?.owner)).map(([itemId, ls]) => [itemId, ls.map((l) => ({ key: l.stockId, ...l }))]),
  );
  // what the user entered, or the proposal while nothing was
  const lines = entered ?? (propose && stock.data ? proposed : {});
  const setLines = (change: (all: Record<string, Line[]>) => Record<string, Line[]>) => setEntered(change(lines));
  const setLine = (itemId: string, i: number, patch: Partial<Line>) =>
    setLines((all) => ({ ...all, [itemId]: (all[itemId] ?? []).map((l, j) => (j === i ? { ...l, ...patch } : l)) }));
  const addLine = (itemId: string) => setLines((all) => ({ ...all, [itemId]: [...(all[itemId] ?? []), { key: crypto.randomUUID(), stockId: '', qty: '' }] }));
  const removeLine = (itemId: string, i: number) => setLines((all) => ({ ...all, [itemId]: (all[itemId] ?? []).filter((_, j) => j !== i) }));

  const chosen = Object.entries(lines).flatMap(([itemId, ls]) => ls.map((l) => ({ itemId, ...l })));
  const check = (): string | null => {
    if (!workCenter) return tx.chooseDestination;
    if (chosen.length === 0) return tx.addALot;
    const seen = new Set<string>();
    for (const l of chosen) {
      const m = o.materials.find((x) => x.itemId === l.itemId)!;
      const s = stockOf(l.itemId).find((x) => x.id === l.stockId);
      if (!s) return tx.chooseRackLot(m.itemCode);
      if (seen.has(l.stockId)) return tx.lotOnce(m.itemCode);
      seen.add(l.stockId);
      if (!/^\d+(\.\d+)?$/.test(l.qty) || Number(l.qty) <= 0) return tx.itemAboveZero(m.itemCode);
      const precision = unitPrecisionError(l.qty, s.uomCode, s.uomDecimals);
      if (precision) return `${m.itemCode}: ${precision}`;
      if (Number(l.qty) > Number(s.availableQty))
        return tx.onlyAvailableAt(m.itemCode, formatQty(s.availableQty, s.uomCode), s.locationCode, s.lotNo ? `, lot ${s.lotNo}` : '');
    }
    return null;
  };
  const wc = o.workCenters.find((w) => w.id === workCenter);

  const request = (): IssueBody => ({
    workOrderId: o.id,
    workCenterId: workCenter,
    note: note.trim() || null,
    lines: chosen.map((l) => {
      const s = stockOf(l.itemId).find((x) => x.id === l.stockId)!;
      return { itemId: l.itemId, lotId: s.lotId, fromLocationId: s.locationId, qty: l.qty };
    }),
  });
  const issue = async (what: IssueBody) => {
    setBusy(true);
    setProblem(null);
    // what was sent stays in the form: the proposal must not change under an answer that never came
    setEntered(lines);
    try {
      const { data } = (await attempt.run(what, (key, body) =>
        call(() => api.POST('/inventory/material-issues', { params: { header: { 'Idempotency-Key': key } }, body })),
      )) as Posted;
      setEntered(null);
      setNote('');
      onIssued(data.replayed ? tx.alreadyIssued(data.docNo) : tx.wasIssued(data.docNo, wc?.code ?? tx.theWorkCenter));
    } catch (e) {
      setProblem(attemptProblem(e, tx.couldNotIssue));
    }
    setBusy(false);
    // someone else may have taken the lot: show what is there now, keep what was entered
    void client.invalidateQueries({ queryKey: ['master'] });
  };

  const body = (
    <>
      {attempt.lost ? (
        <LostAnswer busy={busy} detail={problem} onRetry={() => void issue(attempt.lost!)} className="mb-3" />
      ) : problem ? (
        <InlineAlert tone="danger" title={tx.notIssued} className="mb-3">
          {problem}
        </InlineAlert>
      ) : null}
      {propose && stock.data && chosen.length === 0 ? (
        <p className="m-0 mb-3 text-[13px] text-ink-2">{propose.owner === 'NONE' ? tx.ownersDiffer : tx.nothingProposed}</p>
      ) : null}
      {stock.isError ? <InlineAlert tone="danger" title={tx.stockNotLoaded} className="mb-3" /> : null}
      <fieldset disabled={busy || attempt.lost !== null} className="m-0 min-w-0 border-0 p-0">
        <ul className="m-0 flex list-none flex-col gap-4 p-0">
          {o.materials.map((m) => {
            const options = stockOf(m.itemId).map((s) => ({
              value: s.id,
              label: tx.stockOption(s.locationCode, s.lotNo ?? tx.noLot, formatQty(s.availableQty, s.uomCode), ownerLabel(s, tx)),
            }));
            const own = lines[m.itemId] ?? [];
            return (
              <li key={m.lineNo} className="rounded-md border border-line p-3">
                <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                  <div>
                    <span className="font-mono text-[13.5px] font-semibold text-ink">{m.itemCode}</span>
                    <span className="ml-2 text-[13px] text-ink-2">{m.itemName}</span>
                  </div>
                  <dl className="m-0 flex flex-wrap gap-x-4 text-[13px] tabular-nums">
                    <div className="flex gap-1">
                      <dt className="text-ink-2">{tx.required}</dt>
                      <dd className="m-0 text-ink">{`${formatQty(m.requiredQty, m.uomCode)}`}</dd>
                    </div>
                    <div className="flex gap-1">
                      <dt className="text-ink-2">{tx.issued}</dt>
                      <dd className="m-0 text-ink">{`${formatQty(m.issuedQty, m.baseUomCode)}`}</dd>
                    </div>
                    <div className="flex gap-1">
                      <dt className="text-ink-2">{tx.atProduction}</dt>
                      <dd className="m-0 text-ink">{`${formatQty(m.atProductionQty, m.baseUomCode)}`}</dd>
                    </div>
                  </dl>
                </div>
                {own.map((l, i) => (
                  <div key={l.key} className="mt-3 grid grid-cols-[minmax(0,1fr)_160px_auto] items-end gap-3 max-md:grid-cols-[minmax(0,1fr)_auto]">
                    <Field label={tx.rackAndLot(i + 1)} className="max-md:col-span-2">
                      {(control) => (
                        <Select
                          {...control}
                          aria-label={tx.itemRackAndLot(m.itemCode, i + 1)}
                          value={l.stockId}
                          onValueChange={(v) => setLine(m.itemId, i, { stockId: v })}
                          placeholder={options.length ? tx.chooseRackAndLot : tx.noStockInRack}
                          disabled={options.length === 0}
                          options={options}
                        />
                      )}
                    </Field>
                    <Field label={tx.quantityIn(m.baseUomCode)}>
                      {(control) => (
                        <Input
                          {...control}
                          aria-label={tx.itemQuantity(m.itemCode, i + 1, m.baseUomCode)}
                          inputMode="decimal"
                          value={l.qty}
                          onChange={(e) => setLine(m.itemId, i, { qty: e.target.value.trim() })}
                          className="tabular-nums"
                        />
                      )}
                    </Field>
                    <Button variant="ghost" aria-label={tx.removeLine(m.itemCode, i + 1)} onClick={() => removeLine(m.itemId, i)}>
                      <Trash2 aria-hidden="true" className="size-4" />
                    </Button>
                  </div>
                ))}
                <Button size="sm" className="mt-3" onClick={() => addLine(m.itemId)} disabled={stock.isPending}>
                  <Plus aria-hidden="true" className="size-4" />
                  {tx.addLot(m.itemCode)}
                </Button>
              </li>
            );
          })}
        </ul>
        <Field label={tx.note} className="mt-4" hint={tx.issueNoteHint}>
          {(control) => <Input {...control} value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} />}
        </Field>
        <div className="mt-4 flex justify-end">
          <Button
            variant="primary"
            onClick={() => {
              const why = check();
              setProblem(why);
              if (!why) setConfirming(true);
            }}
          >
            {verb}
          </Button>
        </div>
      </fieldset>
    </>
  );
  return (
    <>
      {propose ? (
        body
      ) : (
        <Card>
          <CardHeader>
            <CardTitle>{tx.materialsOf(o.code)}</CardTitle>
          </CardHeader>
          <CardContent>{body}</CardContent>
        </Card>
      )}
      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={tx.askIssue(chosen.length, wc?.code ?? tx.theWorkCenter, o.code)}
        description={tx.issueCorrectionOnly}
        confirmLabel={verb}
        onConfirm={async () => {
          await issue(request());
          setConfirming(false);
        }}
      />
    </>
  );
}

const returnStatus = (tx: MaterialsTexts) => [
  { value: 'SUBMITTED', label: tx.waitingReceipt },
  { value: 'POSTED', label: tx.received },
  { value: 'REJECTED', label: tx.refused },
  { value: 'REVERSED', label: tx.reversed },
];
const returnLabel = (r: ReturnRow) => r.docNo ?? text(materialsText).returnRequest(r.itemCode);
const BLANK_RETURN = { lineId: '', qty: '', note: '' };

async function atProductionLine(id: string): Promise<AtProductionRow | undefined> {
  return (await queryAll<AtProductionRow>('inventory.material_at_production', { id }, undefined, 'workOrderCode'))[0];
}

export const materialReturns = (tx: MaterialsTexts): MasterResource<ReturnRow> => ({
  id: 'material-return',
  resource: 'materials.returns',
  permission: { view: 'materials.return.view', create: 'materials.return.submit', label: tx.returnsNoun },
  title: tx.materialReturn,
  itemLabel: tx.returns,
  singular: tx.returnOne,
  createLabel: tx.askForReturnLong,
  searchPlaceholder: tx.searchReturn,
  rowLabel: (r) => `${returnLabel(r)} ${r.workOrderCode} ${r.itemCode} ${r.lotNo ?? tx.noLot} ${r.askedQty} ${r.uomCode}`,
  openHref: (r) => `/materials/material-return?request=${r.id}`,
  defaultSort: [{ id: 'submittedAt', desc: true }],
  filters: [PLANT_FILTER, { key: 'status', type: 'multiselect', source: 'static', label: tx.status, options: returnStatus(tx) }],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    {
      id: 'submittedAt',
      header: tx.asked,
      lead: true,
      sortable: true,
      cell: (r) => when(r.submittedAt),
    },
    { id: 'docNo', header: tx.document, cell: (r) => (r.docNo ? <span className="font-mono">{r.docNo}</span> : '—') },
    { id: 'requestedByName', header: tx.requestedBy, cell: (r) => r.requestedByName ?? '—' },
    {
      id: 'workOrderCode',
      header: tx.workOrder,
      sortable: true,
      cell: (r) => <span className="font-mono">{r.workOrderCode}</span>,
    },
    { id: 'workCenterCode', header: tx.workCenter, cell: (r) => r.workCenterCode },
    { id: 'itemCode', header: tx.material, sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'lotNo', header: tx.lot, cell: (r) => r.lotNo ?? tx.withoutLot },
    {
      id: 'askedQty',
      header: tx.asked,
      numeric: true,
      cell: (r) => <Quantity value={r.askedQty} uom={r.uomCode} />,
      sub: (r) => (r.nothingLeft ? tx.countedToEnd : undefined),
    },
    { id: 'receivedQty', header: tx.received, numeric: true, critical: true, cell: (r) => (r.receivedQty ? `${formatQty(r.receivedQty, r.uomCode)}` : '—') },
    { id: 'status', header: tx.status, sortable: true, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  fields: [
    {
      key: 'lineId',
      label: tx.materialAtProduction,
      kind: 'select',
      required: true,
      options: 'materialAtProduction',
      hint: tx.atProductionHint,
    },
    {
      key: 'qty',
      label: tx.quantity,
      kind: 'number',
      required: true,
      decimals: 6,
      positive: true,
      hint: tx.sendBackHint,
    },
    { key: 'note', label: tx.note, kind: 'text', maxLength: 500, hint: tx.returnNoteHint },
  ],
  blank: BLANK_RETURN,
  toForm: () => BLANK_RETURN,
  check: async (v): Promise<Record<string, string>> => {
    const line = v.lineId ? await atProductionLine(v.lineId) : undefined;
    if (!line) return { lineId: tx.materialGone };
    const precision = v.qty ? unitPrecisionError(v.qty, line.uomCode, line.uomDecimals) : undefined;
    if (precision) return { qty: precision };
    if (v.qty && Number(v.qty) > Number(line.qty)) return { qty: tx.orderHasAt(line.workOrderCode, formatQty(line.qty, line.uomCode), line.workCenterCode) };
    return {};
  },
  confirm: (v) => ({
    title: tx.askReturn(v.qty ?? ''),
    description: tx.nothingMovesYet,
    confirmLabel: tx.askForReturn,
  }),
  savedMessage: (result) => ((result as Submitted).data.replayed ? tx.alreadyAsked : tx.returnAsked),
  savedNote: tx.returnListed,
  create: async (v, ctx) => {
    const line = await atProductionLine(v.lineId!);
    if (!line) throw new Error(tx.materialGone);
    return call(() =>
      api.POST('/inventory/material-returns', {
        params: { header: { 'Idempotency-Key': ctx.idempotencyKey } },
        body: { workOrderId: line.workOrderId, workCenterId: line.workCenterId, itemId: line.itemId, lotId: line.lotId, qty: v.qty!, note: v.note || null },
      }),
    );
  },
  update: () => Promise.reject(new Error('A return request is received or refused, never edited.')),
});

/** Materials → Material Return: the list, or one return's page with `?request=<id>`. */
export function MaterialReturnScreen() {
  const request = useSearchParams()?.get('request');
  return request ? <ReturnPage key={request} id={request} /> : <TextScreen texts={materialsText} config={materialReturns} />;
}

function ReturnPage({ id }: { id: string }) {
  const tx = useText(materialsText);
  const me = useMe();
  // D-167: the Supervisor in single-operator mode decides their own request too
  const selfOk = useSelfApproval();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('materials.return.view');
  const canReceive = permissions.includes('materials.return.post');
  const router = useRouter();
  const client = useQueryClient();
  const [notice, setNotice] = React.useState<string | null>(null);
  const [receiving, setReceiving] = React.useState(false);
  const [refusing, setRefusing] = React.useState(false);
  const [outdated, setOutdated] = React.useState(false);

  const row = useQuery({
    queryKey: ['master', 'materials.returns', 'one', id],
    queryFn: async ({ signal }) =>
      (await querySource<ReturnRow>('materials.returns').list({ filters: { id }, search: '', sort: [], page: 1, pageSize: 1, view: 'all' }, signal)).rows[0] ??
      null,
    enabled: canView,
  });

  if (me.isPending || (canView && row.isPending)) return <LoadingState title={tx.loadingReturn} />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.returnsDenied} description={tx.returnsDeniedNote} />
      </div>
    );
  }
  const r = row.data;
  if (row.isError || !r) {
    return (
      <div className="p-6 max-md:p-4">
        {row.isError ? (
          <ErrorState
            title={tx.returnNotLoaded}
            description={tx.checkConnection}
            action={
              <Button size="sm" onClick={() => void row.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        ) : (
          <EmptyState
            title={tx.returnNotFound}
            action={
              <Button size="sm" onClick={() => router.push('/materials/material-return')}>
                {tx.backToReturns}
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const mine = me.data?.user.id === r.requestedById;
  const changed = (message: string) => {
    setNotice(message);
    void client.invalidateQueries({ queryKey: ['master'] });
  };
  /** What the warehouse does not find of a counted return; null when all of it came back, or for an ordinary return. */
  const notFound = (v: FormValues): string | null => {
    const less = r.nothingLeft && /^\d+$/.test(v.qty ?? '') ? scaled(r.countedAgainstQty ?? r.askedQty) - scaled(v.qty!) : 0n;
    return less > 0n ? plain(less) : null;
  };
  const receiveConfig: MasterResource<ReturnRow> = {
    ...materialReturns(tx),
    fields: [
      {
        key: 'toLocationId',
        label: tx.intoRack,
        kind: 'select',
        required: true,
        options: 'rmLocations',
        optionFilter: () => ({ plantId: r.plantId }),
        hint: tx.rackHint,
      },
      {
        key: 'qty',
        label: tx.receivedQuantity(r.uomCode),
        kind: 'number',
        required: true,
        decimals: r.uomDecimals,
        // production counted everything: the warehouse may find none of it
        positive: !r.nothingLeft,
        hint: r.nothingLeft
          ? Number(r.askedQty) < Number(r.countedAgainstQty)
            ? tx.countedReturn(formatQty(r.askedQty, r.uomCode), formatQty(r.countedAgainstQty!, r.uomCode))
            : tx.countedAll(formatQty(r.askedQty, r.uomCode))
          : tx.weighedHint(formatQty(r.askedQty, r.uomCode)),
      },
      ...(r.nothingLeft
        ? [
            { key: 'cause', label: tx.differenceReason, kind: 'select' as const, options: causeOptions(text(productionText)), hint: tx.differenceReasonHint },
            { key: 'note', label: tx.differenceNote, kind: 'text' as const, maxLength: 500 },
          ]
        : []),
    ],
    toForm: () => ({ toLocationId: '', qty: r.askedQty, ...(r.nothingLeft ? { cause: '', note: '' } : {}) }),
    rowAction: { label: tx.receive, permission: 'materials.return.post', deniedReason: tx.noReceiving },
    drawerTitle: () => tx.receiveReturn(returnLabel(r)),
    check: async (v): Promise<Record<string, string>> => {
      const precision = v.qty ? unitPrecisionError(v.qty, r.uomCode, r.uomDecimals) : undefined;
      if (precision) return { qty: precision };
      return notFound(v) && v.note?.trim() && !v.cause ? { cause: tx.reasonForNote } : {};
    },
    confirm: (v) => ({
      title: tx.askReceiveBack(v.qty ?? '', r.uomCode, r.itemCode),
      description: notFound(v) ? tx.takenOff(formatQty(notFound(v)!, r.uomCode)) : tx.receiveNote,
      confirmLabel: tx.receive,
    }),
    savedMessage: (result) => {
      const d = (result as { data: Posted['data'] & { difference?: { qty: string } | null } }).data;
      if (d.replayed) return tx.alreadyReceived(d.docNo);
      return d.difference ? tx.wasTakenOff(d.docNo, formatQty(d.difference.qty, r.uomCode)) : tx.wasReceived(d.docNo);
    },
    update: async (_row: ReturnRow, v: FormValues, ctx) => {
      try {
        return await call(() =>
          api.POST('/inventory/material-returns/{return}/receive', {
            params: { path: { return: id }, header: { 'Idempotency-Key': ctx.idempotencyKey } },
            body: { toLocationId: v.toLocationId!, qty: v.qty!, ...differenceBody(notFound(v) !== null, { cause: v.cause ?? '', note: v.note ?? '' }) },
          }),
        );
      } catch (e) {
        // the pieces were used or counted again since: this request can only be refused, and asked anew
        if (e instanceof ApiError && e.code === 'COUNT_OUTDATED') {
          setOutdated(true);
          setReceiving(false);
        }
        throw e;
      }
    },
  };
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: tx.workOrder, value: <span className="font-mono">{r.workOrderCode}</span> },
    { label: tx.from, value: `${r.workCenterCode} · ${r.fromLocationCode} · ${r.plantCode}` },
    { label: tx.material, value: `${r.itemCode} · ${r.itemName}` },
    { label: tx.lot, value: r.lotNo ?? tx.withoutLot },
    { label: tx.asked, value: <span className="tabular-nums">{`${formatQty(r.askedQty, r.uomCode)}`}</span> },
    ...(r.receivedQty
      ? [
          {
            label: tx.received,
            value: <span className="font-semibold tabular-nums">{tx.receivedInto(formatQty(r.receivedQty, r.uomCode), r.toLocationCode ?? '—')}</span>,
          },
          { label: tx.difference, value: <span className="tabular-nums">{`${formatQty(r.differenceQty, r.uomCode)}`}</span> },
        ]
      : []),
    { label: tx.note, value: r.note ?? '—' },
    { label: tx.askedBy, value: `${r.requestedByName ?? '—'} · ${when(r.submittedAt)}` },
    ...(r.decidedAt ? [{ label: r.status === 'REJECTED' ? tx.refusedBy : tx.receivedBy, value: `${r.decidedByName ?? '—'} · ${when(r.decidedAt)}` }] : []),
    ...(r.status === 'REJECTED' ? [{ label: tx.refusedBecause, value: r.rejectReason ?? '—' }] : []),
  ];

  return (
    <EnterprisePage
      title={returnLabel(r)}
      description={tx.returnSummary(formatQty(r.askedQty, r.uomCode), r.itemCode, r.workCenterCode, r.workOrderCode)}
      meta={<DomainStatusBadge domain="document" status={r.status} />}
      actions={
        <div className="flex flex-wrap gap-2">
          <Button onClick={() => router.push('/materials/material-return')}>
            <ArrowLeft aria-hidden="true" className="size-4" />
            {tx.allReturns}
          </Button>
          {r.status === 'SUBMITTED' && canReceive && (!mine || selfOk) ? (
            <>
              <Button variant="danger-outline" onClick={() => setRefusing(true)}>
                {tx.refuse}
              </Button>
              <Button variant="primary" onClick={() => setReceiving(true)}>
                {tx.receive}
              </Button>
            </>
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
      {outdated ? (
        <InlineAlert
          tone="danger"
          title={tx.countOutdated}
          className="mb-4"
          action={
            <Button size="sm" className="max-md:h-11" onClick={() => setRefusing(true)}>
              {tx.refuseReturn}
            </Button>
          }
        >
          {tx.countOutdatedNote}
        </InlineAlert>
      ) : null}
      {r.status === 'SUBMITTED' && mine && !selfOk ? (
        <InlineAlert tone="info" title={tx.youAsked} className="mb-4">
          {tx.youAskedNote}
        </InlineAlert>
      ) : null}
      <Card>
        <CardHeader>
          <CardTitle>{tx.returnCard}</CardTitle>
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
      <MasterEditor
        mode="dialog"
        config={receiveConfig}
        row={r}
        canEdit={canReceive}
        open={receiving}
        back={{ label: tx.back, href: '' }}
        onClose={() => setReceiving(false)}
        onSaved={(message) => {
          setReceiving(false);
          changed(message);
        }}
      />
      <ConfirmDialog
        open={refusing}
        onOpenChange={setRefusing}
        title={tx.askRefuse(returnLabel(r))}
        description={tx.refuseNote}
        confirmLabel={tx.refuseReturn}
        tone="danger"
        reason={{ label: tx.reason, minLength: 3, ...(outdated ? { proposed: tx.countOutdatedReason } : {}) }}
        onConfirm={async (why) => {
          try {
            await call(() => api.POST('/inventory/material-returns/{return}/refuse', { params: { path: { return: id } }, body: { reason: why ?? '' } }));
          } catch (e) {
            throw new Error(failureMessage(e, tx.couldNotRefuse));
          }
          setRefusing(false);
          setOutdated(false);
          changed(tx.wasRefused(returnLabel(r)));
        }}
      />
    </EnterprisePage>
  );
}

export const materialAtProduction = (tx: MaterialsTexts): MasterResource<AtProductionRow> => ({
  id: 'material-at-production',
  resource: 'inventory.material_at_production',
  permission: {
    view: 'inventory.stock.view',
    create: 'materials.issue.post',
    label: tx.materialAtProduction,
    alsoView: ['materials.issue.view', 'materials.return.view'],
  },
  noCreate: true,
  title: tx.materialAtProduction,
  itemLabel: tx.atProductionLines,
  singular: tx.atProductionLine,
  searchPlaceholder: tx.searchAtProduction,
  rowLabel: (r) => `${r.workOrderCode} ${r.workCenterCode} ${r.itemCode} ${r.lotNo ?? tx.noLot} ${r.qty} ${r.uomCode}`,
  openHref: (r) => `/ppic/work-orders?order=${r.workOrderId}`,
  defaultSort: [{ id: 'workCenterCode', desc: false }],
  filters: [PLANT_FILTER],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    {
      id: 'workCenterCode',
      header: tx.workCenter,
      lead: true,
      sortable: true,
      cell: (r) => r.workCenterCode,
    },
    { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
    { id: 'locationCode', header: tx.location, cell: (r) => r.locationCode },
    {
      id: 'workOrderCode',
      header: tx.workOrder,
      sortable: true,
      cell: (r) => <span className="font-mono">{r.workOrderCode}</span>,
      sub: (r) => labelOf(tx.orderStatuses, r.workOrderStatus),
    },
    { id: 'itemName', header: tx.materialName, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName ?? undefined },
    { id: 'itemCode', header: tx.materialCode, sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'lotNo', header: tx.lot, sortable: true, cell: (r) => r.lotNo ?? tx.withoutLot },
    { id: 'qty', header: tx.quantity, numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    { id: 'lastMovedAt', header: tx.lastMoved, sortable: true, cell: (r) => when(r.lastMovedAt) },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Material comes here by an issue.')),
  update: () => Promise.reject(new Error(tx.leavesBy)),
  readOnly: () => tx.leavesBy,
});
