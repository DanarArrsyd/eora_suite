'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Plus, Trash2 } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { ConfirmDialog, DataTable, DomainStatusBadge, EnterprisePage, type EoraColumn } from '@eora/features/patterns';
import {
  Badge,
  Button,
  Card,
  Checkbox,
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
  useLocale,
  useText,
} from '@eora/ui';
import { TextScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryAll } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { when } from '@/modules/master/version-ui';
import { unitPrecisionError } from '@/modules/materials/resources';
import { SemiFinishedLocationField } from '@/modules/materials/semi-finished-location-field';
import { NgPlaceField } from '@/modules/quality/repair-parts';
import { Quantity } from '@/components/quantity';
import { formatQty, formatDay } from '@/components/format';
import { optionsOf } from '@/components/text/fields';
import { serverReasons } from '@/modules/ppic/server-reasons';
import { productionText, type ProductionTexts } from './text';

/*
 * M4 step 4 (doc 33 §1.4, D-111, doc 04 rows 5 and 8, ADR-0003): Production → Production Runs and Production Postings on
 * the live API. The production leader opens a run for a released work order at a work center of its routing, posts what
 * was consumed (measured: weighed or counted what is left, or weighed what was used, with evidence), made (good, NG
 * rework, NG reject pieces) and scrapped (kg with a reason), and closes the run. Nothing is consumed automatically.
 */

type RunStatus = 'OPEN' | 'CLOSED' | 'CANCELLED';

export type RunRow = {
  id: string;
  code: string;
  version: number;
  status: RunStatus;
  plantId: string;
  plantCode: string;
  workOrderId: string;
  workOrderCode: string;
  workOrderStatus: string;
  itemId: string;
  itemCode: string;
  itemName: string;
  itemType: string;
  uomCode: string;
  uomDecimals: number;
  inspectionRequired: boolean;
  workCenterCode: string;
  machineCode: string | null;
  goodQty: string;
  ngReworkQty: string;
  ngRejectQty: string;
  postings: number;
  note: string | null;
  openedByName: string | null;
  openedAt: string;
  closedAt: string | null;
  closedByName: string | null;
  cancelReason: string | null;
};

type AtWorkCenter = {
  itemId: string;
  itemCode: string;
  itemName: string;
  lotId: string | null;
  lotNo: string | null;
  qty: string;
  uomCode: string;
  uomDecimals: number;
};
type Run = RunRow & {
  atWorkCenter: AtWorkCenter[];
  plantToday: string;
  pairedOutput?: { itemCode: string; itemName: string; inspectionRequired: boolean } | null;
};

type PostingRow = {
  id: string;
  code: string;
  version: number;
  status: 'POSTED' | 'REVERSED';
  plantCode: string;
  runId: string;
  runCode: string;
  workOrderCode: string;
  itemCode: string;
  uomCode: string;
  workCenterCode: string;
  productionDate: string;
  shiftCode: string | null;
  goodQty: string;
  ngReworkQty: string;
  ngRejectQty: string;
  scrapSummary: string | null;
  outputLotNo: string | null;
  /** D-144 B-1: consumed by difference; its reconciliation case. */
  provisional: boolean;
  reconCaseCode: string | null;
  /** M5 step 8 (doc 02, ADR-0005): theoretical output and indicators; NOT_CALCULABLE names what is missing. */
  theoreticalQty: string | null;
  gyv: string | null;
  gyvPct: string | null;
  gyvStatus: Indicator | null;
  pvs: string | null;
  pvsStatus: Indicator | null;
  umvKg: string | null;
  umvPct: string | null;
  umvStatus: Indicator | null;
  varianceMissing: string | null;
  overReported: boolean;
  correctsCode: string | null;
  postedByName: string | null;
  postedAt: string;
};

type Indicator = 'NOT_CALCULABLE' | 'PROVISIONAL' | 'FINAL';

/** One indicator in a cell: the value (signed) with its %, or "Not calculable"; provisional until the WO closes (ADR-0005). */
function indicator(tx: ProductionTexts, value: string | null, pct: string | null, status: Indicator | null, unit: string): React.ReactNode {
  if (!status) return '—';
  if (status === 'NOT_CALCULABLE' || value === null) return <Badge tone="neutral">{tx.notCalculable}</Badge>;
  const signed = Number(value) > 0 ? `+${formatQty(value, unit)}` : formatQty(value, unit);
  return (
    <span className="inline-flex flex-col items-end">
      <span className="tabular-nums">{signed}</span>
      <span className="text-xs text-ink-2">{`${pct === null ? '—' : `${pct}%`}${status === 'PROVISIONAL' ? ` · ${tx.provisionalNote}` : ''}`}</span>
    </span>
  );
}

/** ADR-0003 methods; by difference (D-144 B-1) consumes all of the lot here and opens a reconciliation case. */
const BY_DIFFERENCE = 'UNMEASURED_BY_DIFFERENCE' as const;
const runStatuses = (tx: ProductionTexts) => [
  { value: 'OPEN', label: tx.open },
  { value: 'CLOSED', label: tx.closed },
  { value: 'CANCELLED', label: tx.cancelled },
];
const ifMatch = (version: number) => ({ 'If-Match': `"${version}"` });
const runStatus = (s: RunStatus) => s;

