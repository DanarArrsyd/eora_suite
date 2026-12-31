'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Plus, Trash2 } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, useMe } from '@eora/features/auth';
import { ConfirmDialog, DomainStatusBadge, EnterprisePage } from '@eora/features/patterns';
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  Checkbox,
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
import type { MasterResource } from '@/modules/master/types';
import { when } from '@/modules/master/version-ui';
import { unitPrecisionError } from '@/modules/materials/resources';
import { useSelfApproval } from '@/modules/admin/self-approval';
import { NgPlaceField, refusal, scaled } from '@/modules/quality/repair-parts';
import { Quantity } from '@/components/quantity';
import { formatDay, formatQty } from '@/components/format';
import { labelOf, optionsOf } from '@/components/text/fields';
import { productionText, type ProductionTexts } from './text';

/*
 * A15 (doc 49, D-162): Production → Unplanned Output on the live API. A production leader or an operator reports what was
 * made without a work order in one step; EORA makes the work order, moves the material from the work order it was issued to
 * and posts the output. Planning or another production leader reviews the report within two working days.
 */

type ReviewStatus = 'PENDING' | 'ACCEPTED' | 'CORRECTION_NEEDED';

type ReportRow = {
  id: string;
  code: string;
  version: number;
  reviewStatus: ReviewStatus;
  overdue: boolean;
  plantCode: string;
  productionDate: string;
  reviewDueDate: string;
  reasonCode: string;
  note: string | null;
  itemCode: string;
  itemName: string;
  workCenterCode: string;
  workOrderCode: string;
  qty: string;
  uomCode: string;
  reportedByName: string | null;
  reportedAt: string;
};

type Leg = { category: string; itemCode: string; itemName: string; lotNo: string | null; qty: string; uomCode: string };

type Report = {
  id: string;
  reportNo: string;
  plantCode: string;
  workOrderId: string;
  woNo: string;
  workOrderStatus: string;
  itemCode: string;
  itemName: string;
  workCenterCode: string;
  machineCode: string | null;
  runId: string | null;
  runNo: string | null;
  postingDocNo: string | null;
  postingStatus: 'POSTED' | 'REVERSED' | null;
  reasonCode: string;
  note: string | null;
  productionDate: string;
  reviewDueDate: string;
  overdue: boolean;
  reportedBy: string;
  reportedByName: string | null;
  reportedAt: string;
  reviewStatus: ReviewStatus;
  reviewedByName: string | null;
  reviewedAt: string | null;
  reviewNote: string | null;
  /** What the reporter stated for a part with several processes at one line (D-177). */
  finishedStatement: string | null;
  output: Leg[];
  material: (Omit<Leg, 'category'> & { workOrderCode: string | null })[];
  correctionDocNo: string | null;
  scrap: Leg[];
  version: number;
};

type Options = {
  workCenters: { id: string; code: string; name: string; plantId: string; plantCode: string }[];
  machines: { id: string; code: string; name: string }[];
  materials: {
    workOrderId: string;
    workOrderCode: string;
    itemId: string;
    itemCode: string;
    itemName: string;
    lotId: string | null;
    lotNo: string | null;
    ownerCustomerId: string | null;
    ownerCode: string | null;
    qty: string;
    uomCode: string;
    uomDecimals: number;
  }[];
  parts: {
    id: string;
    code: string;
    name: string;
    uomCode: string;
    uomDecimals: number;
    pairedItemCode: string | null;
    materialItemIds: string[];
    /** D-177: false when its processes are at several lines (`workCenterCodes`). */
    reportable: boolean;
    workCenterCodes: string[];
    processes: string[];
  }[];
  scrapItems: { id: string; code: string; name: string; uomCode: string; uomDecimals: number }[];
};

const BASE = '/production/unplanned-output';
const VIEW = 'production.unplanned.view';
const REPORT = 'production.unplanned.report';
const REVIEW = 'production.unplanned.review';

const REVIEW_TONE: Record<ReviewStatus, 'info' | 'success' | 'warning'> = { PENDING: 'info', ACCEPTED: 'success', CORRECTION_NEEDED: 'warning' };

function ReviewBadge({ status, overdue }: { status: ReviewStatus; overdue: boolean }) {
  const tx = useText(productionText);
  return overdue ? <Badge tone="danger">{tx.reviewOverdue}</Badge> : <Badge tone={REVIEW_TONE[status]}>{tx.reviews[status]}</Badge>;
}

