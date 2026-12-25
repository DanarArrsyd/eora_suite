'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { ArrowLeft, Download, FileText, Plus, Trash2 } from 'lucide-react';
import { api, call, failureMessage, useMe } from '@eora/features/auth';
import {
  ConfirmDialog,
  DataTable,
  EnterprisePage,
  FormActions,
  FormGrid,
  FormGridWide,
  FormPage,
  type EoraColumn,
  type FilterField,
} from '@eora/features/patterns';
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
  IconButton,
  InlineAlert,
  Input,
  LoadingState,
  PermissionDeniedState,
  Select,
  type IsoDate,
} from '@eora/ui';
import { formatDay, formatMoment, formatNumber, formatQty } from '@/components/format';
import { Quantity } from '@/components/quantity';
import { MasterScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryOptions } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';

/*
 * SPK per Line (doc 38, D-138), slices 1–3. PPIC → SPK Line: the planner drafts one SPK per line and production day, plans
 * released work-order operations on the line's machines, watches the load per machine against the line's hours per shift,
 * and releases it; a released SPK changes through a revision; a closed SPK's remaining is carried to a later day. Production
 * → SPK Line: production reads the released SPKs and starts a run from a line; what the run posts is the line's actual.
 * The SPK never posts stock.
 */

type Mode = 'plan' | 'production';
const BASE: Record<Mode, string> = { plan: '/ppic/spk-line', production: '/production/spk-line' };
const STATUS: Record<string, { label: string; tone: 'neutral' | 'info' | 'success' | 'warning' }> = {
  DRAFT: { label: 'Draft', tone: 'neutral' },
  RELEASED: { label: 'Released', tone: 'info' },
  CLOSED: { label: 'Closed', tone: 'success' },
  CANCELLED: { label: 'Cancelled', tone: 'neutral' },
  SUPERSEDED: { label: 'Superseded', tone: 'warning' },
};
const statusBadge = (s: string) => <Badge tone={STATUS[s]?.tone ?? 'neutral'}>{STATUS[s]?.label ?? s}</Badge>;

type SpkRow = {
  id: string;
  code: string;
  version: number;
  status: string;
  plantId: string;
  plantCode: string;
  workCenterId: string;
  workCenterCode: string;
  workCenterName: string;
  productionDate: string;
  revision: number;
  previousId: string | null;
  reference: string | null;
  note: string | null;
  revisionReason: string | null;
  lineCount: number;
  releasedAt: string | null;
  releasedByName: string | null;
  closedAt?: string | null;
  closedByName?: string | null;
  /** S-6: closed by the system 24 h after the production day, not by a planner. */
  closedAutomatically?: boolean;
};
type SpkLine = {
  id: string;
  lineNo: number;
  workOrderId: string;
  workOrderCode: string;
  itemCode: string;
  itemName: string;
  /** The second part made on the same strokes, as many as planned of each (D-164 R-8). */
  pairedItemCode?: string | null;
  pairedItemName?: string | null;
  uomCode: string;
  dueDate: string;
  routingOperationId: string;
  opSeq: number;
  opCount: number;
  processName: string;
  machineId: string;
  machineCode: string;
  machineName: string;
  shiftId: string | null;
  shiftCode: string | null;
  plannedQty: string;
  priority: number;
  setupMinutes: string;
  qcSampleMinutes: string;
  note: string | null;
  sph: string | null;
  hours: string | null;
  /** The line through its revisions: a revision keeps it, so what production posted stays on the line. */
  lineKey: string;
  carriedFromSpk: string | null;
  progress: LineProgress;
};
/**
 * Plan vs actual of a line (slice 3): what the runs started from it posted. Remaining = planned − (good + NG). A line that
 * makes two parts is as far as the part with more pieces: one stroke makes both, so they are never added up.
 */
type LineProgress = {
  goodQty: string;
  ngReworkQty: string;
  ngRejectQty: string;
  pairedGoodQty?: string;
  pairedNgReworkQty?: string;
  pairedNgRejectQty?: string;
  scrapKg: string;
  doneQty: string;
  remainingQty: string;
  runs: number;
  openRuns: number;
  openRunId: string | null;
  openRunCode: string | null;
  started: boolean;
  /** False on a process that is not counted (D-173 (5)): the line of `reportedBy` takes its result. */
  counted?: boolean;
  reportedBy?: { opSeq: number; processName: string } | null;
};
type MachineLoad = {
  machineId: string;
  machineCode: string;
  machineName: string;
  hours: string;
  notCalculableLines: number;
  capacityHours: string | null;
  balanceHours: string | null;
  overloaded: boolean;
  /** One entry per shift of the machine (lines without a shift share one); the machine is overloaded when one shift is. */
  shifts: { shiftId: string | null; shiftCode: string | null; hours: string; capacityHours: string | null; balanceHours: string | null; overloaded: boolean }[];
};
type SpkDetail = SpkRow & {
  lines: SpkLine[];
  machineLoad: MachineLoad[];
  hoursPerShift: string | null;
  revisions: { id: string; revision: number; status: string; reason: string | null }[];
};
type Operation = {
  workOrderId: string;
  workOrderCode: string;
  itemCode: string;
  itemName: string;
  pairedItemCode?: string | null;
  qty: string;
  uomCode: string;
  dueDate: string;
  operationId: string;
  opSeq: number;
  processName: string;
  setupMinutes: string;
  sph: string | null;
  /** What its process has to make, and what of it no other SPK plans or has made. */
  plannedQty?: string;
  openQty?: string;
  reportedBy?: { opSeq: number; processName: string } | null;
};
type Options = { operations: Operation[]; machines: { id: string; code: string; name: string }[]; shifts: { id: string; code: string; name: string }[] };
type Draft = {
  key: string;
  /** Set for a saved line (kept through save and revision); absent for a new one. */
  lineKey?: string;
  /** Production started this line: its work order, operation and machine stay, and it plans at least `doneQty`. */
  started: boolean;
  doneQty: string;
  operation: string;
  machineId: string;
  shiftId: string;
  plannedQty: string;
  /** The quantity is the one proposed, not typed: it follows the operation. */
  proposed?: boolean;
  priority: string;
  setupMinutes: string;
  qcSampleMinutes: string;
  note: string;
};
/** One select value for a WO operation: the WO and its routing operation. */
const opKey = (wo: string, op: string) => `${wo}|${op}`;

const FILTERS: FilterField[] = [
  PLANT_FILTER,
  {
    key: 'workCenterId',
    type: 'entity',
    entity: 'machine',
    label: 'Line',
    loadOptions: (_deps, signal) => queryOptions('core.work_centers', (r) => `${String(r.code)} · ${String(r.name)}`, {}, signal),
  },
  { key: 'status', type: 'multiselect', source: 'static', label: 'Status', options: Object.entries(STATUS).map(([value, s]) => ({ value, label: s.label })) },
];
// production reads released and closed SPKs only: its Status filter offers just those and narrows within them
const PRODUCTION_STATUSES = ['RELEASED', 'CLOSED'];
const PRODUCTION_FILTERS: FilterField[] = FILTERS.map((f) =>
  f.key === 'status' && f.type === 'multiselect' && f.source === 'static'
    ? { ...f, options: f.options.filter((o) => PRODUCTION_STATUSES.includes(o.value)) }
    : f,
);
const productionStatus = (filters: Record<string, string | string[]>) => {
  const picked = ([] as string[]).concat(filters.status ?? []).filter((s) => PRODUCTION_STATUSES.includes(s));
  return { ...filters, status: picked.length ? picked : PRODUCTION_STATUSES };
};