export const productionRuns = (tx: ProductionTexts): MasterResource<RunRow> => ({
  id: 'runs',
  resource: 'production.runs',
  permission: { view: 'production.run.view', create: 'production.run.post', label: tx.runsNoun },
  title: tx.productionRuns,
  itemLabel: tx.runs,
  singular: tx.runOne,
  createLabel: tx.openRun,
  createHref: '/production/runs?new=1',
  searchPlaceholder: tx.searchRun,
  rowLabel: (r) => `${r.code} ${r.workOrderCode} ${r.workCenterCode}`,
  openHref: (r) => `/production/runs?run=${r.id}`,
  defaultSort: [{ id: 'openedAt', desc: true }],
  filters: [PLANT_FILTER, { key: 'status', type: 'multiselect', source: 'static', label: tx.status, options: runStatuses(tx) }],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'openedAt', header: tx.opened, lead: true, sortable: true, cell: (r) => when(r.openedAt) },
    { id: 'code', header: tx.run, cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'workOrderCode', header: tx.workOrder, sortable: true, cell: (r) => <span className="font-mono">{r.workOrderCode}</span> },
    { id: 'itemCode', header: tx.partNo, cell: (r) => r.itemCode },
    { id: 'workCenterCode', header: tx.workCenter, sortable: true, cell: (r) => r.workCenterCode },
    { id: 'machineCode', header: tx.machine, cell: (r) => r.machineCode ?? '—' },
    { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
    { id: 'goodQty', header: tx.good, numeric: true, critical: true, cell: (r) => <Quantity value={r.goodQty} uom={r.uomCode} /> },
    { id: 'ngQty', header: tx.ng, numeric: true, cell: (r) => `${Number(r.ngReworkQty) + Number(r.ngRejectQty)} ${r.uomCode}` },
    { id: 'status', header: tx.status, sortable: true, cell: (r) => <DomainStatusBadge domain="document" status={runStatus(r.status)} /> },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Runs are opened on their own page.')),
  update: () => Promise.reject(new Error(tx.runReadOnly)),
  readOnly: () => tx.runReadOnly,
});

export const productionPostings = (tx: ProductionTexts): MasterResource<PostingRow> => ({
  id: 'postings',
  resource: 'production.postings',
  permission: { view: 'production.posting.view', create: 'production.posting.post', label: tx.postingsNoun },
  noCreate: true,
  title: tx.productionPostings,
  itemLabel: tx.postingsLower,
  singular: tx.postingOne,
  searchPlaceholder: tx.searchPosting,
  rowLabel: (r) => `${r.code} ${r.runCode} ${r.workOrderCode}`,
  openHref: (r) => `/production/runs?run=${r.runId}`,
  defaultSort: [{ id: 'postedAt', desc: true }],
  filters: [PLANT_FILTER],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'postedAt', header: tx.posted, lead: true, sortable: true, cell: (r) => when(r.postedAt) },
    { id: 'code', header: tx.posting, cell: (r) => <span className="font-mono">{r.code}</span> },
    {
      id: 'productionDate',
      header: tx.productionDate,
      sortable: true,
      cell: (r) => formatDay(r.productionDate),
      sub: (r) => (r.shiftCode ? tx.shift(r.shiftCode) : undefined),
    },
    { id: 'workOrderCode', header: tx.workOrder, sortable: true, cell: (r) => <span className="font-mono">{r.workOrderCode}</span> },
    { id: 'runCode', header: tx.run, cell: (r) => <span className="font-mono">{r.runCode}</span> },
    { id: 'goodQty', header: tx.good, numeric: true, critical: true, cell: (r) => <Quantity value={r.goodQty} uom={r.uomCode} /> },
    { id: 'ngQty', header: tx.ng, numeric: true, cell: (r) => `${Number(r.ngReworkQty) + Number(r.ngRejectQty)} ${r.uomCode}` },
    { id: 'scrapSummary', header: tx.scrap, numeric: true, cell: (r) => r.scrapSummary ?? '—' },
    { id: 'status', header: tx.status, sortable: true, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Postings are made on their run.')),
  update: () => Promise.reject(new Error(tx.postingReadOnly)),
  readOnly: () => tx.postingReadOnly,
});

/** Production → Production Runs: the list, a run with `?run=<id>`, or opening one with `?new=1` (optionally `&wo=<id>`). */
export function ProductionRunsScreen() {
  const params = useSearchParams();
  const run = params?.get('run');
  if (run) return <RunPage key={run} id={run} />;
  if (params?.get('new') || params?.get('wo')) return <OpenRunPage initialWo={params?.get('wo') ?? ''} />;
  return <TextScreen texts={productionText} config={productionRuns} />;
}

/** The first field message of a refused request, or its explanation. */
function refusal(e: unknown, fallback: string): string {
  if (e instanceof ApiError) {
    const errors = (e.problem as { errors?: Record<string, string[]> } | undefined)?.errors;
    const first = errors ? Object.values(errors)[0]?.[0] : undefined;
    if (first) return first;
  }
  return failureMessage(e, fallback);
}

type WorkOrder = {
  id: string;
  code: string;
  itemCode: string;
  itemName: string;
  qty: string;
  uomCode: string;
  workCenters: { id: string; code: string; name: string; opSeq: number }[];
};

