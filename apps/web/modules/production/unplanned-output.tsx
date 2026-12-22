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
} from '@eora/ui';
import { MasterScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import type { MasterResource } from '@/modules/master/types';
import { when } from '@/modules/master/version-ui';
import { unitPrecisionError } from '@/modules/materials/resources';
import { useSelfApproval } from '@/modules/admin/self-approval';
import { NgPlaceField, refusal, scaled } from '@/modules/quality/repair-parts';
import { Quantity } from '@/components/quantity';
import { formatDay, formatQty } from '@/components/format';
import { METHODS as RUN_METHODS, SCRAP_REASONS } from './runs';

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
  parts: { id: string; code: string; name: string; uomCode: string; uomDecimals: number; pairedItemCode: string | null; materialItemIds: string[] }[];
  scrapItems: { id: string; code: string; name: string; uomCode: string; uomDecimals: number }[];
};

const BASE = '/production/unplanned-output';
const VIEW = 'production.unplanned.view';
const REPORT = 'production.unplanned.report';
const REVIEW = 'production.unplanned.review';

/** Doc 49 U-6. */
const REASONS = [
  { value: 'MATERIAL_REMNANT', label: 'Leftover material' },
  { value: 'TRIAL_SAMPLE', label: 'Trial or sample' },
  { value: 'URGENT_CUSTOMER', label: 'Urgent customer request' },
  { value: 'NG_REPLACEMENT', label: 'NG replacement' },
  { value: 'OTHER', label: 'Other (explain)' },
];
const reasonLabel = (code: string) => REASONS.find((r) => r.value === code)?.label ?? code;
/** What was used is always measured here: an unmeasured lot stays with the work order it was issued to. */
const METHODS = RUN_METHODS.filter((m) => m.value !== 'UNMEASURED_BY_DIFFERENCE');
const REVIEW_BADGE: Record<ReviewStatus, { label: string; tone: 'info' | 'success' | 'warning' }> = {
  PENDING: { label: 'Waiting for review', tone: 'info' },
  ACCEPTED: { label: 'Accepted', tone: 'success' },
  CORRECTION_NEEDED: { label: 'Correction needed', tone: 'warning' },
};
const CATEGORY: Record<string, string> = { OUTPUT_GOOD: 'Good', OUTPUT_NG_REWORK: 'NG rework', OUTPUT_NG_REJECT: 'NG reject' };

function ReviewBadge({ status, overdue }: { status: ReviewStatus; overdue: boolean }) {
  return overdue ? <Badge tone="danger">Review overdue</Badge> : <Badge tone={REVIEW_BADGE[status].tone}>{REVIEW_BADGE[status].label}</Badge>;
}

export const UNPLANNED_REPORTS: MasterResource<ReportRow> = {
  id: 'unplanned-output',
  resource: 'production.unplanned_reports',
  permission: { view: VIEW, create: REPORT, label: 'unplanned output' },
  title: 'Unplanned Output',
  itemLabel: 'reports',
  singular: 'report',
  createLabel: 'Report unplanned output',
  createHref: `${BASE}?new=1`,
  openHref: (r) => `${BASE}?report=${r.id}`,
  searchPlaceholder: 'Search report, part or work order…',
  rowLabel: (r) => `${r.code} ${r.itemCode}`,
  defaultSort: [{ id: 'reportedAt', desc: true }],
  filters: [
    PLANT_FILTER,
    {
      key: 'reviewStatus',
      type: 'multiselect',
      source: 'static',
      label: 'Review',
      options: (Object.keys(REVIEW_BADGE) as ReviewStatus[]).map((value) => ({ value, label: REVIEW_BADGE[value].label })),
    },
    { key: 'overdue', type: 'select', source: 'static', label: 'Review day', options: [{ value: 'true', label: 'Passed without review' }] },
    { key: 'reasonCode', type: 'multiselect', source: 'static', label: 'Reason', options: REASONS },
  ],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'code', header: 'Report', lead: true, sortable: true, cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'itemName', header: 'Part name', textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'itemCode', header: 'Part no.', sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'reviewStatus', header: 'Review', sortable: true, critical: true, cell: (r) => <ReviewBadge status={r.reviewStatus} overdue={r.overdue} /> },
    { id: 'reviewDueDate', header: 'Review by', sortable: true, cell: (r) => formatDay(r.reviewDueDate) },
    { id: 'qty', header: 'Quantity', numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    { id: 'workCenterCode', header: 'Work center', sortable: true, cell: (r) => r.workCenterCode },
    { id: 'reasonCode', header: 'Reason', cell: (r) => reasonLabel(r.reasonCode), title: (r) => r.note ?? undefined },
    { id: 'productionDate', header: 'Production date', sortable: true, cell: (r) => formatDay(r.productionDate) },
    { id: 'workOrderCode', header: 'Work order', cell: (r) => <span className="font-mono">{r.workOrderCode}</span> },
    { id: 'reportedByName', header: 'Reported by', cell: (r) => r.reportedByName ?? '—', title: (r) => when(r.reportedAt) },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Output is reported on its own page.')),
  update: () => Promise.reject(new Error('A report keeps what was reported: it is corrected by reversing its posting.')),
  readOnly: () => 'A report keeps what was reported: it is corrected by reversing its posting.',
};