function listConfig(mode: Mode): MasterResource<SpkRow> {
  return {
    id: mode === 'plan' ? 'spk-line' : 'production-spk-line',
    resource: 'production.spk',
    permission: { view: 'production.spk.view', create: 'production.spk.create', label: 'SPK planning' },
    noCreate: mode === 'production',
    createLabel: 'New SPK',
    createHref: `${BASE.plan}?new=1`,
    secondaryAction: {
      label: 'Generate SPK',
      href: `${BASE.plan}?generate=1`,
      permissions: ['production.spk.create', 'planning.wo.create', 'planning.wo.submit'],
    },
    title: 'SPK Line',
    itemLabel: 'SPKs',
    singular: 'SPK',
    searchPlaceholder: 'Search SPK number or line…',
    rowLabel: (r) => r.code ?? `Draft ${r.workCenterCode} ${r.productionDate}`,
    defaultSort: [{ id: 'productionDate', desc: true }],
    filters: mode === 'production' ? PRODUCTION_FILTERS : FILTERS,
    filterPermissions: { plantId: 'master.org.view', workCenterId: 'master.org.view' },
    ...(mode === 'production' ? { mapFilters: productionStatus } : {}),
    columns: [
      {
        id: 'code',
        header: 'SPK',
        lead: true,
        sortable: true,
        cell: (r) => <span className="font-mono">{r.code ?? 'Draft'}</span>,
        sub: (r) => (r.revision > 1 ? `Revision ${r.revision}` : undefined),
      },
      { id: 'workCenterCode', header: 'Line', sortable: true, cell: (r) => r.workCenterCode },
      { id: 'workCenterName', header: 'Line name', textCol: true, cell: (r) => r.workCenterName, title: (r) => r.workCenterName },
      { id: 'productionDate', header: 'Production date', sortable: true, cell: (r) => formatDay(r.productionDate) },
      { id: 'status', header: 'Status', sortable: true, critical: true, cell: (r) => statusBadge(r.status) },
      { id: 'lineCount', header: 'Lines', numeric: true, cell: (r) => String(r.lineCount) },
      {
        id: 'releasedAt',
        header: 'Released',
        sortable: true,
        cell: (r) => (r.releasedAt ? formatMoment(r.releasedAt) : '—'),
      },
      { id: 'releasedByName', header: 'Released by', cell: (r) => r.releasedByName ?? '—' },
    ],
    openHref: (r) => `${BASE[mode]}?spk=${r.id}`,
    fields: [],
    blank: {},
    toForm: () => ({}),
    create: () => Promise.reject(new Error('An SPK is created on its own page.')),
    update: () => Promise.reject(new Error('An SPK is edited on its own page.')),
  };
}

/** PPIC → SPK Line (`mode="plan"`) and Production → SPK Line (`mode="production"`). */
export function SpkLineScreen({ mode }: { mode: Mode }) {
  const params = useSearchParams();
  const spk = params?.get('spk');
  if (spk) return <SpkPage key={spk} id={spk} mode={mode} />;
  if (mode === 'plan' && params?.get('new')) return <NewSpk />;
  if (mode === 'plan' && params?.get('generate')) return <GenerateSpk />;
  const carry = params?.get('carry');
  if (mode === 'plan' && carry) return <CarryOverSpk key={carry} id={carry} />;
  return <MasterScreen config={listConfig(mode)} />;
}

/** Today's date in the workspace time zone and the plant the planner works in. */
function usePlanContext() {
  const me = useMe();
  const plant = me.data?.activePlantId || me.data?.plants[0]?.id || '';
  const tenant = me.data?.tenants.find((t) => t.id === me.data?.activeTenantId);
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: tenant?.timezone ?? 'Asia/Jakarta' }).format(new Date());
  return { me, plant, today, permissions: me.data?.permissions ?? [] };
}

const BACK = { label: 'Back to SPK Line', href: BASE.plan };

/** New SPK (D-140 form page): an empty SPK for one line and day; its lines are planned on the SPK itself. */
function NewSpk() {
  const { me, plant, today, permissions } = usePlanContext();
  const router = useRouter();
  const [line, setLine] = React.useState('');
  const [date, setDate] = React.useState(today);
  const [reference, setReference] = React.useState('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);
  const lines = useQuery({
    queryKey: ['spk', 'lines', plant],
    queryFn: ({ signal }) => queryOptions('core.work_centers', (r) => `${String(r.code)} · ${String(r.name)}`, { plantId: plant, status: 'ACTIVE' }, signal),
    enabled: !!plant,
  });
  if (me.isPending) return <LoadingState title="Loading" />;
  if (!permissions.includes('production.spk.create')) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title="Planning an SPK is not available for your roles" description="Ask a tenant administrator for the planner role." />
      </div>
    );
  }
  const canGenerate = permissions.includes('planning.wo.create') && permissions.includes('planning.wo.submit');
  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setProblem(null);
    try {
      const res = (await call(() =>
        api.POST('/production/spk', { body: { plantId: plant, workCenterId: line, productionDate: date, reference: reference || null } }),
      )) as unknown as { data: SpkRow };
      router.replace(`${BASE.plan}?spk=${res.data.id}`);
    } catch (error) {
      setProblem(failureMessage(error));
      setBusy(false);
    }
  };
  return (
    <FormPage
      title="New SPK"
      back={BACK}
      aside={
        canGenerate ? (
          <section aria-label="Plan the whole day" className="rounded-lg border border-line bg-surface p-4 text-[13px] shadow-[var(--shadow-card)]">
            <h2 className="m-0 mb-1 text-sm font-semibold">Plan the whole day instead?</h2>
            <p className="m-0 mb-3 text-ink-2">Generate SPK fills every line&apos;s draft SPK from Daily Recovery in one go.</p>
            <Button size="sm" onClick={() => router.push(`${BASE.plan}?generate=1`)}>
              Generate SPK
            </Button>
          </section>
        ) : undefined
      }
    >
      <form onSubmit={create} aria-label="New SPK" className="flex flex-col gap-4">
        {problem ? (
          <InlineAlert tone="danger" title="SPK not created">
            {problem}
          </InlineAlert>
        ) : null}
        <FormGrid>
          <Field label="Line" required>
            {(c) => (
              <Select {...c} value={line} onValueChange={setLine} options={lines.data ?? []} placeholder={lines.isPending ? 'Loading…' : 'Choose a line'} />
            )}
          </Field>
          <Field label="Production date" required>
            {(c) => <DatePicker {...c} value={date as IsoDate} min={today as IsoDate} label="Production date" onChange={(v) => v && setDate(v)} />}
          </Field>
          <FormGridWide>
            <Field label="Factory reference" hint="Optional, e.g. the number on the paper form.">
              {(c) => <Input {...c} value={reference} maxLength={60} onChange={(e) => setReference(e.target.value)} />}
            </Field>
          </FormGridWide>
        </FormGrid>
        <FormActions>
          <Button type="button" onClick={() => router.push(BASE.plan)}>
            Cancel
          </Button>
          <Button type="submit" variant="primary" disabled={busy || !line}>
            {busy ? 'Creating…' : 'Create SPK'}
          </Button>
        </FormActions>
      </form>
    </FormPage>
  );
}

type Part = { itemCode: string; qty: string };
const parts = (all: Part[] | undefined, uom: string) => (all ?? []).map((p) => `${formatQty(p.qty, uom)} ${p.itemCode}`).join(', ') || '—';

type Generated = {
  productionDate: string;
  spks: { id: string; workCenterCode: string; created: boolean; linesAdded: number }[];
  workOrders: {
    id: string;
    code: string;
    itemCode: string;
    itemName: string;
    customerCode: string;
    qty: string;
    needQty?: string;
    sheets?: Part[];
    leftovers?: Part[];
  }[];
  overtime: {
    machineCode: string;
    workCenterCode: string;
    shiftCode: string | null;
    hours: string;
    qty: string;
    workOrderCode: string;
    itemCode: string;
    customerCode: string | null;
    opSeq: number;
    overLimit: boolean;
    limitHours: string | null;
    machineDayHours: string;
  }[];
  materialShort: { itemCode: string; itemName: string; customerCode: string; needQty: string; plannedQty: string; shortQty: string }[];
  skipped: { itemCode?: string; workOrderCode?: string; customerCode?: string; opSeq?: number; reason: string }[];
};
type Overtime = Generated['overtime'][number];
type Short = Generated['materialShort'][number];
type Skipped = Generated['skipped'][number] & { key: string };