function OpenRunPage({ initialWo }: { initialWo: string }) {
  const tx = useText(productionText);
  const me = useMe();
  const can = (me.data?.permissions ?? []).includes('production.run.post');
  const router = useRouter();
  const [woId, setWoId] = React.useState(initialWo);
  const [wcId, setWcId] = React.useState('');
  const [note, setNote] = React.useState('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);
  const orders = useQuery({
    queryKey: ['master', 'planning.work_orders', 'producible'],
    queryFn: ({ signal }) =>
      queryAll<{ id: string; code: string; itemCode: string; itemName: string; qty: string; uomCode: string }>(
        'planning.work_orders',
        { status: ['RELEASED', 'IN_PROGRESS'] },
        signal,
      ),
    enabled: can,
  });
  const order = useQuery({
    queryKey: ['master', 'planning.work_orders', 'one', woId],
    queryFn: async () => (await call(() => api.GET('/planning/work-orders/{order}', { params: { path: { order: woId } } }))) as unknown as { data: WorkOrder },
    enabled: can && !!woId,
    retry: false,
  });
  const o = order.data?.data;
  const workCenter = wcId || o?.workCenters[0]?.id || '';

  if (me.isPending) return <LoadingState title={tx.loading} />;
  if (!can) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.openRunDenied} description={tx.openRunDeniedNote} />
      </div>
    );
  }
  const open = async () => {
    setBusy(true);
    try {
      const created = (await call(() =>
        api.POST('/production/runs', { body: { workOrderId: woId, workCenterId: workCenter, machineId: null, note: note.trim() || null } }),
      )) as unknown as { data: { id: string } };
      router.push(`/production/runs?run=${created.data.id}`);
    } catch (e) {
      setProblem(refusal(e, tx.couldNotOpen));
      setBusy(false);
    }
  };

  return (
    <EnterprisePage
      title={tx.openRun}
      actions={
        <Button onClick={() => router.push('/production/runs')}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          {tx.allRuns}
        </Button>
      }
    >
      {problem ? (
        <InlineAlert tone="danger" title={tx.notOpened} className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      <Card>
        <CardContent className="pt-5">
          <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
            <Field label={tx.workOrder} required hint={o ? `${o.itemCode} · ${o.itemName} · ${formatQty(o.qty, o.uomCode)}` : tx.releasedOrRunning}>
              {(control) => (
                <Select
                  {...control}
                  value={woId}
                  onValueChange={(v) => {
                    setWoId(v);
                    setWcId('');
                    setProblem(null);
                  }}
                  placeholder={orders.isPending ? tx.loadingDots : tx.chooseWorkOrder}
                  // WO no · part name · qty; the part number stays searchable
                  options={(orders.data ?? []).map((w) => ({
                    value: w.id,
                    label: `${w.code} · ${w.itemName} · ${formatQty(w.qty, w.uomCode)}`,
                    keywords: w.itemCode,
                  }))}
                />
              )}
            </Field>
            <Field label={tx.workCenter} required hint={tx.routingProposed}>
              {(control) => (
                <Select
                  {...control}
                  value={workCenter}
                  onValueChange={setWcId}
                  disabled={!o}
                  placeholder={tx.chooseWorkCenter}
                  options={(o?.workCenters ?? []).map((w) => ({ value: w.id, label: `${w.code} · ${w.name} (op ${w.opSeq})` }))}
                />
              )}
            </Field>
            <Field label={tx.note} className="col-span-2 max-md:col-span-1" hint={tx.openNoteHint}>
              {(control) => <Input {...control} value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} />}
            </Field>
          </div>
          <div className="mt-4 flex justify-end">
            <Button variant="primary" disabled={!woId || !workCenter || busy} onClick={() => void open()}>
              {busy ? tx.opening : tx.openRun}
            </Button>
          </div>
        </CardContent>
      </Card>
    </EnterprisePage>
  );
}

type Consumption = { key: string; line: string; method: string; qty: string; evidence: string };
type Scrap = { key: string; itemId: string; qty: string; reasonCode: string; note: string };
const lineKey = (m: AtWorkCenter) => `${m.itemId}|${m.lotId ?? ''}`;