export const unplannedReports = (tx: ProductionTexts): MasterResource<ReportRow> => ({
  id: 'unplanned-output',
  resource: 'production.unplanned_reports',
  permission: { view: VIEW, create: REPORT, label: tx.unplannedNoun },
  title: tx.unplannedOutput,
  itemLabel: tx.reports,
  singular: tx.reportOne,
  createLabel: tx.reportUnplanned,
  createHref: `${BASE}?new=1`,
  openHref: (r) => `${BASE}?report=${r.id}`,
  searchPlaceholder: tx.searchReport,
  rowLabel: (r) => `${r.code} ${r.itemCode}`,
  defaultSort: [{ id: 'reportedAt', desc: true }],
  filters: [
    PLANT_FILTER,
    {
      key: 'reviewStatus',
      type: 'multiselect',
      source: 'static',
      label: tx.review,
      options: optionsOf(tx.reviews),
    },
    { key: 'overdue', type: 'select', source: 'static', label: tx.reviewDay, options: [{ value: 'true', label: tx.passedReview }] },
    { key: 'reasonCode', type: 'multiselect', source: 'static', label: tx.reason, options: optionsOf(tx.unplannedReasons) },
  ],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'code', header: tx.report, lead: true, sortable: true, cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'itemName', header: tx.partName, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'itemCode', header: tx.partNo, sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'reviewStatus', header: tx.review, sortable: true, critical: true, cell: (r) => <ReviewBadge status={r.reviewStatus} overdue={r.overdue} /> },
    { id: 'reviewDueDate', header: tx.reviewBy, sortable: true, cell: (r) => formatDay(r.reviewDueDate) },
    { id: 'qty', header: tx.quantity, numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    { id: 'workCenterCode', header: tx.workCenter, sortable: true, cell: (r) => r.workCenterCode },
    { id: 'reasonCode', header: tx.reason, cell: (r) => labelOf(tx.unplannedReasons, r.reasonCode), title: (r) => r.note ?? undefined },
    { id: 'productionDate', header: tx.productionDate, sortable: true, cell: (r) => formatDay(r.productionDate) },
    { id: 'workOrderCode', header: tx.workOrder, cell: (r) => <span className="font-mono">{r.workOrderCode}</span> },
    { id: 'reportedByName', header: tx.reportedByName, cell: (r) => r.reportedByName ?? '—', title: (r) => when(r.reportedAt) },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Output is reported on its own page.')),
  update: () => Promise.reject(new Error(tx.reportReadOnly)),
  readOnly: () => tx.reportReadOnly,
});

/** Production → Unplanned Output: the list, one report with `?report=<id>`, or the form with `?new=1`. */
export function UnplannedOutputScreen() {
  const params = useSearchParams();
  const id = params?.get('report');
  if (id) return <ReportPage key={id} id={id} />;
  return params?.get('new') ? <NewReport /> : <TextScreen texts={productionText} config={unplannedReports} />;
}

function BackButton() {
  const tx = useText(productionText);
  const router = useRouter();
  return (
    <Button onClick={() => router.push(BASE)}>
      <ArrowLeft aria-hidden="true" className="size-4" />
      {tx.allReports}
    </Button>
  );
}

function Denied({ title }: { title: string }) {
  const tx = useText(productionText);
  return (
    <div className="p-6 max-md:p-4">
      <PermissionDeniedState title={title} description={tx.unplannedDeniedNote} />
    </div>
  );
}

type Used = { key: string; line: string; method: string; qty: string; evidence: string };
type Scrap = { key: string; itemId: string; qty: string; reasonCode: string; note: string };
const materialKey = (m: Options['materials'][number]) => `${m.workOrderId}|${m.itemId}|${m.lotId ?? ''}`;
const NUMBER = /^\d+(\.\d+)?$/;
const blankUsed = (): Used => ({ key: crypto.randomUUID(), line: '', method: '', qty: '', evidence: '' });