/** Production → Unplanned Output: the list, one report with `?report=<id>`, or the form with `?new=1`. */
export function UnplannedOutputScreen() {
  const params = useSearchParams();
  const id = params?.get('report');
  if (id) return <ReportPage key={id} id={id} />;
  return params?.get('new') ? <NewReport /> : <MasterScreen config={UNPLANNED_REPORTS} />;
}

function BackButton() {
  const router = useRouter();
  return (
    <Button onClick={() => router.push(BASE)}>
      <ArrowLeft aria-hidden="true" className="size-4" />
      All reports
    </Button>
  );
}

function Denied({ title }: { title: string }) {
  return (
    <div className="p-6 max-md:p-4">
      <PermissionDeniedState title={title} description="Ask a tenant administrator for a production or planning role." />
    </div>
  );
}

type Used = { key: string; line: string; method: string; qty: string; evidence: string };
type Scrap = { key: string; itemId: string; qty: string; reasonCode: string; note: string };
const materialKey = (m: Options['materials'][number]) => `${m.workOrderId}|${m.itemId}|${m.lotId ?? ''}`;
const NUMBER = /^\d+(\.\d+)?$/;
const blankUsed = (): Used => ({ key: crypto.randomUUID(), line: '', method: '', qty: '', evidence: '' });