function RunPage({ id }: { id: string }) {
  const tx = useText(productionText);
  const locale = useLocale();
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('production.run.view');
  const canRun = permissions.includes('production.run.post');
  const canPost = permissions.includes('production.posting.post');
  const router = useRouter();
  const client = useQueryClient();
  const [notice, setNotice] = React.useState<string | null>(null);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [ask, setAsk] = React.useState<null | 'post' | 'close' | 'cancel'>(null);
  const [consumptions, setConsumptions] = React.useState<Consumption[]>([]);
  const [good, setGood] = React.useState('');
  const [semiFinishedLocationId, setSemiFinishedLocationId] = React.useState('');
  const [ngRework, setNgRework] = React.useState('');
  const [ngReject, setNgReject] = React.useState('');
  // doc 54 W-2: empty while the plant's usual repair and NG area apply
  const [reworkLocationId, setReworkLocationId] = React.useState('');
  const [ngLocationId, setNgLocationId] = React.useState('');
  const [pairedGood, setPairedGood] = React.useState('');
  const [pairedNgRework, setPairedNgRework] = React.useState('');
  const [pairedNgReject, setPairedNgReject] = React.useState('');
  const [scrap, setScrap] = React.useState<Scrap[]>([]);
  // D-144 B-5: the leader confirms no process scrap (makes UMV calculable without a scrap line)
  const [noScrap, setNoScrap] = React.useState(false);
  // BR-OUT-07 (D-144 B-2): asked when the server finds more pieces than the consumed material allows
  const [overAsked, setOverAsked] = React.useState(false);
  const [overReason, setOverReason] = React.useState('');
  const [corrects, setCorrects] = React.useState('');
  const [note, setNote] = React.useState('');
  // one key per posting attempt: a retried post replays instead of posting twice (ADR-0014)
  const key = React.useRef(`prd-${crypto.randomUUID()}`);

  const run = useQuery({
    queryKey: ['master', 'production.runs', 'one', id],
    queryFn: async () => (await call(() => api.GET('/production/runs/{run}', { params: { path: { run: id } } }))) as unknown as { data: Run },
    enabled: canView,
    retry: false,
  });
  const postings = useQuery({
    queryKey: ['master', 'production.postings', 'run', id],
    queryFn: ({ signal }) => queryAll<PostingRow>('production.postings', { runId: id }, signal, 'postedAt'),
    enabled: canView && permissions.includes('production.posting.view'),
  });
  const scrapItems = useQuery({
    queryKey: ['master', 'core.items', 'scrap'],
    queryFn: ({ signal }) =>
      queryAll<{ id: string; code: string; name: string; baseUomCode: string; baseUomDecimals: number }>(
        'core.items',
        { itemType: 'SCRAP', status: 'ACTIVE' },
        signal,
      ),
    enabled: canPost,
  });
  const r = run.data?.data;

  if (me.isPending || (canView && run.isPending)) return <LoadingState title={tx.loadingRun} />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.runsDenied} description={tx.runsDeniedNote} />
      </div>
    );
  }
  if (!r) {
    const missing = run.error instanceof ApiError && run.error.status === 404;
    return (
      <div className="p-6 max-md:p-4">
        {missing ? (
          <EmptyState
            title={tx.runNotFound}
            action={
              <Button size="sm" onClick={() => router.push('/production/runs')}>
                {tx.backToRuns}
              </Button>
            }
          />
        ) : (
          <ErrorState
            title={tx.runNotLoaded}
            description={tx.checkConnection}
            action={
              <Button size="sm" onClick={() => void run.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const changed = (message: string) => {
    setNotice(message);
    setProblem(null);
    void client.invalidateQueries({ queryKey: ['master'] });
  };
  const lineOf = (k: string) => r.atWorkCenter.find((m) => lineKey(m) === k);
  const reversed = (postings.data ?? []).filter((p) => p.status === 'REVERSED');
  const scrapItem = (itemId: string) => scrapItems.data?.find((i) => i.id === itemId);

  const reworks = Number(ngRework) > 0 || Number(pairedNgRework) > 0;
  const rejects = Number(ngReject) > 0 || Number(pairedNgReject) > 0;
  const needsDestination =
    r.itemType === 'SEMI_FINISHED' &&
    ((!r.inspectionRequired && Number(good) > 0) || (Boolean(r.pairedOutput) && !r.pairedOutput?.inspectionRequired && Number(pairedGood) > 0));
  const check = (): string | null => {
    if (r.status === 'CLOSED' && !corrects) return tx.closedOnlyCorrection;
    if (consumptions.length === 0) return tx.enterConsumed;
    const seen = new Set<string>();
    for (const c of consumptions) {
      const m = lineOf(c.line);
      if (!m) return tx.chooseEachMaterial;
      const label = `${m.itemCode}${m.lotNo ? ` ${m.lotNo}` : ''}`;
      if (seen.has(c.line)) return tx.lotOnce(label);
      seen.add(c.line);
      if (!c.method) return tx.chooseMeasured(label);
      if (c.method === BY_DIFFERENCE) {
        if (c.evidence.trim().length < 3) return tx.whyUnmeasured(label);
        continue;
      }
      if (!/^\d+(\.\d+)?$/.test(c.qty)) return tx.enterMeasured(label);
      const precision = unitPrecisionError(c.qty, m.uomCode, m.uomDecimals);
      if (precision) return tx.itemProblem(label, precision);
      const used = c.method === 'WEIGHED_CONSUMED' ? Number(c.qty) : Number(m.qty) - Number(c.qty);
      if (used <= 0) return c.method === 'WEIGHED_CONSUMED' ? tx.enterUsed(label) : tx.leftLess(label, formatQty(m.qty, m.uomCode));
      if (used > Number(m.qty)) return tx.onlyAtWorkCenter(label, formatQty(m.qty, m.uomCode));
      if (!c.evidence.trim()) return tx.enterEvidence(label);
    }
    for (const [label, v] of [
      [tx.good, good],
      [tx.ngRework, ngRework],
      [tx.ngReject, ngReject],
      [tx.secondGood, pairedGood],
      [tx.secondRework, pairedNgRework],
      [tx.secondReject, pairedNgReject],
    ] as const) {
      if (v && (!/^\d+(\.\d+)?$/.test(v) || unitPrecisionError(v, r.uomCode, r.uomDecimals))) return tx.enterQtyIn(label, r.uomCode);
    }
    for (const s of scrap) {
      const item = scrapItem(s.itemId);
      if (!item) return tx.chooseScrapItems;
      if (!/^\d+(\.\d+)?$/.test(s.qty) || Number(s.qty) <= 0) return tx.scrapWeight(item.code);
      if (!s.reasonCode) return tx.chooseReasonOf(item.code);
      if (s.reasonCode === 'OTHER' && s.note.trim().length < 3) return tx.explainScrap(item.code);
    }
    if (![good, ngRework, ngReject, pairedGood, pairedNgRework, pairedNgReject].some(Number) && scrap.length === 0) return tx.enterMade;
    if (needsDestination && !semiFinishedLocationId) {
      return tx.chooseSemiFinished;
    }
    return null;
  };

  const post = async () => {
    const posted = (await call(() =>
      api.POST('/production/postings', {
        params: { header: { 'Idempotency-Key': key.current } },
        body: {
          runId: id,
          consumptions: consumptions.map((c) => {
            const m = lineOf(c.line)!;
            return c.method === BY_DIFFERENCE
              ? { itemId: m.itemId, lotId: m.lotId, method: BY_DIFFERENCE, evidence: c.evidence.trim() }
              : { itemId: m.itemId, lotId: m.lotId, method: c.method as 'WEIGHED_REMAINING', qty: c.qty, evidence: c.evidence.trim() };
          }),
          goodQty: good || null,
          ...(needsDestination && semiFinishedLocationId ? { semiFinishedLocationId } : {}),
          ...(r.pairedOutput
            ? { pairedGoodQty: pairedGood || null, pairedNgReworkQty: pairedNgRework || null, pairedNgRejectQty: pairedNgReject || null }
            : {}),
          ngReworkQty: ngRework || null,
          ngRejectQty: ngReject || null,
          ...(reworks && reworkLocationId ? { reworkLocationId } : {}),
          ...(rejects && ngLocationId ? { ngLocationId } : {}),
          scrap: scrap.map((s) => ({ itemId: s.itemId, qty: s.qty, reasonCode: s.reasonCode as 'SKELETON', note: s.note.trim() || null })),
          correctsPostingId: corrects || null,
          note: note.trim() || null,
          ...(noScrap && scrap.length === 0 ? { noScrap: true } : {}),
          ...(overAsked && overReason.trim() ? { overReportReason: overReason.trim() } : {}),
        },
      }),
    )) as { data: { docNo: string; replayed: boolean; lotNo: string | null; outputLots?: { itemCode: string; lotNo: string }[] } };
    key.current = `prd-${crypto.randomUUID()}`;
    setConsumptions([]);
    setGood('');
    setNgRework('');
    setNgReject('');
    setReworkLocationId('');
    setNgLocationId('');
    setPairedGood('');
    setPairedNgRework('');
    setPairedNgReject('');
    setScrap([]);
    setNoScrap(false);
    setOverAsked(false);
    setOverReason('');
    setCorrects('');
    setNote('');
    const pairedLots = r.pairedOutput ? posted.data.outputLots?.map((lot) => `${lot.itemCode} · ${lot.lotNo}`).join(', ') : null;
    changed(
      posted.data.replayed
        ? tx.alreadyPosted(posted.data.docNo)
        : tx.wasPosted(posted.data.docNo, pairedLots ? tx.outputLots(pairedLots) : posted.data.lotNo ? tx.outputLotIs(posted.data.lotNo) : ''),
    );
  };
  const act = (action: 'close' | 'cancel', body?: { reason: string }) =>
    call(() =>
      api.POST(`/production/runs/{run}/actions/${action}` as '/production/runs/{run}/actions/close', {
        params: { path: { run: id } },
        headers: ifMatch(r.version),
        ...(body ? { body: body as never } : {}),
      }),
    ).catch((e: unknown) => {
      throw new Error(failureMessage(e, tx.couldNotChange));
    });

  const atColumns: EoraColumn<AtWorkCenter>[] = [
    { id: 'itemName', header: tx.materialName, lead: true, textCol: true, cell: (m) => m.itemName, title: (m) => m.itemName ?? undefined },
    { id: 'itemCode', header: tx.materialCode, cell: (m) => <span className="font-mono">{m.itemCode}</span> },
    { id: 'lotNo', header: tx.lot, cell: (m) => m.lotNo ?? tx.withoutLot },
    { id: 'qty', header: tx.atTheWorkCenter, numeric: true, critical: true, cell: (m) => <Quantity value={m.qty} uom={m.uomCode} /> },
  ];
  const postingColumns: EoraColumn<PostingRow>[] = [
    {
      id: 'code',
      header: tx.posting,
      lead: true,
      cell: (p) => <span className="font-mono">{p.code}</span>,
      sub: (p) => (p.correctsCode ? tx.corrects(p.correctsCode) : formatDay(p.productionDate)),
    },
    { id: 'goodQty', header: tx.good, numeric: true, cell: (p) => <Quantity value={p.goodQty} uom={p.uomCode} /> },
    { id: 'ngQty', header: tx.ng, numeric: true, cell: (p) => `${Number(p.ngReworkQty) + Number(p.ngRejectQty)} ${p.uomCode}` },
    { id: 'scrapSummary', header: tx.scrap, numeric: true, cell: (p) => p.scrapSummary ?? '—' },
    { id: 'outputLotNo', header: tx.outputLot, cell: (p) => p.outputLotNo ?? '—' },
    {
      id: 'theoreticalQty',
      header: tx.theoretical,
      numeric: true,
      cell: (p) => (
        <span className="inline-flex flex-col items-end">
          {p.theoreticalQty === null ? '—' : <Quantity value={p.theoreticalQty} uom={p.uomCode} />}
          {p.varianceMissing ? <span className="max-w-56 text-right text-xs text-ink-2">{tx.missing(serverReasons(p.varianceMissing, locale))}</span> : null}
        </span>
      ),
    },
    { id: 'gyv', header: tx.gyv, numeric: true, cell: (p) => indicator(tx, p.gyv, p.gyvPct, p.gyvStatus, p.uomCode) },
    { id: 'umvKg', header: tx.umv, numeric: true, cell: (p) => indicator(tx, p.umvKg, p.umvPct, p.umvStatus, 'KG') },
    {
      id: 'status',
      header: tx.status,
      cell: (p) => (
        <span className="inline-flex flex-wrap items-center gap-1">
          <DomainStatusBadge domain="document" status={p.status} />
          {p.provisional ? <Badge tone="warning">{tx.provisional(p.reconCaseCode ? ` · ${p.reconCaseCode}` : '')}</Badge> : null}
          {p.overReported ? <Badge tone="warning">{tx.overReported}</Badge> : null}
        </span>
      ),
    },
  ];
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: tx.workOrder, value: <span className="font-mono">{r.workOrderCode}</span> },
    { label: tx.makes, value: r.pairedOutput ? `${r.itemCode} + ${r.pairedOutput.itemCode}` : `${r.itemCode} · ${r.itemName}` },
    { label: tx.workCenter, value: `${r.workCenterCode}${r.machineCode ? ` · ${r.machineCode}` : ''} · ${r.plantCode}` },
    {
      label: tx.goodGoesTo,
      value: r.inspectionRequired ? tx.toQcWaiting : r.itemType === 'SEMI_FINISHED' ? tx.toMaterials : tx.toQcReleased,
    },
    { label: tx.madeSoFar, value: tx.madeSummary(r.goodQty, r.ngReworkQty, formatQty(r.ngRejectQty, r.uomCode)) },
    { label: tx.opened, value: `${when(r.openedAt)}${r.openedByName ? ` · ${r.openedByName}` : ''}` },
    ...(r.closedAt
      ? [{ label: r.status === 'CANCELLED' ? tx.cancelled : tx.closed, value: `${when(r.closedAt)}${r.closedByName ? ` · ${r.closedByName}` : ''}` }]
      : []),
    ...(r.cancelReason ? [{ label: tx.cancelledBecause, value: r.cancelReason }] : []),
    ...(r.note ? [{ label: tx.note, value: r.note }] : []),
  ];
  const lineOptions = r.atWorkCenter.map((m) => ({ value: lineKey(m), label: tx.lineHere(m.itemCode, m.lotNo ?? tx.noLot, formatQty(m.qty, m.uomCode)) }));
  const qtyField = (label: string, value: string, set: (v: string) => void) => (
    <Field label={`${label} (${r.uomCode})`}>
      {(control) => <Input {...control} inputMode="decimal" className="tabular-nums" value={value} onChange={(e) => set(e.target.value.trim())} />}
    </Field>
  );

  return (
    <EnterprisePage
      title={r.code}
      description={tx.runSummary(r.workOrderCode, r.itemCode, r.workCenterCode)}
      meta={<DomainStatusBadge domain="document" status={runStatus(r.status)} />}
      actions={
        <div className="flex flex-wrap gap-2">
          <Button onClick={() => router.push('/production/runs')}>
            <ArrowLeft aria-hidden="true" className="size-4" />
            {tx.allRuns}
          </Button>
          {r.status === 'OPEN' && canRun && r.postings === 0 ? (
            <Button variant="danger-outline" onClick={() => setAsk('cancel')}>
              {tx.cancelRun}
            </Button>
          ) : null}
          {r.status === 'OPEN' && canRun && r.postings > 0 ? <Button onClick={() => setAsk('close')}>{tx.closeRun}</Button> : null}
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
      <div className="grid grid-cols-[minmax(0,1fr)_340px] gap-4 max-lg:grid-cols-1">
        <div className="flex min-w-0 flex-col gap-4">
          <Card>
            <CardHeader>
              <CardTitle>{tx.materialHere}</CardTitle>
            </CardHeader>
            <CardContent>
              <DataTable
                label={tx.materialOfAt(r.workOrderCode, r.workCenterCode)}
                columns={atColumns}
                rows={r.atWorkCenter}
                getRowId={lineKey}
                rowLabel={(m) => `${m.itemCode} ${m.lotNo ?? tx.noLot} ${m.qty} ${m.uomCode}`}
                status="ready"
                sort={[]}
                onSortChange={() => undefined}
                empty={<EmptyState title={tx.noMaterialHere} />}
              />
            </CardContent>
          </Card>
          {(r.status === 'OPEN' || (r.status === 'CLOSED' && reversed.length > 0)) && canPost ? (
            <Card>
              <CardHeader>
                <CardTitle>{r.status === 'CLOSED' ? tx.postCorrection : tx.postProduction}</CardTitle>
              </CardHeader>
              <CardContent>
                <h3 className="m-0 text-[13.5px] font-semibold text-ink">{tx.consumedMeasured}</h3>
                <p className="m-0 mt-1 text-[13px] text-ink-2">{tx.consumedNote}</p>
                {consumptions.map((c, i) => (
                  <div key={c.key} className="mt-3 grid grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_120px_minmax(0,1fr)_auto] items-end gap-3 max-lg:grid-cols-2">
                    <Field label={tx.materialAndLot(i + 1)}>
                      {(control) => (
                        <Select
                          {...control}
                          value={c.line}
                          onValueChange={(v) => setConsumptions((all) => all.map((x, j) => (j === i ? { ...x, line: v } : x)))}
                          placeholder={tx.chooseMaterial}
                          options={lineOptions}
                        />
                      )}
                    </Field>
                    <Field label={tx.howMeasured(i + 1)}>
                      {(control) => (
                        <Select
                          {...control}
                          value={c.method}
                          onValueChange={(v) => setConsumptions((all) => all.map((x, j) => (j === i ? { ...x, method: v } : x)))}
                          placeholder={tx.choose}
                          options={optionsOf(tx.methods)}
                        />
                      )}
                    </Field>
                    <Field
                      label={`${c.method === BY_DIFFERENCE ? tx.usedAll : c.method === 'WEIGHED_CONSUMED' ? tx.used : tx.left} ${i + 1}${lineOf(c.line) ? ` (${lineOf(c.line)!.uomCode})` : ''}`}
                    >
                      {(control) => (
                        <Input
                          {...control}
                          inputMode="decimal"
                          className="tabular-nums"
                          readOnly={c.method === BY_DIFFERENCE}
                          value={c.method === BY_DIFFERENCE ? (lineOf(c.line)?.qty ?? '') : c.qty}
                          onChange={(e) => setConsumptions((all) => all.map((x, j) => (j === i ? { ...x, qty: e.target.value.trim() } : x)))}
                        />
                      )}
                    </Field>
                    <Field label={`${c.method === BY_DIFFERENCE ? tx.reason : tx.evidence} ${i + 1}`}>
                      {(control) => (
                        <Input
                          {...control}
                          maxLength={200}
                          placeholder={c.method === BY_DIFFERENCE ? tx.whyNotMeasured : tx.scaleOrCounter}
                          value={c.evidence}
                          onChange={(e) => setConsumptions((all) => all.map((x, j) => (j === i ? { ...x, evidence: e.target.value } : x)))}
                        />
                      )}
                    </Field>
                    <Button variant="ghost" aria-label={tx.removeConsumption(i + 1)} onClick={() => setConsumptions((all) => all.filter((_, j) => j !== i))}>
                      <Trash2 aria-hidden="true" className="size-4" />
                    </Button>
                  </div>
                ))}
                {consumptions.some((c) => c.method === BY_DIFFERENCE) ? (
                  <InlineAlert tone="warning" title={tx.notMeasured} className="mt-3">
                    {tx.notMeasuredNote}
                  </InlineAlert>
                ) : null}
                <Button
                  size="sm"
                  className="mt-3"
                  disabled={r.atWorkCenter.length === 0}
                  onClick={() => setConsumptions((all) => [...all, { key: crypto.randomUUID(), line: '', method: '', qty: '', evidence: '' }])}
                >
                  <Plus aria-hidden="true" className="size-4" />
                  {tx.addConsumed}
                </Button>

                <h3 className="m-0 mt-5 text-[13.5px] font-semibold text-ink">{r.pairedOutput ? r.itemCode : tx.made}</h3>
                <div className="mt-2 grid grid-cols-3 gap-3 max-md:grid-cols-1">
                  {qtyField(tx.good, good, setGood)}
                  {qtyField(tx.ngRework, ngRework, setNgRework)}
                  {qtyField(tx.ngReject, ngReject, setNgReject)}
                </div>
                {r.pairedOutput ? (
                  <fieldset className="m-0 mt-4 min-w-0 border-0 p-0">
                    <legend className="p-0 text-[13.5px] font-semibold text-ink">{r.pairedOutput.itemCode}</legend>
                    <div className="mt-2 grid grid-cols-3 gap-3 max-md:grid-cols-1">
                      {qtyField(tx.secondGood, pairedGood, setPairedGood)}
                      {qtyField(tx.secondRework, pairedNgRework, setPairedNgRework)}
                      {qtyField(tx.secondReject, pairedNgReject, setPairedNgReject)}
                    </div>
                  </fieldset>
                ) : null}
                {reworks || rejects ? (
                  <div className="mt-3 grid grid-cols-2 gap-3 empty:hidden max-md:grid-cols-1">
                    {reworks ? (
                      <NgPlaceField
                        kind="rework"
                        rejectId={rejects ? ngLocationId : ''}
                        plantId={r.plantId}
                        value={reworkLocationId}
                        onValueChange={setReworkLocationId}
                      />
                    ) : null}
                    {rejects ? <NgPlaceField kind="reject" plantId={r.plantId} value={ngLocationId} onValueChange={setNgLocationId} /> : null}
                  </div>
                ) : null}
                {needsDestination ? (
                  <div className="mt-3">
                    <SemiFinishedLocationField plantId={r.plantId} value={semiFinishedLocationId} onValueChange={setSemiFinishedLocationId} />
                  </div>
                ) : null}

                <h3 className="m-0 mt-5 text-[13.5px] font-semibold text-ink">{tx.scrap}</h3>
                {scrap.map((s, i) => (
                  <div key={s.key} className="mt-3 grid grid-cols-[minmax(0,1fr)_120px_minmax(0,1fr)_minmax(0,1fr)_auto] items-end gap-3 max-lg:grid-cols-2">
                    <Field label={tx.scrapItemLine(i + 1)}>
                      {(control) => (
                        <Select
                          {...control}
                          value={s.itemId}
                          onValueChange={(v) => setScrap((all) => all.map((x, j) => (j === i ? { ...x, itemId: v } : x)))}
                          placeholder={scrapItems.isPending ? tx.loadingDots : tx.chooseScrapItem}
                          options={(scrapItems.data ?? []).map((it) => ({ value: it.id, label: `${it.code} · ${it.name}` }))}
                        />
                      )}
                    </Field>
                    <Field label={tx.weight(i + 1, scrapItem(s.itemId) ? ` (${scrapItem(s.itemId)!.baseUomCode})` : '')}>
                      {(control) => (
                        <Input
                          {...control}
                          inputMode="decimal"
                          className="tabular-nums"
                          value={s.qty}
                          onChange={(e) => setScrap((all) => all.map((x, j) => (j === i ? { ...x, qty: e.target.value.trim() } : x)))}
                        />
                      )}
                    </Field>
                    <Field label={tx.reasonLine(i + 1)}>
                      {(control) => (
                        <Select
                          {...control}
                          value={s.reasonCode}
                          onValueChange={(v) => setScrap((all) => all.map((x, j) => (j === i ? { ...x, reasonCode: v } : x)))}
                          placeholder={tx.choose}
                          options={optionsOf(tx.scrapReasons)}
                        />
                      )}
                    </Field>
                    <Field label={tx.scrapNote(i + 1)}>
                      {(control) => (
                        <Input
                          {...control}
                          maxLength={500}
                          value={s.note}
                          onChange={(e) => setScrap((all) => all.map((x, j) => (j === i ? { ...x, note: e.target.value } : x)))}
                        />
                      )}
                    </Field>
                    <Button variant="ghost" aria-label={tx.removeScrapLine(i + 1)} onClick={() => setScrap((all) => all.filter((_, j) => j !== i))}>
                      <Trash2 aria-hidden="true" className="size-4" />
                    </Button>
                  </div>
                ))}
                <Button
                  size="sm"
                  className="mt-3"
                  onClick={() => setScrap((all) => [...all, { key: crypto.randomUUID(), itemId: '', qty: '', reasonCode: '', note: '' }])}
                >
                  <Plus aria-hidden="true" className="size-4" />
                  {tx.addScrap}
                </Button>
                {scrap.length === 0 ? (
                  <label className="mt-3 flex items-center gap-2 text-[13.5px] text-ink">
                    <Checkbox checked={noScrap} onChange={(e) => setNoScrap(e.target.checked)} />
                    {tx.noScrapConfirmed}
                  </label>
                ) : null}
                {overAsked ? (
                  <div className="mt-4">
                    <Field label={tx.whyMorePieces} required hint={tx.overReportHint}>
                      {(control) => <Input {...control} maxLength={500} value={overReason} onChange={(e) => setOverReason(e.target.value)} />}
                    </Field>
                  </div>
                ) : null}

                <div className="mt-5 grid grid-cols-2 gap-3 max-md:grid-cols-1">
                  {reversed.length > 0 ? (
                    <Field label={tx.correctsLabel} hint={tx.correctsHint}>
                      {(control) => (
                        <Select
                          {...control}
                          value={corrects}
                          onValueChange={setCorrects}
                          emptyLabel={tx.notCorrection}
                          placeholder={tx.notCorrection}
                          options={reversed.map((p) => ({ value: p.id, label: `${p.code} · ${formatDay(p.productionDate)}` }))}
                        />
                      )}
                    </Field>
                  ) : null}
                  <Field label={tx.note} hint={tx.optionalDot}>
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
                    {tx.postProduction}
                  </Button>
                </div>
              </CardContent>
            </Card>
          ) : null}
          <Card>
            <CardHeader>
              <CardTitle>{tx.postings}</CardTitle>
            </CardHeader>
            <CardContent>
              <DataTable
                label={tx.postingsOf(r.code)}
                columns={postingColumns}
                rows={postings.data ?? []}
                getRowId={(p) => p.id}
                rowLabel={(p) => `${p.code} ${p.goodQty} ${p.uomCode}`}
                status={postings.isError ? 'error' : postings.isPending ? 'loading' : 'ready'}
                sort={[]}
                onSortChange={() => undefined}
                empty={<EmptyState title={tx.nothingPosted} />}
              />
            </CardContent>
          </Card>
        </div>
        <Card>
          <CardHeader>
            <CardTitle>{tx.run}</CardTitle>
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
        title={tx.askPost(good || 0, Number(ngRework || 0) + Number(ngReject || 0), r.uomCode, r.code)}
        description={tx.postLines(consumptions.length, scrap.length)}
        confirmLabel={tx.postProduction}
        onConfirm={async () => {
          try {
            await post();
          } catch (e) {
            // BR-OUT-07: the server compared the pieces with T; ask the reason and let the leader post again
            const errors = e instanceof ApiError ? (e.problem as { errors?: Record<string, string[]> } | undefined)?.errors : undefined;
            if (errors?.overReportReason) setOverAsked(true);
            setProblem(refusal(e, tx.couldNotPost));
          }
          setAsk(null);
        }}
      />
      <ConfirmDialog
        open={ask === 'close'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askClose(r.code)}
        description={tx.closeNote}
        confirmLabel={tx.closeRun}
        onConfirm={async () => {
          await act('close');
          setAsk(null);
          changed(tx.wasClosed(r.code));
        }}
      />
      <ConfirmDialog
        open={ask === 'cancel'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askCancel(r.code)}
        description={tx.cancelNote}
        confirmLabel={tx.cancelRun}
        tone="danger"
        reason={{ label: tx.reason, minLength: 3 }}
        onConfirm={async (why) => {
          await act('cancel', { reason: why ?? '' });
          setAsk(null);
          changed(tx.wasCancelled(r.code));
        }}
      />
    </EnterprisePage>
  );
}