const SPK_COLUMNS: EoraColumn<Generated['spks'][number]>[] = [
  {
    id: 'workCenterCode',
    header: 'Line',
    lead: true,
    cell: (x) => (
      <a className="font-medium text-link underline" href={`${BASE.plan}?spk=${x.id}`}>
        {x.workCenterCode}
      </a>
    ),
  },
  { id: 'linesAdded', header: 'Lines added', numeric: true, cell: (x) => String(x.linesAdded) },
  { id: 'created', header: 'Draft', cell: (x) => (x.created ? 'New draft' : 'Added to the existing draft') },
];
const WO_COLUMNS: EoraColumn<Generated['workOrders'][number]>[] = [
  { id: 'code', header: 'Work order', lead: true, cell: (w) => <span className="font-mono">{w.code}</span> },
  { id: 'itemName', header: 'Item name', textCol: true, cell: (w) => w.itemName, title: (w) => w.itemName ?? undefined },
  { id: 'itemCode', header: 'Item code', cell: (w) => w.itemCode },
  { id: 'customerCode', header: 'Customer', cell: (w) => w.customerCode },
  { id: 'needQty', header: 'Needed', numeric: true, cell: (w) => formatNumber(w.needQty ?? w.qty, 'PCS') },
  // more than needed when its sheets are whole (D-174)
  { id: 'qty', header: 'Quantity', numeric: true, critical: true, cell: (w) => formatNumber(w.qty, 'PCS') },
  { id: 'sheets', header: 'Sheets', cell: (w) => parts(w.sheets, 'SHEET') },
  { id: 'leftovers', header: 'Leftovers used', cell: (w) => parts(w.leftovers, 'PCS') },
];
const OT_COLUMNS: EoraColumn<Overtime>[] = [
  {
    id: 'machineCode',
    header: 'Machine',
    lead: true,
    cell: (o) => o.machineCode,
  },
  { id: 'workCenterCode', header: 'Work center', cell: (o) => o.workCenterCode },
  { id: 'shiftCode', header: 'Shift', cell: (o) => o.shiftCode ?? '—' },
  { id: 'hours', header: 'Overtime', numeric: true, critical: true, cell: (o) => `${o.hours} h`, sub: (o) => `Day total ${o.machineDayHours} h` },
  {
    id: 'workOrderCode',
    header: 'Work order',
    cell: (o) => <span className="font-mono">{o.workOrderCode}</span>,
    sub: (o) => `Op ${o.opSeq} · ${formatNumber(o.qty, 'PCS')}`,
  },
  { id: 'itemCode', header: 'Item', cell: (o) => o.itemCode },
  { id: 'customerCode', header: 'Customer', cell: (o) => o.customerCode ?? '—' },
  {
    id: 'overLimit',
    header: 'Plant limit',
    cell: (o) => (o.overLimit ? <Badge tone="warning">Over {o.limitHours} h</Badge> : o.limitHours ? `Within ${o.limitHours} h` : 'No limit'),
  },
];
const SHORT_COLUMNS: EoraColumn<Short>[] = [
  { id: 'itemName', header: 'Item name', lead: true, textCol: true, cell: (m) => m.itemName, title: (m) => m.itemName ?? undefined },
  { id: 'itemCode', header: 'Item code', cell: (m) => m.itemCode },
  { id: 'customerCode', header: 'Customer', cell: (m) => m.customerCode },
  { id: 'needQty', header: 'Needed', numeric: true, cell: (m) => formatNumber(m.needQty, 'PCS') },
  { id: 'plannedQty', header: 'Planned', numeric: true, cell: (m) => formatNumber(m.plannedQty, 'PCS') },
  { id: 'shortQty', header: 'Short', numeric: true, critical: true, cell: (m) => formatNumber(m.shortQty, 'PCS') },
];
const SKIP_COLUMNS: EoraColumn<Skipped>[] = [
  {
    id: 'what',
    header: 'Work order or item',
    lead: true,
    cell: (x) => x.workOrderCode ?? x.itemCode ?? '—',
  },
  { id: 'detail', header: 'Item or customer', cell: (x) => (x.workOrderCode ? x.itemCode : x.customerCode) ?? '—' },
  { id: 'opSeq', header: 'Operation', cell: (x) => (x.opSeq ? `Op ${x.opSeq}` : '—') },
  { id: 'reason', header: 'Why it was not planned', cell: (x) => x.reason, minWidth: 280 },
];

function ResultTable<T extends object>({
  title,
  note,
  label,
  columns,
  rows,
  getRowId,
}: {
  title: string;
  note?: string;
  label: string;
  columns: EoraColumn<T>[];
  rows: T[];
  getRowId: (r: T) => string;
}) {
  if (!rows.length) return null;
  return (
    <section aria-label={title} className="flex flex-col gap-2">
      <div>
        <h2 className="m-0 text-sm font-semibold">
          {title} <span className="font-normal text-ink-2">({rows.length})</span>
        </h2>
        {note ? <p className="m-0 text-[13px] text-ink-2">{note}</p> : null}
      </div>
      <DataTable
        label={label}
        columns={columns}
        rows={rows}
        getRowId={getRowId}
        rowLabel={getRowId}
        status="ready"
        sort={[]}
        onSortChange={() => undefined}
        empty={<EmptyState title={`No ${title.toLowerCase()}`} />}
      />
    </section>
  );
}

/** Generate SPK (doc 38 §12, D-139; D-140 form page): the day's draft SPKs from the Daily Recovery shortfall, with what it could not plan. */
function GenerateSpk() {
  const { me, plant, today, permissions } = usePlanContext();
  const router = useRouter();
  const client = useQueryClient();
  const [date, setDate] = React.useState(today);
  const [ask, setAsk] = React.useState(false);
  const [result, setResult] = React.useState<Generated | null>(null);
  const [problem, setProblem] = React.useState<string | null>(null);
  if (me.isPending) return <LoadingState title="Loading" />;
  const canGenerate = permissions.includes('production.spk.create') && permissions.includes('planning.wo.create') && permissions.includes('planning.wo.submit');
  if (!canGenerate) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState
          title="Generating SPKs is not available for your roles"
          description="It needs the planner role: planning SPKs and creating and submitting work orders at this plant."
        />
      </div>
    );
  }
  const run = async () => {
    setProblem(null);
    try {
      const res = (await call(() => api.POST('/production/spk/generate', { body: { plantId: plant, productionDate: date } }))) as unknown as {
        data: Generated;
      };
      setResult(res.data);
      void client.invalidateQueries({ queryKey: ['master'] });
    } catch (error) {
      setProblem(failureMessage(error));
    } finally {
      setAsk(false);
    }
  };
  const nothing =
    result && !result.spks.length && !result.workOrders.length && !result.overtime.length && !result.materialShort.length && !result.skipped.length;
  return (
    <FormPage title="Generate SPK" back={BACK} width="wide">
      <div className="flex flex-col gap-6">
        <form
          aria-label="Generate SPK"
          onSubmit={(e) => {
            e.preventDefault();
            setAsk(true);
          }}
          className="flex flex-col gap-4"
        >
          <FormGrid className="lg:grid-cols-3">
            <Field label="Production date" required>
              {(c) => <DatePicker {...c} value={date as IsoDate} min={today as IsoDate} label="Production date" onChange={(v) => v && setDate(v)} />}
            </Field>
          </FormGrid>
          {problem ? (
            <InlineAlert tone="danger" title="SPK not generated">
              {problem}
            </InlineAlert>
          ) : null}
          {nothing ? (
            <InlineAlert tone="info" title="Nothing to plan">
              Every need of {formatDay(result.productionDate)} is covered and every released work order is already on an SPK.
            </InlineAlert>
          ) : null}
          {result && !nothing ? (
            <div className="flex flex-col gap-6" aria-label="Generate result">
              <ResultTable
                title={`Draft SPKs for ${formatDay(result.productionDate)}`}
                note="Open each one to check it, then release it to production."
                label="Draft SPKs"
                columns={SPK_COLUMNS}
                rows={result.spks}
                getRowId={(x) => x.id}
              />
              <ResultTable
                title="Work orders created and released"
                label="Work orders created"
                columns={WO_COLUMNS}
                rows={result.workOrders}
                getRowId={(w) => w.id}
              />
              <ResultTable
                title="Proposed overtime"
                note="Hours that fit in no shift stay on the preferred machine's last shift."
                label="Proposed overtime"
                columns={OT_COLUMNS}
                rows={result.overtime}
                getRowId={(o) => `${o.machineCode}-${o.workOrderCode}-${o.opSeq}-${o.shiftCode ?? ''}`}
              />
              <ResultTable
                title="Material short"
                note="Work orders are made only as large as the material allows."
                label="Material short"
                columns={SHORT_COLUMNS}
                rows={result.materialShort}
                getRowId={(m) => `${m.itemCode}-${m.customerCode}`}
              />
              <ResultTable
                title="Not planned"
                label="Not planned"
                columns={SKIP_COLUMNS}
                rows={result.skipped.map((x, i) => ({ ...x, key: String(i) }))}
                getRowId={(x) => x.key}
              />
            </div>
          ) : null}
          <FormActions>
            <Button type="button" onClick={() => router.push(BASE.plan)}>
              {result ? 'Done' : 'Cancel'}
            </Button>
            <Button type="submit" variant="primary" disabled={!plant}>
              {result ? 'Generate again' : 'Generate SPK'}
            </Button>
          </FormActions>
        </form>
      </div>
      <ConfirmDialog
        open={ask}
        onOpenChange={setAsk}
        title={`Generate SPK for ${formatDay(date)}?`}
        description="Needed work orders are created and released in your name; each line's SPK stays a draft until you release it."
        confirmLabel="Generate"
        onConfirm={run}
      />
    </FormPage>
  );
}