function NewReport() {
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

  if (me.isPending || (canReport && centers.isPending)) return <LoadingState title="Loading" />;
  if (!canReport) return <Denied title="Reporting unplanned output is not available for your roles" />;
  if (!centers.data) {
    return (
      <div className="p-6 max-md:p-4">
        <ErrorState
          title="The form could not be loaded"
          description="Check your connection and try again."
          action={
            <Button size="sm" onClick={() => void centers.refetch()}>
              Try again
            </Button>
          }
        />
      </div>
    );
  }

  // what the chosen work center has; nothing to choose from until it is read
  const ready = !!options.data;
  const o: Options = { ...(options.data ?? { machines: [], materials: [], parts: [], scrapItems: [] }), workCenters: centers.data.workCenters };
  const center = o.workCenters.find((w) => w.id === workCenterId);
  const part = ready ? o.parts.find((p) => p.id === partId) : undefined;
  const materials = ready ? o.materials.filter((m) => !part || part.materialItemIds.includes(m.itemId)) : [];
  const lineOf = (k: string) => materials.find((m) => materialKey(m) === k);
  const scrapItem = (id: string) => o.scrapItems.find((s) => s.id === id);
  const uom = part?.uomCode ?? 'PCS';
  const reworks = [made.rework, made.pairedRework].some((v) => Number(v) > 0);
  const rejects = [made.reject, made.pairedReject].some((v) => Number(v) > 0);
  const pieces: [string, string][] = [
    ['Good', made.good],
    ['NG rework', made.rework],
    ['NG reject', made.reject],
    ...(part?.pairedItemCode
      ? ([
          [`${part.pairedItemCode} good`, made.pairedGood],
          [`${part.pairedItemCode} NG rework`, made.pairedRework],
          [`${part.pairedItemCode} NG reject`, made.pairedReject],
        ] as [string, string][])
      : []),
  ];

  const check = (): string | null => {
    if (!center || !ready) return 'Choose the work center.';
    if (!part) return 'Choose the part that was made.';
    if (!reason) return 'Choose why it was made without a work order.';
    if (reason === 'OTHER' && note.trim().length < 3) return 'Explain it in the note when the reason is Other.';
    if (used.length === 0) return 'Enter the material that was used.';
    const seen = new Set<string>();
    for (const [i, u] of used.entries()) {
      const m = lineOf(u.line);
      if (!m) return `Material ${i + 1}: choose the material and lot.`;
      const label = `${m.itemCode}${m.lotNo ? ` ${m.lotNo}` : ''}`;
      if (seen.has(u.line)) return `${label}: enter each lot of a work order once.`;
      seen.add(u.line);
      if (!u.method) return `${label}: choose how it was measured.`;
      if (!NUMBER.test(u.qty)) return `${label}: enter the measured quantity.`;
      const precision = unitPrecisionError(u.qty, m.uomCode, m.uomDecimals);
      if (precision) return `${label}: ${precision}`;
      const consumed = u.method === 'WEIGHED_CONSUMED' ? scaled(u.qty) : scaled(m.qty) - scaled(u.qty);
      if (consumed <= 0n)
        return u.method === 'WEIGHED_CONSUMED'
          ? `${label}: enter the used quantity.`
          : `${label}: what is left must be less than the ${formatQty(m.qty, m.uomCode)} here.`;
      if (consumed > scaled(m.qty)) return `${label}: only ${formatQty(m.qty, m.uomCode)} of ${m.workOrderCode} is here.`;
      if (!u.evidence.trim()) return `${label}: enter the evidence (scale, counter).`;
    }
    // one posting has one material owner (D-135): a customer's lot never goes together with company or another customer's material
    if (new Set(used.map((u) => lineOf(u.line)?.ownerCustomerId ?? '')).size > 1)
      return 'Material of different owners cannot go into one report. Report each owner on its own.';
    for (const [label, v] of pieces) {
      if (!v) continue;
      if (!NUMBER.test(v)) return `${label}: enter a quantity in ${uom}.`;
      const precision = unitPrecisionError(v, uom, part.uomDecimals);
      if (precision) return `${label}: ${precision}`;
    }
    if (!pieces.some(([, v]) => Number(v) > 0)) return 'Enter the pieces made: good or NG.';
    for (const s of scrap) {
      const item = scrapItem(s.itemId);
      if (!item) return 'Choose the scrap item of each scrap line.';
      if (!NUMBER.test(s.qty) || Number(s.qty) <= 0) return `${item.code}: enter the scrap weight.`;
      const precision = unitPrecisionError(s.qty, item.uomCode, item.uomDecimals);
      if (precision) return `${item.code}: ${precision}`;
      if (!s.reasonCode) return `${item.code}: choose the reason.`;
      if (s.reasonCode === 'OTHER' && s.note.trim().length < 3) return `${item.code}: explain the scrap when the reason is Other.`;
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
    <EnterprisePage title="Report unplanned output" actions={<BackButton />}>
      {options.isError ? (
        <InlineAlert
          tone="danger"
          title="What is at this work center could not be loaded"
          className="mb-4"
          action={
            <Button size="sm" onClick={() => void options.refetch()}>
              Try again
            </Button>
          }
        >
          {refusal(options.error, 'Check your connection and try again.')}
        </InlineAlert>
      ) : null}
      <div className="flex max-w-4xl flex-col gap-4">
        <Card>
          <CardHeader>
            <CardTitle>What was made</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
              <Field label="Work center" required>
                {(control) => (
                  <Select
                    {...control}
                    value={workCenterId}
                    onValueChange={(v) => {
                      setWorkCenterId(v);
                      setMachineId('');
                      setPartId('');
                      setUsed([blankUsed()]);
                      setReworkLocationId('');
                      setNgLocationId('');
                      setOverAsked(false);
                      setProblem(null);
                    }}
                    placeholder={o.workCenters.length === 0 ? 'No work center in your plants' : 'Choose the work center'}
                    options={o.workCenters.map((w) => ({ value: w.id, label: `${w.code} · ${w.name} · ${w.plantCode}` }))}
                  />
                )}
              </Field>
              <Field label="Machine">
                {(control) => (
                  <Select
                    {...control}
                    value={machineId}
                    onValueChange={setMachineId}
                    disabled={!ready || o.machines.length === 0}
                    placeholder={ready && o.machines.length === 0 ? 'No machine at this work center' : 'Optional'}
                    options={ready ? o.machines.map((m) => ({ value: m.id, label: `${m.code} · ${m.name}` })) : []}
                  />
                )}
              </Field>
              <Field
                label="Part"
                required
                hint="Only parts with an approved BOM and routing for this work center. Ask planning when yours is missing."
                className="col-span-2 max-md:col-span-1"
              >
                {(control) => (
                  <Select
                    {...control}
                    value={partId}
                    onValueChange={(v) => {
                      setPartId(v);
                      setUsed([blankUsed()]);
                      setMade((all) => ({ ...all, pairedGood: '', pairedRework: '', pairedReject: '' }));
                      setOverAsked(false);
                      setProblem(null);
                    }}
                    disabled={!ready}
                    placeholder={
                      !workCenterId
                        ? 'Choose the work center first'
                        : !ready
                          ? 'Loading…'
                          : o.parts.length === 0
                            ? 'No part can be reported here'
                            : 'Choose the part'
                    }
                    options={
                      ready ? o.parts.map((p) => ({ value: p.id, label: `${p.code} · ${p.name}${p.pairedItemCode ? ` (with ${p.pairedItemCode})` : ''}` })) : []
                    }
                  />
                )}
              </Field>
              <Field label="Why without a work order" required>
                {(control) => <Select {...control} value={reason} onValueChange={setReason} placeholder="Choose the reason" options={REASONS} />}
              </Field>
              <Field label="Note" required={reason === 'OTHER'} className="col-span-2 max-md:col-span-1">
                {(control) => <Textarea {...control} rows={2} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}
              </Field>
            </div>
            <fieldset className="m-0 mt-4 min-w-0 border-0 p-0">
              <legend className="p-0 text-[13.5px] font-semibold text-ink">{part?.pairedItemCode ? part.code : 'Pieces'}</legend>
              <div className="mt-2 grid grid-cols-3 gap-3 max-md:grid-cols-1">
                {qtyField('Good', 'good')}
                {qtyField('NG rework', 'rework')}
                {qtyField('NG reject', 'reject')}
              </div>
            </fieldset>
            {part?.pairedItemCode ? (
              <fieldset className="m-0 mt-4 min-w-0 border-0 p-0">
                <legend className="p-0 text-[13.5px] font-semibold text-ink">{part.pairedItemCode}</legend>
                <div className="mt-2 grid grid-cols-3 gap-3 max-md:grid-cols-1">
                  {qtyField(`${part.pairedItemCode} good`, 'pairedGood')}
                  {qtyField(`${part.pairedItemCode} NG rework`, 'pairedRework')}
                  {qtyField(`${part.pairedItemCode} NG reject`, 'pairedReject')}
                </div>
              </fieldset>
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
            <CardTitle>Material used</CardTitle>
          </CardHeader>
          <CardContent>
            {part && materials.length === 0 ? (
              <InlineAlert tone="warning" title={`No material of ${part.code} is at this work center`}>
                Material must be issued to a running work order here before output can be reported.
              </InlineAlert>
            ) : (
              <>
                <p className="m-0 text-[13px] text-ink-2">Weigh or count it. The rest stays with the work order it was issued to.</p>
                {used.map((u, i) => {
                  const m = lineOf(u.line);
                  return (
                    <div
                      key={u.key}
                      className="mt-3 grid grid-cols-2 items-end gap-3 border-t border-line pt-3 first-of-type:border-t-0 first-of-type:pt-0 max-md:grid-cols-1"
                    >
                      <Field
                        label={`Material and lot ${i + 1}`}
                        hint={m ? `${formatQty(m.qty, m.uomCode)} here, issued to ${m.workOrderCode}` : undefined}
                        className="col-span-2 max-md:col-span-1"
                      >
                        {(control) => (
                          <Select
                            {...control}
                            value={u.line}
                            onValueChange={(v) => patchUsed(i, { line: v })}
                            disabled={!part}
                            placeholder={part ? 'Choose the material' : 'Choose the part first'}
                            options={materials.map((x) => ({
                              value: materialKey(x),
                              label: `${x.itemCode} · ${x.lotNo ?? 'no lot'} · ${formatQty(x.qty, x.uomCode)} from ${x.workOrderCode}${x.ownerCode ? ` · owner ${x.ownerCode}` : ''}`,
                            }))}
                          />
                        )}
                      </Field>
                      <Field label={`How measured ${i + 1}`}>
                        {(control) => (
                          <Select {...control} value={u.method} onValueChange={(v) => patchUsed(i, { method: v })} placeholder="Choose" options={METHODS} />
                        )}
                      </Field>
                      <Field label={`${u.method === 'WEIGHED_CONSUMED' ? 'Used' : u.method ? 'Left' : 'Measured'} ${i + 1}${m ? ` (${m.uomCode})` : ''}`}>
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
                      <Field label={`Evidence ${i + 1}`} hint="Scale or counter, e.g. Scale S-01.">
                        {(control) => <Input {...control} maxLength={200} value={u.evidence} onChange={(e) => patchUsed(i, { evidence: e.target.value })} />}
                      </Field>
                      {used.length > 1 ? (
                        <div className="flex justify-end">
                          <Button variant="ghost" aria-label={`Remove material ${i + 1}`} onClick={() => setUsed((all) => all.filter((_, j) => j !== i))}>
                            <Trash2 aria-hidden="true" className="size-4" />
                          </Button>
                        </div>
                      ) : null}
                    </div>
                  );
                })}
                <Button size="sm" className="mt-3" disabled={!part || used.length >= 20} onClick={() => setUsed((all) => [...all, blankUsed()])}>
                  <Plus aria-hidden="true" className="size-4" />
                  Add material
                </Button>
              </>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Scrap</CardTitle>
          </CardHeader>
          <CardContent>
            {scrap.map((s, i) => (
              <div key={s.key} className="mb-3 grid grid-cols-2 items-end gap-3 border-b border-line pb-3 max-md:grid-cols-1">
                <Field label={`Scrap item ${i + 1}`}>
                  {(control) => (
                    <Select
                      {...control}
                      value={s.itemId}
                      onValueChange={(v) => patchScrap(i, { itemId: v })}
                      placeholder="Choose scrap item"
                      options={o.scrapItems.map((it) => ({ value: it.id, label: `${it.code} · ${it.name}` }))}
                    />
                  )}
                </Field>
                <Field label={`Weight ${i + 1}${scrapItem(s.itemId) ? ` (${scrapItem(s.itemId)!.uomCode})` : ''}`}>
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
                <Field label={`Scrap reason ${i + 1}`}>
                  {(control) => (
                    <Select
                      {...control}
                      value={s.reasonCode}
                      onValueChange={(v) => patchScrap(i, { reasonCode: v })}
                      placeholder="Choose"
                      options={SCRAP_REASONS}
                    />
                  )}
                </Field>
                <Field label={`Scrap note ${i + 1}`}>
                  {(control) => <Input {...control} maxLength={500} value={s.note} onChange={(e) => patchScrap(i, { note: e.target.value })} />}
                </Field>
                <div className="col-span-full flex justify-end">
                  <Button variant="ghost" aria-label={`Remove scrap ${i + 1}`} onClick={() => setScrap((all) => all.filter((_, j) => j !== i))}>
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
              Add scrap
            </Button>
            {scrap.length === 0 ? (
              <label className="mt-3 flex items-center gap-2 text-[13.5px] text-ink">
                <Checkbox checked={noScrap} onChange={(e) => setNoScrap(e.target.checked)} />
                There was no scrap
              </label>
            ) : null}
          </CardContent>
        </Card>
        {overAsked ? (
          <Field
            label="Why more pieces than the material allows"
            hint="Or correct the pieces or the material. With a reason, the posting is marked over-reported and opens a reconciliation case."
          >
            {(control) => <Input {...control} maxLength={500} value={overReason} onChange={(e) => setOverReason(e.target.value)} />}
          </Field>
        ) : null}
        {/* beside the button that raised it: the form is long, and on a phone its top is out of sight */}
        {problem ? (
          <InlineAlert
            tone="danger"
            title="Not reported"
            action={
              maybeReported ? (
                <Button size="sm" onClick={() => router.push(BASE)}>
                  Open the list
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
            Report output
          </Button>
        </div>
      </div>

      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={
          part
            ? `Report ${pieces
                .filter(([, v]) => Number(v) > 0)
                .map(([label, v]) => `${label} ${v}`)
                .join(', ')} ${uom} of ${part.code}?`
            : 'Report this output?'
        }
        description="It is posted now with its own work order. Another person reviews it; a mistake is corrected by a reversal."
        confirmLabel="Report output"
        onConfirm={async () => {
          try {
            await send();
          } catch (e) {
            const errors = e instanceof ApiError ? (e.problem as { errors?: Record<string, string[]> } | undefined)?.errors : undefined;
            if (errors?.overReportReason) setOverAsked(true);
            // an earlier try may have been posted while its answer was lost, and the form changed since
            const reused = e instanceof ApiError && e.problem?.code === 'IDEMPOTENCY_KEY_REUSED';
            setMaybeReported(reused);
            setProblem(
              reused
                ? 'An earlier try of this report may already be posted. Check the list before you report it again.'
                : refusal(e, 'The output could not be reported. Try again.'),
            );
          }
        }}
      />
    </EnterprisePage>
  );
}

function ReportPage({ id }: { id: string }) {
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

  if (me.isPending || (canView && report.isPending)) return <LoadingState title="Loading report" />;
  if (!canView) return <Denied title="Unplanned output is not available for your roles" />;
  const r = report.data;
  if (!r) {
    const missing = report.error instanceof ApiError && report.error.status === 404;
    return (
      <div className="p-6 max-md:p-4">
        {missing ? (
          <EmptyState
            title="Report not found in your plants"
            action={
              <Button size="sm" onClick={() => router.push(BASE)}>
                Back to reports
              </Button>
            }
          />
        ) : (
          <ErrorState
            title="The report could not be loaded"
            description="Check your connection and try again."
            action={
              <Button size="sm" onClick={() => void report.refetch()}>
                Try again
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
      throw new Error(refusal(e, 'The review could not be saved. Try again.'));
    }
    setAsk(null);
    setNotice(decision === 'ACCEPTED' ? `${r.reportNo} accepted` : `${r.reportNo} sent back for a correction`);
    void client.invalidateQueries({ queryKey: ['master'] });
  };
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: 'Part', value: `${r.itemCode} · ${r.itemName}` },
    { label: 'Why', value: reasonLabel(r.reasonCode) },
    { label: 'Note', value: r.note ?? '—' },
    { label: 'Work center', value: `${r.plantCode} / ${r.workCenterCode}${r.machineCode ? ` · ${r.machineCode}` : ''}` },
    { label: 'Production date', value: formatDay(r.productionDate) },
    { label: 'Work order', value: <span className="font-mono">{r.woNo}</span> },
    {
      label: 'Posting',
      value: (
        <span className="inline-flex flex-wrap items-center gap-2">
          <span className="font-mono">{r.postingDocNo ?? '—'}</span>
          {r.postingStatus === 'REVERSED' ? <DomainStatusBadge domain="document" status="REVERSED" /> : null}
          {r.correctionDocNo ? <span>corrected by {r.correctionDocNo}</span> : null}
        </span>
      ),
    },
    { label: 'Reported', value: `${when(r.reportedAt)}${r.reportedByName ? ` · ${r.reportedByName}` : ''}` },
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
              Dismiss
            </Button>
          }
        />
      ) : null}
      {r.reviewStatus === 'CORRECTION_NEEDED' && r.correctionDocNo ? (
        <InlineAlert tone="info" title={`Corrected by ${r.correctionDocNo}`} className="mb-4">
          {r.workOrderStatus === 'CLOSED'
            ? 'The figures below are the corrected ones.'
            : `The figures below are the corrected ones. Planning closes ${r.woNo} next.`}
        </InlineAlert>
      ) : r.reviewStatus === 'CORRECTION_NEEDED' ? (
        <InlineAlert tone="warning" title={`Correction needed: ${r.reviewNote ?? ''}`} className="mb-4">
          {r.postingStatus === 'REVERSED'
            ? `${r.postingDocNo} is reversed. A production leader posts the right figures on the run, then planning closes the work order.`
            : `Ask for the reversal of ${r.postingDocNo} in Inventory, Reversals. Then a production leader posts the right figures on the run.`}
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_320px] gap-4 max-lg:grid-cols-1">
        <div className="flex min-w-0 flex-col gap-4">
          <Card>
            <CardHeader>
              <CardTitle>{r.postingStatus === 'REVERSED' && !r.correctionDocNo ? 'What was reported (reversed)' : 'What was posted'}</CardTitle>
            </CardHeader>
            <CardContent className="flex flex-col gap-5">
              {list(
                'Pieces',
                r.output.map((l) => ({
                  key: `${l.category}${line(l)}`,
                  what: `${CATEGORY[l.category] ?? l.category} · ${line(l)}`,
                  qty: l.qty,
                  uom: l.uomCode,
                })),
                'No pieces',
              )}
              {list(
                'Material used',
                r.material.map((l) => ({
                  key: line(l),
                  what: `${line(l)}${l.workOrderCode ? `, issued to ${l.workOrderCode}` : ''}`,
                  qty: l.qty,
                  uom: l.uomCode,
                })),
                'No material',
              )}
              {list(
                'Scrap',
                r.scrap.map((l) => ({ key: line(l), what: line(l), qty: l.qty, uom: l.uomCode })),
                'No scrap',
              )}
              {r.runId && permissions.includes('production.run.view') ? (
                <div>
                  <Button size="sm" onClick={() => router.push(`/production/runs?run=${r.runId}`)}>
                    Open run {r.runNo}
                  </Button>
                </div>
              ) : null}
            </CardContent>
          </Card>
          <Card>
            <CardHeader>
              <CardTitle>Report</CardTitle>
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
            <CardTitle>Review</CardTitle>
          </CardHeader>
          <CardContent className="text-[13.5px]">
            {pending ? (
              <>
                <p className="m-0 text-ink">
                  {r.overdue ? 'Was due' : 'Due'} {formatDay(r.reviewDueDate)}
                </p>
                <p className="m-0 mt-1 text-ink-2">
                  {canReview
                    ? 'Check the pieces, the material and the reason. QC does not wait for this.'
                    : mine
                      ? 'Planning or another production leader reviews your report.'
                      : 'Planning or a production leader reviews it.'}
                </p>
                {canReview ? (
                  <div className="mt-4 flex flex-col gap-2">
                    <Button variant="primary" onClick={() => setAsk('accept')}>
                      Accept
                    </Button>
                    <Button variant="danger-outline" onClick={() => setAsk('correct')}>
                      Correction needed
                    </Button>
                  </div>
                ) : null}
              </>
            ) : (
              <dl className="m-0 grid grid-cols-1 gap-y-1">
                <dt className="text-ink-2">{REVIEW_BADGE[r.reviewStatus].label}</dt>
                <dd className="m-0 text-ink">{`${when(r.reviewedAt)}${r.reviewedByName ? ` · ${r.reviewedByName}` : ''}`}</dd>
                {r.reviewNote ? (
                  <>
                    <dt className="mt-2 text-ink-2">Note</dt>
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
        title={`Accept ${r.reportNo}?`}
        description={`This closes ${r.woNo}.`}
        confirmLabel="Accept"
        onConfirm={() => review('ACCEPTED', null)}
      />
      <ConfirmDialog
        open={ask === 'correct'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Ask for a correction of ${r.reportNo}?`}
        description="The reporter sees your note. The posting stays until it is reversed."
        confirmLabel="Correction needed"
        tone="danger"
        reason={{ label: 'What needs correcting', minLength: 3 }}
        onConfirm={(why) => review('CORRECTION_NEEDED', why ?? '')}
      />
    </EnterprisePage>
  );
}