function NewReport() {
  const tx = useText(productionText);
  const me = useMe();
  const canReport = (me.data?.permissions ?? []).includes(REPORT);
  const router = useRouter();
  const client = useQueryClient();
  const [workCenterId, setWorkCenterId] = React.useState('');
  const [machineId, setMachineId] = React.useState('');
  const [partId, setPartId] = React.useState('');
  const [reason, setReason] = React.useState('');
  const [note, setNote] = React.useState('');
  const [used, setUsed] = React.useState<Used[]>(() => [blankUsed()]);
  const [made, setMade] = React.useState({ good: '', rework: '', reject: '', pairedGood: '', pairedRework: '', pairedReject: '' });
  // the statement as it read when it was ticked: other processes read since are not covered by it
  const [finished, setFinished] = React.useState<string | null>(null);
  const [reworkLocationId, setReworkLocationId] = React.useState('');
  const [ngLocationId, setNgLocationId] = React.useState('');
  const [scrap, setScrap] = React.useState<Scrap[]>([]);
  const [noScrap, setNoScrap] = React.useState(false);
  // BR-OUT-07: asked when the server finds more pieces than the material allows
  const [overAsked, setOverAsked] = React.useState(false);
  const [overReason, setOverReason] = React.useState('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [maybeReported, setMaybeReported] = React.useState(false);
  const [confirming, setConfirming] = React.useState(false);
  // one key per report: a retried report answers with the one already posted (ADR-0014)
  const key = React.useRef(`upo-${crypto.randomUUID()}`);
  const read = async (query: { workCenterId?: string }) =>
    ((await call(() => api.GET('/production/unplanned-reports/options', { params: { query } }))) as unknown as { data: Options }).data;
  const centers = useQuery({ queryKey: ['master', 'production.unplanned_reports', 'options'], queryFn: () => read({}), enabled: canReport });
  const options = useQuery({
    queryKey: ['master', 'production.unplanned_reports', 'options', workCenterId],
    queryFn: () => read({ workCenterId }),
    enabled: canReport && !!workCenterId,
  });

  if (me.isPending || (canReport && centers.isPending)) return <LoadingState title={tx.loading} />;
  if (!canReport) return <Denied title={tx.reportingDenied} />;
  if (!centers.data) {
    return (
      <div className="p-6 max-md:p-4">
        <ErrorState
          title={tx.formNotLoaded}
          description={tx.checkConnection}
          action={
            <Button size="sm" onClick={() => void centers.refetch()}>
              {tx.tryAgain}
            </Button>
          }
        />
      </div>
    );
  }

  // what was used is always measured here: an unmeasured lot stays with the work order it was issued to
  const methods = optionsOf(tx.methods).filter((m) => m.value !== 'UNMEASURED_BY_DIFFERENCE');
  // what the chosen work center has; nothing to choose from until it is read
  const ready = !!options.data;
  const o: Options = { ...(options.data ?? { machines: [], materials: [], parts: [], scrapItems: [] }), workCenters: centers.data.workCenters };
  const center = o.workCenters.find((w) => w.id === workCenterId);
  const part = ready ? o.parts.find((p) => p.id === partId) : undefined;
  const materials = ready ? o.materials.filter((m) => !part || part.materialItemIds.includes(m.itemId)) : [];
  const lineOf = (k: string) => materials.find((m) => materialKey(m) === k);
  const scrapItem = (id: string) => o.scrapItems.find((s) => s.id === id);
  const uom = part?.uomCode ?? 'PCS';
  // D-177: the pieces are finished parts, so the reporter states it when the line does several processes
  const statement = part && !part.pairedItemCode && part.processes.length > 1 ? part.processes.join(', ') : null;
  const reworks = [made.rework, made.pairedRework].some((v) => Number(v) > 0);
  const rejects = [made.reject, made.pairedReject].some((v) => Number(v) > 0);
  const pieces: [string, string][] = [
    [tx.good, made.good],
    [tx.ngRework, made.rework],
    [tx.ngReject, made.reject],
    ...(part?.pairedItemCode
      ? ([
          [tx.goodOf(part.pairedItemCode), made.pairedGood],
          [tx.reworkOf(part.pairedItemCode), made.pairedRework],
          [tx.rejectOf(part.pairedItemCode), made.pairedReject],
        ] as [string, string][])
      : []),
  ];

  const check = (): string | null => {
    if (!center || !ready) return tx.chooseCenterDot;
    if (!part) return tx.choosePartMade;
    if (!part.reportable) return tx.severalLines(part.workCenterCodes.join(', '));
    if (!reason) return tx.chooseWhy;
    if (reason === 'OTHER' && note.trim().length < 3) return tx.explainInNote;
    if (used.length === 0) return tx.enterMaterialUsed;
    const seen = new Set<string>();
    for (const [i, u] of used.entries()) {
      const m = lineOf(u.line);
      if (!m) return tx.chooseMaterialLine(i + 1);
      const label = `${m.itemCode}${m.lotNo ? ` ${m.lotNo}` : ''}`;
      if (seen.has(u.line)) return tx.lotOncePerOrder(label);
      seen.add(u.line);
      if (!u.method) return tx.chooseMeasured(label);
      if (!NUMBER.test(u.qty)) return tx.enterMeasured(label);
      const precision = unitPrecisionError(u.qty, m.uomCode, m.uomDecimals);
      if (precision) return tx.itemProblem(label, precision);
      const consumed = u.method === 'WEIGHED_CONSUMED' ? scaled(u.qty) : scaled(m.qty) - scaled(u.qty);
      if (consumed <= 0n) return u.method === 'WEIGHED_CONSUMED' ? tx.enterUsed(label) : tx.leftLess(label, formatQty(m.qty, m.uomCode));
      if (consumed > scaled(m.qty)) return tx.onlyOfOrder(label, formatQty(m.qty, m.uomCode), m.workOrderCode);
      if (!u.evidence.trim()) return tx.enterEvidence(label);
    }
    // one posting has one material owner (D-135): a customer's lot never goes together with company or another customer's material
    if (new Set(used.map((u) => lineOf(u.line)?.ownerCustomerId ?? '')).size > 1) return tx.oneOwner;
    for (const [label, v] of pieces) {
      if (!v) continue;
      if (!NUMBER.test(v)) return tx.enterQtyIn(label, uom);
      const precision = unitPrecisionError(v, uom, part.uomDecimals);
      if (precision) return tx.itemProblem(label, precision);
    }
    if (!pieces.some(([, v]) => Number(v) > 0)) return tx.enterPieces;
    if (statement && finished !== statement) return tx.confirmFinished(statement);
    for (const s of scrap) {
      const item = scrapItem(s.itemId);
      if (!item) return tx.chooseScrapItems;
      if (!NUMBER.test(s.qty) || Number(s.qty) <= 0) return tx.scrapWeight(item.code);
      const precision = unitPrecisionError(s.qty, item.uomCode, item.uomDecimals);
      if (precision) return tx.itemProblem(item.code, precision);
      if (!s.reasonCode) return tx.chooseReasonOf(item.code);
      if (s.reasonCode === 'OTHER' && s.note.trim().length < 3) return tx.explainScrap(item.code);
    }
    return null;
  };

  const send = async () => {
    const owners = used.map((u) => lineOf(u.line)?.ownerCustomerId).filter((v): v is string => !!v);
    const r = (await call(() =>
      api.POST('/production/unplanned-reports', {
        params: { header: { 'Idempotency-Key': key.current } },
        body: {
          workCenterId,
          machineId: machineId || null,
          itemId: partId,
          reasonCode: reason as 'OTHER',
          note: note.trim() || null,
          // a customer's material only serves that customer's work order (D-135)
          productionCustomerId: owners[0] ?? null,
          consumptions: used.map((u) => {
            const m = lineOf(u.line)!;
            return {
              sourceWorkOrderId: m.workOrderId,
              itemId: m.itemId,
              lotId: m.lotId,
              method: u.method as 'WEIGHED_CONSUMED',
              qty: u.qty,
              evidence: u.evidence.trim(),
            };
          }),
          goodQty: made.good || null,
          ngReworkQty: made.rework || null,
          ngRejectQty: made.reject || null,
          // both parts of a pair are reported, 0 when there were none
          ...(part?.pairedItemCode
            ? { pairedGoodQty: made.pairedGood || '0', pairedNgReworkQty: made.pairedRework || '0', pairedNgRejectQty: made.pairedReject || '0' }
            : {}),
          ...(statement ? { finishedProcesses: part!.processes } : {}),
          ...(reworks && reworkLocationId ? { reworkLocationId } : {}),
          ...(rejects && ngLocationId ? { ngLocationId } : {}),
          scrap: scrap.map((s) => ({ itemId: s.itemId, qty: s.qty, reasonCode: s.reasonCode as 'SKELETON', note: s.note.trim() || null })),
          ...(noScrap && scrap.length === 0 ? { noScrap: true } : {}),
          ...(overAsked && overReason.trim() ? { overReportReason: overReason.trim() } : {}),
        },
      }),
    )) as unknown as { data: { id: string } };
    key.current = `upo-${crypto.randomUUID()}`;
    void client.invalidateQueries({ queryKey: ['master'] });
    router.push(`${BASE}?report=${r.data.id}`);
  };

  const patchUsed = (i: number, patch: Partial<Used>) => setUsed((all) => all.map((x, j) => (j === i ? { ...x, ...patch } : x)));
  const patchScrap = (i: number, patch: Partial<Scrap>) => setScrap((all) => all.map((x, j) => (j === i ? { ...x, ...patch } : x)));
  const qtyField = (label: string, field: keyof typeof made) => (
    <Field label={`${label} (${uom})`}>
      {(control) => (
        <Input
          {...control}
          inputMode="decimal"
          className="tabular-nums"
          value={made[field]}
          onChange={(e) => setMade((all) => ({ ...all, [field]: e.target.value.trim() }))}
        />
      )}
    </Field>
  );

  return (
    <EnterprisePage title={tx.reportUnplanned} actions={<BackButton />}>
      {options.isError ? (
        <InlineAlert
          tone="danger"
          title={tx.hereNotLoaded}
          className="mb-4"
          action={
            <Button size="sm" onClick={() => void options.refetch()}>
              {tx.tryAgain}
            </Button>
          }
        >
          {refusal(options.error, tx.checkConnection)}
        </InlineAlert>
      ) : null}
      <div className="flex max-w-4xl flex-col gap-4">
        <Card>
          <CardHeader>
            <CardTitle>{tx.whatWasMade}</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
              <Field label={tx.workCenter} required>
                {(control) => (
                  <Select
                    {...control}
                    value={workCenterId}
                    onValueChange={(v) => {
                      setWorkCenterId(v);
                      setMachineId('');
                      setPartId('');
                      setFinished(null);
                      setUsed([blankUsed()]);
                      setReworkLocationId('');
                      setNgLocationId('');
                      setOverAsked(false);
                      setProblem(null);
                    }}
                    placeholder={o.workCenters.length === 0 ? tx.noWorkCenter : tx.chooseCenter}
                    options={o.workCenters.map((w) => ({ value: w.id, label: `${w.code} · ${w.name} · ${w.plantCode}` }))}
                  />
                )}
              </Field>
              <Field label={tx.machine}>
                {(control) => (
                  <Select
                    {...control}
                    value={machineId}
                    onValueChange={setMachineId}
                    disabled={!ready || o.machines.length === 0}
                    placeholder={ready && o.machines.length === 0 ? tx.noMachine : tx.optional}
                    options={ready ? o.machines.map((m) => ({ value: m.id, label: `${m.code} · ${m.name}` })) : []}
                  />
                )}
              </Field>
              <Field label={tx.part} required hint={tx.partHint} className="col-span-2 max-md:col-span-1">
                {(control) => (
                  <Select
                    {...control}
                    value={partId}
                    onValueChange={(v) => {
                      setPartId(v);
                      setFinished(null);
                      setUsed([blankUsed()]);
                      setMade((all) => ({ ...all, pairedGood: '', pairedRework: '', pairedReject: '' }));
                      setOverAsked(false);
                      setProblem(null);
                    }}
                    disabled={!ready}
                    placeholder={!workCenterId ? tx.chooseCenterFirst : !ready ? tx.loadingDots : o.parts.length === 0 ? tx.noPart : tx.choosePart}
                    options={
                      ready
                        ? o.parts.map((p) => ({
                            value: p.id,
                            label: `${p.code} · ${p.name}${p.pairedItemCode ? tx.pairedWith(p.pairedItemCode) : ''}`,
                            ...(p.reportable ? {} : { disabled: true, description: tx.severalLines(p.workCenterCodes.join(', ')) }),
                          }))
                        : []
                    }
                  />
                )}
              </Field>
              <Field label={tx.whyWithout} required>
                {(control) => (
                  <Select {...control} value={reason} onValueChange={setReason} placeholder={tx.chooseTheReason} options={optionsOf(tx.unplannedReasons)} />
                )}
              </Field>
              <Field label={tx.note} required={reason === 'OTHER'} className="col-span-2 max-md:col-span-1">
                {(control) => <Textarea {...control} rows={2} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}
              </Field>
            </div>
            <fieldset className="m-0 mt-4 min-w-0 border-0 p-0">
              <legend className="p-0 text-[13.5px] font-semibold text-ink">{part?.pairedItemCode ? part.code : tx.pieces}</legend>
              <div className="mt-2 grid grid-cols-3 gap-3 max-md:grid-cols-1">
                {qtyField(tx.good, 'good')}
                {qtyField(tx.ngRework, 'rework')}
                {qtyField(tx.ngReject, 'reject')}
              </div>
            </fieldset>
            {part?.pairedItemCode ? (
              <fieldset className="m-0 mt-4 min-w-0 border-0 p-0">
                <legend className="p-0 text-[13.5px] font-semibold text-ink">{part.pairedItemCode}</legend>
                <div className="mt-2 grid grid-cols-3 gap-3 max-md:grid-cols-1">
                  {qtyField(tx.goodOf(part.pairedItemCode), 'pairedGood')}
                  {qtyField(tx.reworkOf(part.pairedItemCode), 'pairedRework')}
                  {qtyField(tx.rejectOf(part.pairedItemCode), 'pairedReject')}
                </div>
              </fieldset>
            ) : null}
            {statement ? (
              <label className="mt-4 flex items-start gap-2 text-[13.5px] text-ink">
                <Checkbox className="mt-0.5 shrink-0" checked={finished === statement} onChange={(e) => setFinished(e.target.checked ? statement : null)} />
                <span className="min-w-0">{tx.allFinished(statement)}</span>
              </label>
            ) : null}
            {center && (reworks || rejects) ? (
              <div className="mt-3 grid grid-cols-2 gap-3 empty:hidden max-md:grid-cols-1">
                {reworks ? (
                  <NgPlaceField
                    kind="rework"
                    rejectId={rejects ? ngLocationId : ''}
                    plantId={center.plantId}
                    value={reworkLocationId}
                    onValueChange={setReworkLocationId}
                  />
                ) : null}
                {rejects ? <NgPlaceField kind="reject" plantId={center.plantId} value={ngLocationId} onValueChange={setNgLocationId} /> : null}
              </div>
            ) : null}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>{tx.materialUsed}</CardTitle>
          </CardHeader>
          <CardContent>
            {part && materials.length === 0 ? (
              <InlineAlert tone="warning" title={tx.noMaterialOf(part.code)}>
                {tx.issueFirst}
              </InlineAlert>
            ) : (
              <>
                <p className="m-0 text-[13px] text-ink-2">{tx.weighNote}</p>
                {used.map((u, i) => {
                  const m = lineOf(u.line);
                  return (
                    <div
                      key={u.key}
                      className="mt-3 grid grid-cols-2 items-end gap-3 border-t border-line pt-3 first-of-type:border-t-0 first-of-type:pt-0 max-md:grid-cols-1"
                    >
                      <Field
                        label={tx.materialAndLot(i + 1)}
                        hint={m ? tx.hereIssuedTo(formatQty(m.qty, m.uomCode), m.workOrderCode) : undefined}
                        className="col-span-2 max-md:col-span-1"
                      >
                        {(control) => (
                          <Select
                            {...control}
                            value={u.line}
                            onValueChange={(v) => patchUsed(i, { line: v })}
                            disabled={!part}
                            placeholder={part ? tx.chooseTheMaterial : tx.choosePartFirst}
                            options={materials.map((x) => ({
                              value: materialKey(x),
                              label: tx.materialFrom(
                                x.itemCode,
                                x.lotNo ?? tx.noLot,
                                formatQty(x.qty, x.uomCode),
                                x.workOrderCode,
                                x.ownerCode ? tx.ownerNote(x.ownerCode) : '',
                              ),
                            }))}
                          />
                        )}
                      </Field>
                      <Field label={tx.howMeasured(i + 1)}>
                        {(control) => (
                          <Select {...control} value={u.method} onValueChange={(v) => patchUsed(i, { method: v })} placeholder={tx.choose} options={methods} />
                        )}
                      </Field>
                      <Field label={`${u.method === 'WEIGHED_CONSUMED' ? tx.used : u.method ? tx.left : tx.measured} ${i + 1}${m ? ` (${m.uomCode})` : ''}`}>
                        {(control) => (
                          <Input
                            {...control}
                            inputMode="decimal"
                            className="tabular-nums"
                            value={u.qty}
                            onChange={(e) => patchUsed(i, { qty: e.target.value.trim() })}
                          />
                        )}
                      </Field>
                      <Field label={tx.evidenceLine(i + 1)} hint={tx.evidenceHint}>
                        {(control) => <Input {...control} maxLength={200} value={u.evidence} onChange={(e) => patchUsed(i, { evidence: e.target.value })} />}
                      </Field>
                      {used.length > 1 ? (
                        <div className="flex justify-end">
                          <Button variant="ghost" aria-label={tx.removeMaterial(i + 1)} onClick={() => setUsed((all) => all.filter((_, j) => j !== i))}>
                            <Trash2 aria-hidden="true" className="size-4" />
                          </Button>
                        </div>
                      ) : null}
                    </div>
                  );
                })}
                <Button size="sm" className="mt-3" disabled={!part || used.length >= 20} onClick={() => setUsed((all) => [...all, blankUsed()])}>
                  <Plus aria-hidden="true" className="size-4" />
                  {tx.addMaterial}
                </Button>
              </>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>{tx.scrap}</CardTitle>
          </CardHeader>
          <CardContent>
            {scrap.map((s, i) => (
              <div key={s.key} className="mb-3 grid grid-cols-2 items-end gap-3 border-b border-line pb-3 max-md:grid-cols-1">
                <Field label={tx.scrapItemLine(i + 1)}>
                  {(control) => (
                    <Select
                      {...control}
                      value={s.itemId}
                      onValueChange={(v) => patchScrap(i, { itemId: v })}
                      placeholder={tx.chooseScrapItem}
                      options={o.scrapItems.map((it) => ({ value: it.id, label: `${it.code} · ${it.name}` }))}
                    />
                  )}
                </Field>
                <Field label={tx.weight(i + 1, scrapItem(s.itemId) ? ` (${scrapItem(s.itemId)!.uomCode})` : '')}>
                  {(control) => (
                    <Input
                      {...control}
                      inputMode="decimal"
                      className="tabular-nums"
                      value={s.qty}
                      onChange={(e) => patchScrap(i, { qty: e.target.value.trim() })}
                    />
                  )}
                </Field>
                <Field label={tx.scrapReason(i + 1)}>
                  {(control) => (
                    <Select
                      {...control}
                      value={s.reasonCode}
                      onValueChange={(v) => patchScrap(i, { reasonCode: v })}
                      placeholder={tx.choose}
                      options={optionsOf(tx.scrapReasons)}
                    />
                  )}
                </Field>
                <Field label={tx.scrapNote(i + 1)}>
                  {(control) => <Input {...control} maxLength={500} value={s.note} onChange={(e) => patchScrap(i, { note: e.target.value })} />}
                </Field>
                <div className="col-span-full flex justify-end">
                  <Button variant="ghost" aria-label={tx.removeScrap(i + 1)} onClick={() => setScrap((all) => all.filter((_, j) => j !== i))}>
                    <Trash2 aria-hidden="true" className="size-4" />
                  </Button>
                </div>
              </div>
            ))}
            <Button
              size="sm"
              disabled={!ready || scrap.length >= 10}
              onClick={() => setScrap((all) => [...all, { key: crypto.randomUUID(), itemId: '', qty: '', reasonCode: '', note: '' }])}
            >
              <Plus aria-hidden="true" className="size-4" />
              {tx.addScrap}
            </Button>
            {scrap.length === 0 ? (
              <label className="mt-3 flex items-center gap-2 text-[13.5px] text-ink">
                <Checkbox checked={noScrap} onChange={(e) => setNoScrap(e.target.checked)} />
                {tx.noScrapCheck}
              </label>
            ) : null}
          </CardContent>
        </Card>
        {overAsked ? (
          <Field label={tx.whyMorePieces} hint={tx.overHint}>
            {(control) => <Input {...control} maxLength={500} value={overReason} onChange={(e) => setOverReason(e.target.value)} />}
          </Field>
        ) : null}
        {/* beside the button that raised it: the form is long, and on a phone its top is out of sight */}
        {problem ? (
          <InlineAlert
            tone="danger"
            title={tx.notReported}
            action={
              maybeReported ? (
                <Button size="sm" onClick={() => router.push(BASE)}>
                  {tx.openList}
                </Button>
              ) : undefined
            }
          >
            {problem}
          </InlineAlert>
        ) : null}
        <div className="flex justify-end">
          <Button
            variant="primary"
            className="max-md:w-full"
            onClick={() => {
              const p = check();
              setProblem(p);
              setMaybeReported(false);
              if (!p) setConfirming(true);
            }}
          >
            {tx.reportOutput}
          </Button>
        </div>
      </div>

      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={
          part
            ? tx.askReport(
                pieces
                  .filter(([, v]) => Number(v) > 0)
                  .map(([label, v]) => `${label} ${v}`)
                  .join(', '),
                uom,
                part.code,
              )
            : tx.askThisReport
        }
        description={tx.reportNote}
        confirmLabel={tx.reportOutput}
        onConfirm={async () => {
          try {
            await send();
          } catch (e) {
            const errors = e instanceof ApiError ? (e.problem as { errors?: Record<string, string[]> } | undefined)?.errors : undefined;
            if (errors?.overReportReason) setOverAsked(true);
            // the routing changed while the form was open: show its processes of now, to be confirmed again
            if (errors?.itemId || errors?.finishedProcesses) {
              setFinished(null);
              void options.refetch();
            }
            // an earlier try may have been posted while its answer was lost, and the form changed since
            const reused = e instanceof ApiError && e.problem?.code === 'IDEMPOTENCY_KEY_REUSED';
            setMaybeReported(reused);
            setProblem(reused ? tx.maybePosted : refusal(e, tx.couldNotReport));
          }
        }}
      />
    </EnterprisePage>
  );
}

function ReportPage({ id }: { id: string }) {
  const tx = useText(productionText);
  const me = useMe();
  // D-167: the Supervisor in single-operator mode reviews their own report too
  const selfOk = useSelfApproval();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes(VIEW);
  const router = useRouter();
  const client = useQueryClient();
  const [notice, setNotice] = React.useState<string | null>(null);
  const [ask, setAsk] = React.useState<null | 'accept' | 'correct'>(null);
  const report = useQuery({
    queryKey: ['master', 'production.unplanned_reports', 'one', id],
    queryFn: async () =>
      ((await call(() => api.GET('/production/unplanned-reports/{report}', { params: { path: { report: id } } }))) as unknown as { data: Report }).data,
    enabled: canView,
    retry: (count, e) => !(e instanceof ApiError && e.status === 404) && count < 2,
  });

  if (me.isPending || (canView && report.isPending)) return <LoadingState title={tx.loadingReport} />;
  if (!canView) return <Denied title={tx.unplannedDenied} />;
  const r = report.data;
  if (!r) {
    const missing = report.error instanceof ApiError && report.error.status === 404;
    return (
      <div className="p-6 max-md:p-4">
        {missing ? (
          <EmptyState
            title={tx.reportNotFound}
            action={
              <Button size="sm" onClick={() => router.push(BASE)}>
                {tx.backToReports}
              </Button>
            }
          />
        ) : (
          <ErrorState
            title={tx.reportNotLoaded}
            description={tx.checkConnection}
            action={
              <Button size="sm" onClick={() => void report.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const mine = me.data?.user.id === r.reportedBy;
  const pending = r.reviewStatus === 'PENDING';
  const canReview = pending && permissions.includes(REVIEW) && (!mine || selfOk);
  const review = async (decision: 'ACCEPTED' | 'CORRECTION_NEEDED', note: string | null) => {
    try {
      await call(() =>
        api.POST('/production/unplanned-reports/{report}/actions/review', {
          params: { path: { report: id } },
          headers: { 'If-Match': `"${r.version}"` },
          body: { decision, note },
        }),
      );
    } catch (e) {
      throw new Error(refusal(e, tx.reviewNotSaved));
    }
    setAsk(null);
    setNotice(decision === 'ACCEPTED' ? tx.wasAccepted(r.reportNo) : tx.sentBack(r.reportNo));
    void client.invalidateQueries({ queryKey: ['master'] });
  };
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: tx.part, value: `${r.itemCode} · ${r.itemName}` },
    { label: tx.why, value: labelOf(tx.unplannedReasons, r.reasonCode) },
    { label: tx.note, value: r.note ?? '—' },
    { label: tx.workCenter, value: `${r.plantCode} / ${r.workCenterCode}${r.machineCode ? ` · ${r.machineCode}` : ''}` },
    ...(r.finishedStatement ? [{ label: tx.finishedProcesses, value: tx.statedFinished(r.finishedStatement) }] : []),
    { label: tx.productionDate, value: formatDay(r.productionDate) },
    { label: tx.workOrder, value: <span className="font-mono">{r.woNo}</span> },
    {
      label: tx.posting,
      value: (
        <span className="inline-flex flex-wrap items-center gap-2">
          <span className="font-mono">{r.postingDocNo ?? '—'}</span>
          {r.postingStatus === 'REVERSED' ? <DomainStatusBadge domain="document" status="REVERSED" /> : null}
          {r.correctionDocNo ? <span>{tx.correctedByInline(r.correctionDocNo)}</span> : null}
        </span>
      ),
    },
    { label: tx.reported, value: `${when(r.reportedAt)}${r.reportedByName ? ` · ${r.reportedByName}` : ''}` },
  ];
  const line = (l: { itemCode: string; lotNo: string | null }) => `${l.itemCode}${l.lotNo ? ` · ${l.lotNo}` : ''}`;
  const list = (title: string, rows: { key: string; what: string; qty: string; uom: string }[], none: string) => (
    <section>
      <h3 className="m-0 text-[13.5px] font-semibold text-ink">{title}</h3>
      {rows.length === 0 ? (
        <p className="m-0 mt-1 text-[13.5px] text-ink-2">{none}</p>
      ) : (
        <ul className="m-0 mt-1 list-none divide-y divide-line p-0">
          {rows.map((x) => (
            <li key={x.key} className="flex items-baseline justify-between gap-4 py-1.5 text-[13.5px]">
              <span className="min-w-0">{x.what}</span>
              <span className="shrink-0 font-medium tabular-nums">{formatQty(x.qty, x.uom)}</span>
            </li>
          ))}
        </ul>
      )}
    </section>
  );

  return (
    <EnterprisePage
      title={r.reportNo}
      description={`${r.itemCode} · ${r.workCenterCode}`}
      meta={<ReviewBadge status={r.reviewStatus} overdue={r.overdue} />}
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
      {r.reviewStatus === 'CORRECTION_NEEDED' && r.correctionDocNo ? (
        <InlineAlert tone="info" title={tx.correctedBy(r.correctionDocNo)} className="mb-4">
          {r.workOrderStatus === 'CLOSED' ? tx.correctedFigures : tx.correctedNext(r.woNo)}
        </InlineAlert>
      ) : r.reviewStatus === 'CORRECTION_NEEDED' ? (
        <InlineAlert tone="warning" title={tx.correctionNeededBecause(r.reviewNote ?? '')} className="mb-4">
          {r.postingStatus === 'REVERSED' ? tx.reversedNext(r.postingDocNo ?? '—') : tx.askReversalOf(r.postingDocNo ?? '—')}
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_320px] gap-4 max-lg:grid-cols-1">
        <div className="flex min-w-0 flex-col gap-4">
          <Card>
            <CardHeader>
              <CardTitle>{r.postingStatus === 'REVERSED' && !r.correctionDocNo ? tx.reportedReversed : tx.whatWasPosted}</CardTitle>
            </CardHeader>
            <CardContent className="flex flex-col gap-5">
              {list(
                tx.pieces,
                r.output.map((l) => ({
                  key: `${l.category}${line(l)}`,
                  what: `${labelOf(tx.outputs, l.category)} · ${line(l)}`,
                  qty: l.qty,
                  uom: l.uomCode,
                })),
                tx.noPieces,
              )}
              {list(
                tx.materialUsed,
                r.material.map((l) => ({
                  key: line(l),
                  what: `${line(l)}${l.workOrderCode ? tx.issuedToOrder(l.workOrderCode) : ''}`,
                  qty: l.qty,
                  uom: l.uomCode,
                })),
                tx.noMaterial,
              )}
              {list(
                tx.scrap,
                r.scrap.map((l) => ({ key: line(l), what: line(l), qty: l.qty, uom: l.uomCode })),
                tx.noScrap,
              )}
              {r.runId && permissions.includes('production.run.view') ? (
                <div>
                  <Button size="sm" onClick={() => router.push(`/production/runs?run=${r.runId}`)}>
                    {tx.openRunNo(r.runNo ?? '—')}
                  </Button>
                </div>
              ) : null}
            </CardContent>
          </Card>
          <Card>
            <CardHeader>
              <CardTitle>{tx.report}</CardTitle>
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
        </div>
        <Card className="self-start">
          <CardHeader>
            <CardTitle>{tx.review}</CardTitle>
          </CardHeader>
          <CardContent className="text-[13.5px]">
            {pending ? (
              <>
                <p className="m-0 text-ink">{r.overdue ? tx.wasDue(formatDay(r.reviewDueDate)) : tx.dueOn(formatDay(r.reviewDueDate))}</p>
                <p className="m-0 mt-1 text-ink-2">{canReview ? tx.checkReview : mine ? tx.yourReportReviewed : tx.reviewedByPlanning}</p>
                {canReview ? (
                  <div className="mt-4 flex flex-col gap-2">
                    <Button variant="primary" onClick={() => setAsk('accept')}>
                      {tx.accept}
                    </Button>
                    <Button variant="danger-outline" onClick={() => setAsk('correct')}>
                      {tx.correctionNeeded}
                    </Button>
                  </div>
                ) : null}
              </>
            ) : (
              <dl className="m-0 grid grid-cols-1 gap-y-1">
                <dt className="text-ink-2">{tx.reviews[r.reviewStatus]}</dt>
                <dd className="m-0 text-ink">{`${when(r.reviewedAt)}${r.reviewedByName ? ` · ${r.reviewedByName}` : ''}`}</dd>
                {r.reviewNote ? (
                  <>
                    <dt className="mt-2 text-ink-2">{tx.note}</dt>
                    <dd className="m-0 text-ink">{r.reviewNote}</dd>
                  </>
                ) : null}
              </dl>
            )}
          </CardContent>
        </Card>
      </div>

      <ConfirmDialog
        open={ask === 'accept'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askAccept(r.reportNo)}
        description={tx.acceptNote(r.woNo)}
        confirmLabel={tx.accept}
        onConfirm={() => review('ACCEPTED', null)}
      />
      <ConfirmDialog
        open={ask === 'correct'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askCorrection(r.reportNo)}
        description={tx.correctionNote}
        confirmLabel={tx.correctionNeeded}
        tone="danger"
        reason={{ label: tx.whatToCorrect, minLength: 3 }}
        onConfirm={(why) => review('CORRECTION_NEEDED', why ?? '')}
      />
    </EnterprisePage>
  );
}