function SpkPage({ id, mode }: { id: string; mode: Mode }) {
  const me = useMe();
  const router = useRouter();
  const pathname = usePathname();
  const client = useQueryClient();
  const permissions = me.data?.permissions ?? [];
  const may = (p: string) => permissions.includes(p);
  const detail = useQuery({
    queryKey: ['spk', id],
    queryFn: async ({ signal }) =>
      (await call(() => api.GET('/production/spk/{spk}', { params: { path: { spk: id } }, signal }))) as unknown as { data: SpkDetail },
    retry: false,
  });
  const s = detail.data?.data;
  const editable = mode === 'plan' && s?.status === 'DRAFT' && may('production.spk.create');
  const options = useQuery({
    queryKey: ['spk', id, 'options'],
    queryFn: async ({ signal }) =>
      (await call(() => api.GET('/production/spk/{spk}/options', { params: { path: { spk: id } }, signal }))) as unknown as { data: Options },
    enabled: editable,
  });
  const [ask, setAsk] = React.useState<'release' | 'cancel' | 'revise' | 'close' | null>(null);
  // unsaved line edits: releasing would send the saved plan, not the one on screen (Codex on #97)
  const [dirty, setDirty] = React.useState(false);
  const params = useSearchParams();
  const carried = params?.get('carried');
  const [notice, setNotice] = React.useState<string | null>(carried ? `Remaining carried over from ${carried}. Review the lines and release the SPK.` : null);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [downloading, setDownloading] = React.useState(false);

  if (me.isPending || detail.isPending) return <LoadingState title="Loading SPK" />;
  if (detail.isError || !s) {
    return (
      <div className="p-6 max-md:p-4">
        <ErrorState
          title="SPK not found"
          description={failureMessage(detail.error)}
          action={
            <Button size="sm" onClick={() => detail.refetch()}>
              Try again
            </Button>
          }
        />
      </div>
    );
  }
  const refresh = async () => {
    await client.invalidateQueries({ queryKey: ['spk', id] });
    await client.invalidateQueries({ queryKey: ['master', 'production.spk'] });
  };
  const act = async (action: 'release' | 'cancel' | 'close' | 'revise', reason?: string) => {
    setProblem(null);
    const res = (await call(() =>
      api.POST(`/production/spk/{spk}/actions/${action}` as '/production/spk/{spk}/actions/release', {
        params: { path: { spk: id } },
        headers: { 'If-Match': `"${s.version}"` },
        ...(reason ? { body: { reason } as never } : {}),
      }),
    )) as unknown as { data: SpkDetail };
    await refresh();
    return res.data;
  };
  const title = s.code ? `${s.code}${s.revision > 1 ? ` rev ${s.revision}` : ''}` : `Draft SPK${s.revision > 1 ? ` rev ${s.revision}` : ''}`;
  // the SPK LINE form as an Excel sheet to print (slice 4); same reader and scope as this page
  const download = async (kind: 'export' | 'pdf') => {
    setProblem(null);
    setDownloading(true);
    try {
      const res = await fetch(`/api/v1/production/spk/${id}/${kind}`, { credentials: 'include' });
      if (!res.ok) throw new Error(res.status === 404 ? 'This SPK is not available to you any more.' : `The download failed (${res.status}). Try again.`);
      const name = /filename="?([^";]+)"?/.exec(res.headers.get('Content-Disposition') ?? '')?.[1] ?? (kind === 'pdf' ? 'SPK.pdf' : 'SPK.xlsx');
      const url = URL.createObjectURL(await res.blob());
      const a = document.createElement('a');
      a.href = url;
      a.download = name;
      a.click();
      URL.revokeObjectURL(url);
    } catch (error) {
      setProblem(error instanceof Error ? error.message : 'The download failed. Try again.');
    } finally {
      setDownloading(false);
    }
  };
  const actions = (
    <div className="flex flex-wrap gap-2">
      <Button onClick={() => void download('pdf')} disabled={downloading || dirty} title={dirty ? 'Save the SPK before downloading it' : undefined}>
        <FileText aria-hidden="true" className="size-4" />
        {downloading ? 'Preparing…' : 'Download PDF'}
      </Button>
      <Button onClick={() => void download('export')} disabled={downloading || dirty} title={dirty ? 'Save the SPK before downloading it' : undefined}>
        <Download aria-hidden="true" className="size-4" />
        {downloading ? 'Preparing…' : 'Download Excel'}
      </Button>
      {mode === 'plan' && s.status === 'DRAFT' && may('production.spk.create') ? (
        <Button variant="danger-outline" onClick={() => setAsk('cancel')}>
          Cancel SPK
        </Button>
      ) : null}
      {mode === 'plan' && s.status === 'RELEASED' && may('production.spk.create') ? <Button onClick={() => setAsk('revise')}>Revise</Button> : null}
      {mode === 'plan' && s.status === 'RELEASED' && may('production.spk.close') ? <Button onClick={() => setAsk('close')}>Close SPK</Button> : null}
      {mode === 'plan' && s.status === 'CLOSED' && may('production.spk.create') && s.lines.some((l) => Number(l.progress.remainingQty) > 0) ? (
        <Button onClick={() => router.push(`${BASE.plan}?carry=${s.id}`)}>Carry over remaining</Button>
      ) : null}
      {/* the main action stays rightmost (D-154 U-8) */}
      {mode === 'plan' && s.status === 'DRAFT' && may('production.spk.release') ? (
        <Button
          variant="primary"
          onClick={() => setAsk('release')}
          disabled={!s.lines.length || dirty}
          title={dirty ? 'Save the SPK before releasing it' : undefined}
        >
          Release to production
        </Button>
      ) : null}
    </div>
  );
  return (
    <EnterprisePage title={title} description={`${s.workCenterCode} · ${s.workCenterName} · ${formatDay(s.productionDate)}`} actions={actions}>
      <div className="mb-4">
        <Button variant="ghost" size="sm" onClick={() => router.push(pathname ?? BASE[mode])}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          All SPKs
        </Button>
      </div>
      {notice ? <InlineAlert tone="success" title={notice} className="mb-4" /> : null}
      {dirty ? (
        <InlineAlert tone="info" title="Unsaved changes" className="mb-4">
          Save the SPK to release it; release sends the saved plan.
        </InlineAlert>
      ) : null}
      {problem ? (
        <InlineAlert tone="danger" title="Not done" className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      {s.status === 'SUPERSEDED' ? (
        <InlineAlert tone="warning" title="This SPK was replaced by a revision" className="mb-4">
          {s.revisions
            .filter((r) => r.revision > s.revision)
            .map((r) => (
              <Button key={r.id} variant="link" onClick={() => router.push(`${BASE[mode]}?spk=${r.id}`)}>
                Open revision {r.revision}
              </Button>
            ))}
        </InlineAlert>
      ) : null}
      <dl className="mb-6 grid grid-cols-2 gap-x-6 gap-y-3 text-[13.5px] md:grid-cols-4">
        <Fact label="Status" value={statusBadge(s.status)} />
        <Fact label="Line" value={`${s.workCenterCode} · ${s.workCenterName}`} />
        <Fact label="Production date" value={formatDay(s.productionDate)} />
        <Fact label="Hours per shift" value={s.hoursPerShift ? `${s.hoursPerShift} h` : 'Not configured'} />
        {s.reference ? <Fact label="Factory reference" value={s.reference} /> : null}
        {s.releasedAt ? <Fact label="Released" value={`${formatMoment(s.releasedAt)}${s.releasedByName ? ` by ${s.releasedByName}` : ''}`} /> : null}
        {s.revisionReason ? <Fact label="Why revised" value={s.revisionReason} /> : null}
        {s.closedAt ? (
          <Fact
            label="Closed"
            value={`${formatMoment(s.closedAt)}${s.closedAutomatically ? ' automatically, 24 h after the production day' : s.closedByName ? ` by ${s.closedByName}` : ''}`}
          />
        ) : null}
      </dl>
      <MachineLoadPanel load={s.machineLoad} />
      {editable ? (
        <LinesEditor
          key={`${s.id}-${s.version}`}
          spk={s}
          options={options.data?.data}
          loading={options.isPending}
          onSaved={async () => {
            await refresh();
            setNotice('SPK saved');
          }}
          onDirtyChange={setDirty}
        />
      ) : (
        <LinesTable spk={s} mode={mode} canStartRun={may('production.run.post')} />
      )}
      <ConfirmDialog
        open={ask === 'release'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Release ${title} to ${s.workCenterCode}?`}
        description="Production is told; later changes make a revision."
        confirmLabel="Release"
        onConfirm={async () => {
          const r = await act('release');
          setAsk(null);
          setNotice(`${r.code} released to production`);
        }}
      />
      <ConfirmDialog
        open={ask === 'cancel'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Cancel ${title}?`}
        description={s.previousId ? 'The released SPK it would replace stays in force.' : 'It is kept as cancelled and cannot be released.'}
        confirmLabel="Cancel SPK"
        tone="danger"
        onConfirm={async () => {
          await act('cancel');
          setAsk(null);
          setNotice('SPK cancelled');
        }}
      />
      <ConfirmDialog
        open={ask === 'revise'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Revise ${title}?`}
        description="A draft revision opens; the released SPK stays in force, and production is told only when you release the revision."
        confirmLabel="Draft revision"
        reason={{ label: 'Why it changes', minLength: 3 }}
        onConfirm={async (reason) => {
          const r = await act('revise', reason);
          setAsk(null);
          router.push(`${BASE.plan}?spk=${r.id}`);
        }}
      />
      <ConfirmDialog
        open={ask === 'close'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Close ${title}?`}
        description="It cannot be revised after closing; what remains can be carried over to a later day."
        confirmLabel="Close SPK"
        onConfirm={async () => {
          await act('close');
          setAsk(null);
          setNotice('SPK closed');
        }}
      />
    </EnterprisePage>
  );
}

function Fact({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div>
      <dt className="text-ink-2">{label}</dt>
      <dd className="m-0 font-medium text-ink">{value}</dd>
    </div>
  );
}

/** Hours planned per machine against the line's hours per shift (doc 38 §3): over capacity warns, never blocks. */
function MachineLoadPanel({ load }: { load: MachineLoad[] }) {
  if (!load.length) return null;
  return (
    <Card className="mb-6">
      <CardHeader>
        <CardTitle>Machine load</CardTitle>
      </CardHeader>
      <CardContent>
        <ul className="m-0 flex list-none flex-col gap-3 p-0" aria-label="Machine load">
          {load.map((m) => {
            const capacity = m.capacityHours ? Number(m.capacityHours) : null;
            const pct = capacity ? Math.min(100, (Number(m.hours) / capacity) * 100) : 0;
            // the day's balance keeps its own sign; an over-full shift is named on its own, so spare hours of another shift never read as excess
            const overShifts = m.shifts.filter((x) => x.overloaded && x.balanceHours);
            const dayBalance = m.balanceHours === null ? null : Number(m.balanceHours);
            return (
              <li key={m.machineId} className="grid grid-cols-[160px_1fr_auto] items-center gap-3 text-[13px] max-md:grid-cols-1">
                <span className="font-medium">
                  {m.machineCode} <span className="text-ink-2">· {m.machineName}</span>
                </span>
                <span className="h-2.5 overflow-hidden rounded-full bg-line" aria-hidden="true">
                  <span className={`block h-full ${m.overloaded ? 'bg-stat-err' : 'bg-accent'}`} style={{ width: `${capacity ? pct : 0}%` }} />
                </span>
                <span className={`tabular-nums ${m.overloaded ? 'font-semibold text-stat-err-fg' : 'text-ink'}`}>
                  {m.hours} h{capacity ? ` of ${m.capacityHours} h` : ''}
                  {dayBalance !== null
                    ? dayBalance < 0
                      ? ` · ${String(Math.abs(dayBalance))} h over`
                      : ` · ${m.balanceHours} h left`
                    : ' · hours per shift not configured'}
                  {dayBalance !== null && dayBalance >= 0 && overShifts.length
                    ? ` · ${overShifts.map((x) => `${x.shiftCode ?? 'No shift'} ${String(Math.abs(Number(x.balanceHours)))} h over`).join(', ')}`
                    : ''}
                  {m.notCalculableLines ? ` · ${m.notCalculableLines} line${m.notCalculableLines === 1 ? '' : 's'} without SPH` : ''}
                </span>
                {m.shifts.length > 1 || m.shifts.some((x) => x.shiftCode) ? (
                  <ul
                    className="col-span-3 m-0 flex list-none flex-wrap gap-x-4 gap-y-1 p-0 text-xs max-md:col-span-1"
                    aria-label={`${m.machineCode} per shift`}
                  >
                    {m.shifts.map((x) => (
                      <li key={x.shiftId ?? 'none'} className={x.overloaded ? 'font-semibold text-stat-err-fg' : 'text-ink-2'}>
                        {x.shiftCode ?? 'No shift'}: {x.hours} h{x.capacityHours ? ` of ${x.capacityHours} h` : ''}
                        {x.overloaded && x.balanceHours ? ` · ${String(Math.abs(Number(x.balanceHours)))} h over` : ''}
                      </li>
                    ))}
                  </ul>
                ) : null}
              </li>
            );
          })}
        </ul>
      </CardContent>
    </Card>
  );
}

/**
 * A value per part: a line that makes two (RH and LH) shows them one below the other at the same size, in the same order in
 * every column, as the printed SPK does (D-164 R-8). A line that makes one part shows its value alone.
 */
function PerPart({ line, first, second }: { line: SpkLine; first: React.ReactNode; second: React.ReactNode }) {
  if (!line.pairedItemCode) return first;
  return (
    <span className="flex min-w-0 flex-col">
      <span className="block truncate py-1 max-md:whitespace-normal">{first}</span>
      <span className="block truncate border-t border-line py-1 max-md:whitespace-normal">{second}</span>
    </span>
  );
}

/** Says which part a stacked value is of: sighted readers see it by its row, screen readers hear the code. */
function PartName({ code }: { code: string | null | undefined }) {
  return code ? <span className="sr-only">{code}: </span> : null;
}

const PART_COLUMNS: EoraColumn<SpkLine>[] = [
  {
    id: 'itemName',
    header: 'Part name',
    textCol: true,
    cell: (l) => <PerPart line={l} first={l.itemName} second={l.pairedItemName} />,
    title: (l) => (l.pairedItemName ? `${l.itemName} + ${l.pairedItemName}` : l.itemName),
  },
  { id: 'itemCode', header: 'Part no.', cell: (l) => <PerPart line={l} first={l.itemCode} second={l.pairedItemCode} /> },
];

/** The planned quantity is of each part: one stroke makes both. */
const PLANNED_COLUMN: EoraColumn<SpkLine> = {
  id: 'plannedQty',
  header: 'Planned',
  numeric: true,
  critical: true,
  cell: (l) => {
    const planned = <Quantity value={l.plannedQty} uom={l.uomCode} />;
    return (
      <PerPart
        line={l}
        first={
          <>
            <PartName code={l.pairedItemCode ? l.itemCode : null} />
            {planned}
          </>
        }
        second={
          <>
            <PartName code={l.pairedItemCode} />
            {planned}
          </>
        }
      />
    );
  },
};

/** Good and NG of one part. NG = rework + reject. */
const results = (l: SpkLine, good: string, ng: number) => `Good ${formatNumber(good, l.uomCode)} · NG ${formatNumber(ng, l.uomCode)}`;

/** Scrap is weighed for the whole line, so it never counts as pieces of a part. */
const scrapText = (l: SpkLine) => (Number(l.progress.scrapKg) ? `scrap ${formatNumber(l.progress.scrapKg, 'KG')} kg` : undefined);

/** What was made, per part, each with its good and NG; for a line that makes one part the results are its secondary text. */
function Made({ line: l }: { line: SpkLine }) {
  const p = l.progress;
  if (!l.pairedItemCode) return <Quantity value={p.doneQty} uom={l.uomCode} />;
  const scrap = scrapText(l);
  const part = (code: string, good: string, ng: number, ofLine?: string) => (
    <>
      <PartName code={code} />
      <Quantity value={Number(good) + ng} uom={l.uomCode} />
      <span data-sub className="ml-1.5 text-xs text-ink-2">
        {p.runs ? [results(l, good, ng), ofLine].filter(Boolean).join(' · ') : 'No run yet'}
      </span>
    </>
  );
  return (
    <PerPart
      line={l}
      // scrap is of the line, so it says so beside the first part
      first={part(l.itemCode, p.goodQty, Number(p.ngReworkQty) + Number(p.ngRejectQty), scrap && `both parts: ${scrap}`)}
      second={part(l.pairedItemCode, p.pairedGoodQty ?? '0', Number(p.pairedNgReworkQty ?? 0) + Number(p.pairedNgRejectQty ?? 0))}
    />
  );
}

/** Beside the made quantity of a line that makes one part; a line that makes two says it per part. */
function madeSub(l: SpkLine): string | undefined {
  const p = l.progress;
  if (p.counted === false) return `reported at ${p.reportedBy?.processName ?? 'the next process'}`;
  if (l.pairedItemCode) return undefined;
  if (!p.runs) return 'No run yet';
  return [results(l, p.goodQty, Number(p.ngReworkQty) + Number(p.ngRejectQty)), scrapText(l)].filter(Boolean).join(' · ');
}

/** One stroke makes both parts, so what is left follows the part with more pieces, not the one beside it. */
const remainingSub = (l: SpkLine) => (l.pairedItemCode ? 'follows the part with more pieces' : undefined);

const LINE_COLUMNS: EoraColumn<SpkLine>[] = [
  { id: 'priority', header: 'Priority', numeric: true, cell: (l) => String(l.priority), minWidth: 72 },
  {
    id: 'workOrderCode',
    header: 'Work order',
    lead: true,
    cell: (l) => <span className="font-mono">{l.workOrderCode}</span>,
    sub: (l) => (l.carriedFromSpk ? `carried over from ${l.carriedFromSpk}` : undefined),
  },
  ...PART_COLUMNS,
  { id: 'processName', header: 'Process', cell: (l) => l.processName, sub: (l) => `Op ${l.opSeq} · ${l.opCount} operations in the routing` },
  { id: 'machineCode', header: 'Machine', cell: (l) => l.machineCode },
  { id: 'machineName', header: 'Machine name', textCol: true, cell: (l) => l.machineName, title: (l) => l.machineName ?? undefined },
  { id: 'shiftCode', header: 'Shift', cell: (l) => l.shiftCode ?? '—' },
  PLANNED_COLUMN,
  {
    id: 'doneQty',
    header: 'Made',
    numeric: true,
    critical: true,
    cell: (l) => <Made line={l} />,
    sub: madeSub,
  },
  {
    id: 'remainingQty',
    header: 'Remaining',
    numeric: true,
    critical: true,
    cell: (l) => (Number(l.progress.remainingQty) > 0 ? <Quantity value={l.progress.remainingQty} uom={l.uomCode} /> : <Badge tone="success">Done</Badge>),
    sub: remainingSub,
  },
  { id: 'sph', header: 'SPH', numeric: true, cell: (l) => l.sph ?? 'Not calculable' },
  {
    id: 'hours',
    header: 'Hours',
    numeric: true,
    cell: (l) => (l.hours ? `${l.hours} h` : 'Not calculable'),
    sub: (l) => `Setup ${l.setupMinutes} min · QC ${l.qcSampleMinutes} min`,
  },
  // the planner's instruction for this line: production reads it on the released SPK
  { id: 'note', header: 'Note', cell: (l) => l.note ?? '—', minWidth: 160 },
];

/**
 * The SPK's lines with plan vs actual. On a released SPK, production starts a run from a line (or goes back to the run
 * already open on it): the run takes the line's work order, line and machine, and its postings count on the line.
 */
function LinesTable({ spk, mode, canStartRun }: { spk: SpkDetail; mode: Mode; canStartRun: boolean }) {
  const router = useRouter();
  const client = useQueryClient();
  const [starting, setStarting] = React.useState<string | null>(null);
  const [problem, setProblem] = React.useState<string | null>(null);
  const startRun = async (line: SpkLine) => {
    setStarting(line.id);
    setProblem(null);
    try {
      const res = (await call(() => api.POST('/production/runs', { body: { spkLineId: line.id } }))) as unknown as { data: { id: string } };
      router.push(`/production/runs?run=${res.data.id}`);
    } catch (error) {
      setProblem(failureMessage(error));
      // someone else may have started it: the row then offers that run (D-172)
      await client.invalidateQueries({ queryKey: ['spk', spk.id] });
      setStarting(null);
    }
  };
  const runColumn: EoraColumn<SpkLine> = {
    id: 'run',
    header: 'Run',
    minWidth: 150,
    cell: (l) =>
      l.progress.counted === false ? (
        <span className="text-[13px] text-ink-2">Start at {l.progress.reportedBy?.processName ?? 'the next process'}</span>
      ) : l.progress.openRunId ? (
        <Button size="sm" onClick={() => router.push(`/production/runs?run=${l.progress.openRunId}`)}>
          Open {l.progress.openRunCode}
        </Button>
      ) : (
        <Button
          size="sm"
          variant="primary"
          disabled={starting !== null}
          aria-label={`Start run for ${l.workOrderCode} on ${l.machineCode}`}
          onClick={() => void startRun(l)}
        >
          {starting === l.id ? 'Starting…' : 'Start run'}
        </Button>
      ),
  };
  const columns = mode === 'production' && spk.status === 'RELEASED' && canStartRun ? [LINE_COLUMNS[0]!, runColumn, ...LINE_COLUMNS.slice(1)] : LINE_COLUMNS;
  return (
    <Card>
      <CardHeader>
        <CardTitle>Lines ({spk.lines.length})</CardTitle>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        {problem ? (
          <InlineAlert tone="danger" title="Run not started">
            {problem}
          </InlineAlert>
        ) : null}
        <DataTable
          label={`Lines of ${spk.code ?? 'the draft SPK'}`}
          columns={columns}
          rows={spk.lines}
          getRowId={(l) => l.id}
          rowLabel={(l) => `${l.workOrderCode} ${l.processName} ${l.machineCode}`}
          status="ready"
          sort={[]}
          onSortChange={() => undefined}
          empty={<EmptyState title="No work planned on this line yet" />}
        />
      </CardContent>
    </Card>
  );
}

function LinesEditor({
  spk,
  options,
  loading,
  onSaved,
  onDirtyChange,
}: {
  spk: SpkDetail;
  options?: Options;
  loading: boolean;
  onSaved: () => Promise<void>;
  onDirtyChange: (dirty: boolean) => void;
}) {
  const blank = (): Draft => ({
    key: crypto.randomUUID(),
    started: false,
    doneQty: '0',
    operation: '',
    machineId: '',
    shiftId: '',
    plannedQty: '',
    priority: '1',
    setupMinutes: '',
    qcSampleMinutes: '5',
    note: '',
  });
  const [rows, setRows] = React.useState<Draft[]>(() =>
    spk.lines.length
      ? spk.lines.map((l) => ({
          key: l.id,
          lineKey: l.lineKey,
          started: l.progress.started,
          doneQty: l.progress.doneQty,
          operation: opKey(l.workOrderId, l.routingOperationId),
          machineId: l.machineId,
          shiftId: l.shiftId ?? '',
          plannedQty: l.plannedQty,
          priority: String(l.priority),
          setupMinutes: l.setupMinutes,
          qcSampleMinutes: l.qcSampleMinutes,
          note: l.note ?? '',
        }))
      : [blank()],
  );
  const [busy, setBusy] = React.useState(false);
  const [problem, setProblem] = React.useState<string | null>(null);
  const operations = options?.operations ?? [];
  const opOptions = operations.map((o) => ({
    value: opKey(o.workOrderId, o.operationId),
    label: `${o.workOrderCode} · ${o.itemCode}${o.pairedItemCode ? ` + ${o.pairedItemCode}` : ''} · ${o.processName} (op ${o.opSeq})`,
    description: `${o.itemName} · due ${formatDay(o.dueDate)} · ${o.sph ? `${o.sph} pcs/h` : 'no SPH'}`,
  }));
  const machineOptions = (options?.machines ?? []).map((m) => ({ value: m.id, label: `${m.code} · ${m.name}` }));
  const shiftOptions = (options?.shifts ?? []).map((s) => ({ value: s.id, label: `${s.code} · ${s.name}` }));
  /** What the process of an operation still has to make, less what the other lines on this screen plan of it; empty when nothing is left. */
  const openFor = (o: Operation, line: number) => {
    const others = rows.reduce((n, x, j) => (j !== line && x.operation === opKey(o.workOrderId, o.operationId) ? n + (Number(x.plannedQty) || 0) : n), 0);
    const left = Number(o.openQty ?? 0) - others;
    return left > 0 ? String(Number(left.toFixed(6))) : '';
  };
  const edit = (change: (all: Draft[]) => Draft[]) => {
    onDirtyChange(true);
    setRows(change);
  };
  const set = (i: number, patch: Partial<Draft>) => edit((all) => all.map((r, j) => (j === i ? { ...r, ...patch } : r)));
  const save = async () => {
    setBusy(true);
    setProblem(null);
    try {
      await call(() =>
        api.PUT('/production/spk/{spk}', {
          params: { path: { spk: spk.id } },
          headers: { 'If-Match': `"${spk.version}"` },
          body: {
            reference: spk.reference,
            note: spk.note,
            lines: rows
              .filter((r) => r.operation)
              .map((r) => {
                const [workOrderId, routingOperationId] = r.operation.split('|') as [string, string];
                return {
                  lineKey: r.lineKey ?? null,
                  workOrderId,
                  routingOperationId,
                  machineId: r.machineId,
                  shiftId: r.shiftId || null,
                  plannedQty: r.plannedQty,
                  priority: Number(r.priority) || 1,
                  setupMinutes: r.setupMinutes === '' ? null : Number(r.setupMinutes),
                  qcSampleMinutes: r.qcSampleMinutes === '' ? null : Number(r.qcSampleMinutes),
                  note: r.note || null,
                };
              }),
          } as never,
        }),
      );
      onDirtyChange(false);
      await onSaved();
    } catch (error) {
      setProblem(failureMessage(error));
    } finally {
      setBusy(false);
    }
  };
  return (
    <Card>
      <CardHeader>
        <CardTitle>Lines</CardTitle>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        {!loading && !operations.length ? (
          <InlineAlert tone="info" title="No released work order runs on this line">
            Release a work order whose routing has an operation on {spk.workCenterCode} first.
          </InlineAlert>
        ) : null}
        {/* no edits while a save and its refresh run: the request carries the rows as they were, and the refresh replaces them */}
        <fieldset disabled={busy} aria-busy={busy} className="m-0 flex min-w-0 flex-col gap-4 border-0 p-0">
          <ol className="m-0 flex list-none flex-col gap-4 p-0" aria-label="SPK lines">
            {rows.map((r, i) => {
              const op = operations.find((o) => opKey(o.workOrderId, o.operationId) === r.operation);
              return (
                <li key={r.key} className="rounded-lg border border-line p-4">
                  <fieldset className="m-0 grid grid-cols-6 gap-3 border-0 p-0 max-lg:grid-cols-2 max-sm:grid-cols-1">
                    <legend className="mb-2 text-[13px] font-semibold">Line {i + 1}</legend>
                    <div className="col-span-3 max-lg:col-span-2 max-sm:col-span-1">
                      <Field label="Work order operation" required>
                        {(c) => (
                          <Select
                            {...c}
                            disabled={r.started}
                            value={r.operation}
                            onValueChange={(v) => {
                              const o = operations.find((x) => opKey(x.workOrderId, x.operationId) === v);
                              // a quantity the planner typed stays; one proposed for the operation before follows the new one
                              const untouched = r.plannedQty === '' || r.proposed;
                              set(i, {
                                operation: v,
                                setupMinutes: r.setupMinutes === '' && o ? o.setupMinutes : r.setupMinutes,
                                ...(untouched && o ? { plannedQty: openFor(o, i), proposed: true } : {}),
                              });
                            }}
                            options={opOptions}
                            placeholder={loading ? 'Loading…' : 'Choose a work order operation'}
                          />
                        )}
                      </Field>
                    </div>
                    <Field label="Machine" required>
                      {(c) => (
                        <Select
                          {...c}
                          disabled={r.started}
                          value={r.machineId}
                          onValueChange={(v) => set(i, { machineId: v })}
                          options={machineOptions}
                          placeholder="Choose"
                        />
                      )}
                    </Field>
                    <Field label="Shift">
                      {(c) => (
                        <Select
                          {...c}
                          value={r.shiftId}
                          onValueChange={(v) => set(i, { shiftId: v })}
                          options={shiftOptions}
                          emptyLabel="Any shift"
                          placeholder="Any shift"
                        />
                      )}
                    </Field>
                    <Field
                      label={`Planned qty${op ? ` (${op.uomCode})` : ''}`}
                      required
                      hint={
                        op?.plannedQty
                          ? op.reportedBy
                            ? `Counted at ${op.reportedBy.processName}.`
                            : `${formatQty(op.openQty ?? op.plannedQty, op.uomCode)} of ${formatQty(op.plannedQty, op.uomCode)} not planned yet.`
                          : undefined
                      }
                    >
                      {(c) => (
                        <Input {...c} inputMode="decimal" value={r.plannedQty} onChange={(e) => set(i, { plannedQty: e.target.value, proposed: false })} />
                      )}
                    </Field>
                    <Field label="Priority">
                      {(c) => <Input {...c} inputMode="numeric" value={r.priority} onChange={(e) => set(i, { priority: e.target.value })} />}
                    </Field>
                    <Field label="Setup (min)" hint="From the routing.">
                      {(c) => (
                        <Input
                          {...c}
                          inputMode="decimal"
                          disabled={r.started}
                          value={r.setupMinutes}
                          onChange={(e) => set(i, { setupMinutes: e.target.value })}
                        />
                      )}
                    </Field>
                    <Field label="QC sample (min)">
                      {(c) => (
                        <Input
                          {...c}
                          inputMode="decimal"
                          disabled={r.started}
                          value={r.qcSampleMinutes}
                          onChange={(e) => set(i, { qcSampleMinutes: e.target.value })}
                        />
                      )}
                    </Field>
                    <div className="col-span-2 max-sm:col-span-1">
                      <Field label="Note">{(c) => <Input {...c} value={r.note} maxLength={300} onChange={(e) => set(i, { note: e.target.value })} />}</Field>
                    </div>
                    <div className="flex items-end">
                      <IconButton
                        aria-label={`Remove line ${i + 1}`}
                        disabled={r.started}
                        title={r.started ? 'Production started this line: it stays on the SPK' : undefined}
                        onClick={() => edit((all) => all.filter((_, j) => j !== i))}
                      >
                        <Trash2 aria-hidden="true" />
                      </IconButton>
                    </div>
                  </fieldset>
                  {r.started ? (
                    <p className="m-0 mt-2 text-xs text-ink-2">
                      Production started this line and made {formatNumber(r.doneQty, op?.uomCode ?? 'PCS')} {op?.uomCode ?? 'PCS'}: its work order, operation,
                      machine, setup and QC sample stay, and it plans at least that many.
                    </p>
                  ) : null}
                  {op ? (
                    <p className="m-0 mt-2 text-xs text-ink-2">
                      {op.itemName} · WO {op.qty} {op.uomCode} due {formatDay(op.dueDate)} · {op.sph ? `${op.sph} pcs/h` : 'no SPH: hours not calculable'}
                    </p>
                  ) : null}
                </li>
              );
            })}
          </ol>
          {problem ? (
            <InlineAlert tone="danger" title="SPK not saved">
              {problem}
            </InlineAlert>
          ) : null}
          <div className="flex flex-wrap gap-2">
            <Button onClick={() => edit((all) => [...all, blank()])}>
              <Plus aria-hidden="true" className="size-4" />
              Add line
            </Button>
            <Button variant="primary" onClick={save} disabled={busy}>
              {busy ? 'Saving…' : 'Save SPK'}
            </Button>
          </div>
        </fieldset>
        <p className="m-0 text-xs text-ink-2">Save to see the hours and the machine load. Hours = planned qty ÷ SPH + setup + QC sample.</p>
      </CardContent>
    </Card>
  );
}

/** The ISO day after `day` (calendar arithmetic in UTC, no time zone shift). */
const nextDay = (day: string) => {
  const d = new Date(`${day}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + 1);
  return d.toISOString().slice(0, 10);
};

const CARRY_COLUMNS: EoraColumn<SpkLine>[] = [
  {
    id: 'workOrderCode',
    header: 'Work order',
    lead: true,
    cell: (l) => <span className="font-mono">{l.workOrderCode}</span>,
  },
  ...PART_COLUMNS,
  { id: 'machineCode', header: 'Machine', cell: (l) => l.machineCode, sub: (l) => `Op ${l.opSeq} · ${l.processName}` },
  { ...PLANNED_COLUMN, critical: false },
  { id: 'doneQty', header: 'Made', numeric: true, cell: (l) => <Made line={l} /> },
  {
    id: 'remainingQty',
    header: 'Carried over',
    numeric: true,
    critical: true,
    cell: (l) => <Quantity value={l.progress.remainingQty} uom={l.uomCode} />,
    sub: remainingSub,
  },
];

/**
 * Carry over (D-140 form page, doc 38 §3 step 6): the remaining quantity of a closed SPK's lines onto the same line's
 * draft SPK of a later day. The planner reviews and releases that draft; nothing moves to production by itself.
 */
type CarrySkipped = { lineNo: number; workOrderCode: string; remainingQty: string; uomCode: string; reason: string };

function CarryOverSpk({ id }: { id: string }) {
  const { me, today, permissions } = usePlanContext();
  const router = useRouter();
  const detail = useQuery({
    queryKey: ['spk', id],
    queryFn: async ({ signal }) =>
      (await call(() => api.GET('/production/spk/{spk}', { params: { path: { spk: id } }, signal }))) as unknown as { data: SpkDetail },
    retry: false,
  });
  const s = detail.data?.data;
  const earliest = s ? (nextDay(s.productionDate) > today ? nextDay(s.productionDate) : today) : today;
  const [date, setDate] = React.useState<string | null>(null);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);
  // lines the server could not carry: shown before leaving, so the planner never releases the draft unaware (Codex on #114)
  const [done, setDone] = React.useState<{ targetId: string; carried: number; day: string; skipped: CarrySkipped[] } | null>(null);
  const back = { label: 'Back to the SPK', href: `${BASE.plan}?spk=${id}` };

  if (me.isPending || detail.isPending) return <LoadingState title="Loading SPK" />;
  if (!permissions.includes('production.spk.create')) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title="Carrying over an SPK is not available for your roles" description="Ask a tenant administrator for the planner role." />
      </div>
    );
  }
  if (detail.isError || !s) {
    return (
      <div className="p-6 max-md:p-4">
        <ErrorState title="SPK not found" description={failureMessage(detail.error)} />
      </div>
    );
  }
  const left = s.lines.filter((l) => Number(l.progress.remainingQty) > 0);
  const day = date ?? earliest;
  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setProblem(null);
    try {
      const res = (await call(() =>
        api.POST('/production/spk/{spk}/actions/carry-over', {
          params: { path: { spk: id } },
          headers: { 'If-Match': `"${s.version}"` },
          body: { productionDate: day },
        }),
      )) as unknown as { data: SpkRow; meta?: { carried: number; skipped: CarrySkipped[] } };
      const target = `${BASE.plan}?spk=${res.data.id}&carried=${encodeURIComponent(s.code ?? '')}`;
      if (res.meta?.skipped.length) {
        setDone({ targetId: target, carried: res.meta.carried, day, skipped: res.meta.skipped });
        setBusy(false);
        return;
      }
      router.replace(target);
    } catch (error) {
      setProblem(failureMessage(error));
      setBusy(false);
    }
  };
  if (done) {
    return (
      <FormPage title={`Carry over ${s.code ?? 'SPK'}`} back={back}>
        <div className="flex flex-col gap-4">
          <InlineAlert tone="success" title={`${done.carried} line${done.carried === 1 ? '' : 's'} carried over to the draft SPK of ${formatDay(done.day)}`} />
          <InlineAlert tone="warning" title={`${done.skipped.length} line${done.skipped.length === 1 ? ' was' : 's were'} not carried over`}>
            <ul className="m-0 mt-1 flex list-disc flex-col gap-1 pl-5" aria-label="Lines not carried over">
              {done.skipped.map((k) => (
                <li key={k.lineNo}>
                  Line {k.lineNo} · {k.workOrderCode} · {formatNumber(k.remainingQty, k.uomCode)} {k.uomCode} left: {k.reason}
                </li>
              ))}
            </ul>
          </InlineAlert>
          <FormActions>
            <Button type="button" onClick={() => router.push(back.href)}>
              Back to the SPK
            </Button>
            <Button type="button" variant="primary" onClick={() => router.replace(done.targetId)}>
              Open the draft SPK
            </Button>
          </FormActions>
        </div>
      </FormPage>
    );
  }
  return (
    <FormPage title={`Carry over ${s.code ?? 'SPK'}`} back={back}>
      <form onSubmit={submit} aria-label="Carry over remaining" className="flex flex-col gap-4">
        {s.status !== 'CLOSED' ? (
          <InlineAlert tone="info" title="Close the SPK first">
            Only a closed SPK carries over: what is left is known once the day&apos;s plan is closed.
          </InlineAlert>
        ) : null}
        {problem ? (
          <InlineAlert tone="danger" title="Nothing carried over">
            {problem}
          </InlineAlert>
        ) : null}
        <FormGrid>
          <Field label="Production date" required hint="The draft SPK of this line on that day gets the lines; one is created when the day has none.">
            {(c) => <DatePicker {...c} value={day as IsoDate} min={earliest as IsoDate} label="Production date" onChange={(v) => v && setDate(v)} />}
          </Field>
        </FormGrid>
        <DataTable
          label="Lines to carry over"
          columns={CARRY_COLUMNS}
          rows={left}
          getRowId={(l) => l.id}
          rowLabel={(l) => `${l.workOrderCode} ${l.machineCode}`}
          status="ready"
          sort={[]}
          onSortChange={() => undefined}
          empty={<EmptyState title="Nothing left — every line made its plan" />}
        />
        <p className="m-0 text-xs text-ink-2">
          Remaining = planned − (good + NG) posted on the line; for RH and LH made together it follows the part with more pieces. A line whose work order no
          longer runs, or that was carried over before, stays behind.
        </p>
        <FormActions>
          <Button type="button" onClick={() => router.push(back.href)}>
            Cancel
          </Button>
          <Button type="submit" variant="primary" disabled={busy || !left.length || s.status !== 'CLOSED'}>
            {busy ? 'Carrying over…' : 'Carry over'}
          </Button>
        </FormActions>
      </form>
    </FormPage>
  );
}
