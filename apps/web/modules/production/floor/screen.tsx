'use client';

import * as React from 'react';
import Link from 'next/link';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Play } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { api, call, failureMessage, useMe } from '@eora/features/auth';
import { useMediaQuery } from '@eora/features/data';
import { ConfirmDialog, DataTable, EnterprisePage, type EoraColumn } from '@eora/features/patterns';
import {
  Badge,
  Button,
  buttonVariants,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  DatePicker,
  EmptyState,
  ErrorState,
  Field,
  InlineAlert,
  LoadingState,
  PermissionDeniedState,
  Select,
  type IsoDate,
  useText,
} from '@eora/ui';
import { formatDay, formatQty } from '@/components/format';
import { Quantity } from '@/components/quantity';
import { IssueForm, type WorkOrder } from '@/modules/materials/flow';
import type { ProposedOwner } from '@/modules/materials/propose';
import { productionText, type ProductionTexts } from '../text';
import { OpenDifferences } from '../count-differences';
import { Leftover } from './leftover';
import { ResultForm, useRun } from './result-form';

/*
 * A21 PR-5 (D-171, doc 57 §6): Production → Production. The released SPK lines of a day; on a line, one page to take the
 * material, start the run and enter the result. Each step is the transaction of the older screens, with their checks.
 */

const BASE = '/production/floor';

type Material = {
  itemId: string;
  itemCode: string;
  itemName: string;
  requiredQty: string;
  uomCode: string;
  issuedQty: string;
  atLineQty: string;
  baseUomCode: string;
  /** Pieces of the process before, to fetch from a rack. */
  leftover?: boolean;
  /** Good pieces need it (D-175); false beside a customer's material when that customer has none of this one here. */
  neededForResult?: boolean;
};
export type FloorLine = {
  id: string;
  spkCode: string;
  spkStatus: string;
  productionDate: string;
  workCenterId: string;
  workCenterCode: string;
  workCenterName: string;
  machineCode: string;
  machineName: string;
  shiftCode: string | null;
  processName: string;
  priority: number;
  note: string | null;
  workOrderId: string;
  workOrderCode: string;
  workOrderStatus: string;
  itemCode: string;
  itemName: string;
  partNo: string | null;
  pairedItemCode: string | null;
  pairedItemName: string | null;
  uomCode: string;
  plannedQty: string;
  progress: {
    doneQty: string;
    remainingQty: string;
    openRunId: string | null;
    openRunCode: string | null;
    /** false: a process without a result of its own (D-173); `reportedBy` counts its pieces. */
    counted?: boolean;
    reportedBy?: { opSeq: number; processName: string } | null;
  };
  /** The work order has several processes: `materials` are those of this one only. */
  ownMaterials?: boolean;
  /** What this process works on: the pieces of the one before it, at this line. */
  before?: { processName: string; itemId: string; itemCode: string; itemName: string; atLineQty: string } | null;
  /** Whose material may be proposed: of what is at the line, or the customer that must supply it; null leaves it open. */
  materialOwner: ProposedOwner;
  materials: Material[];
};
type Floor = { plantToday: string; date: string; lines: FloorLine[] };

const partOf = (l: FloorLine) => (l.pairedItemName ? `${l.itemName} + ${l.pairedItemName}` : l.itemName);
/** A work order has a line for each of its operations, often on the same machine: only the process (and the shift, when it is split) tells them apart. */
const lineName = (l: FloorLine) => [partOf(l), l.machineCode, l.processName, l.shiftCode].filter(Boolean).join(' ');
const hasMaterial = (l: FloorLine) => l.materials.some((m) => Number(m.atLineQty) > 0);
/** A process of several makes no good piece without each of its materials (D-175); its leftovers come as `before`. */
const missingHere = (l: FloorLine) => (l.ownMaterials ? l.materials.filter((m) => !m.leftover && m.neededForResult !== false && Number(m.atLineQty) <= 0) : []);

type Step = 'closed' | 'cancelled' | 'material' | 'waiting' | 'along' | 'ready' | 'running' | 'done';
const toFetch = (l: FloorLine) => l.materials.some((m) => m.leftover && Number(m.requiredQty) > Number(m.issuedQty));
const stepOf = (l: FloorLine): Step => {
  if (l.progress.openRunId) return 'running';
  // nothing is issued to it or run for it any more, whatever was left to make
  if (l.workOrderStatus === 'CLOSED') return 'closed';
  if (l.workOrderStatus === 'CANCELLED') return 'cancelled';
  if (Number(l.progress.remainingQty) <= 0) return 'done';
  if (l.progress.counted === false) return 'along';
  // without pieces of the process before there is nothing to work on, whatever else lies at the line
  if (l.before && Number(l.before.atLineQty) <= 0) return toFetch(l) ? 'material' : 'waiting';
  if (missingHere(l).length > 0) return 'material';
  return l.before || hasMaterial(l) || l.materials.length === 0 ? 'ready' : 'material';
};
const TONE = {
  closed: 'neutral',
  cancelled: 'neutral',
  material: 'warning',
  waiting: 'neutral',
  along: 'neutral',
  ready: 'info',
  running: 'info',
  done: 'success',
} as const;
const stepName = (tx: ProductionTexts, l: FloorLine): string => {
  const step = stepOf(l);
  if (step === 'waiting') return tx.floor.waitingFor(l.before!.processName);
  if (step === 'along') return tx.floor.reportedAt(l.progress.reportedBy?.processName ?? '');
  return tx.floor.steps[step];
};

export function ProductionFloorScreen() {
  const tx = useText(productionText);
  const params = useSearchParams();
  const router = useRouter();
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('production.run.view');
  const plant = me.data?.activePlantId || me.data?.plants[0]?.id || '';
  const asked = params?.get('date') ?? '';
  const date = /^\d{4}-\d{2}-\d{2}$/.test(asked) ? asked : '';
  const lineId = params?.get('line') ?? '';
  const wc = params?.get('wc') ?? '';
  const floor = useQuery({
    queryKey: ['master', 'production.floor', plant, date],
    queryFn: async () =>
      (
        (await call(() => api.GET('/production/floor', { params: { query: { plantId: plant, ...(date ? { date } : {}) } } }))) as unknown as {
          data: Floor;
        }
      ).data,
    enabled: canView && !!plant,
  });
  const [notice, setNotice] = React.useState<string | null>(null);
  const said = React.useRef<HTMLDivElement>(null);
  const tell = (message: string) => {
    setNotice(message);
    // the message stands at the top; on a phone the step that caused it is far below
    requestAnimationFrame(() => said.current?.scrollIntoView({ block: 'nearest' }));
  };
  // the form that caused it may be gone after the refetch: go on at the message, not at the top of the page
  React.useEffect(() => {
    if (!notice) return;
    const timer = setInterval(() => {
      const at = document.activeElement;
      if (!at || at === document.body) said.current?.focus();
    }, 300);
    const end = setTimeout(() => clearInterval(timer), 3000);
    return () => {
      clearInterval(timer);
      clearTimeout(end);
    };
  }, [notice]);
  const hrefWith = (next: Record<string, string>) => {
    const query = new URLSearchParams();
    for (const [k, v] of Object.entries({ date, wc, ...next })) if (v) query.set(k, v);
    const qs = query.toString();
    return qs ? `${BASE}?${qs}` : BASE;
  };

  if (me.isPending) return <LoadingState title={tx.loading} />;
  if (!canView || !plant) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.floor.denied} description={tx.runsDeniedNote} />
      </div>
    );
  }
  const failed = (
    <ErrorState
      title={tx.floor.notLoaded}
      description={failureMessage(floor.error)}
      action={
        <Button size="sm" onClick={() => void floor.refetch()}>
          {tx.tryAgain}
        </Button>
      }
    />
  );
  const told = (
    <div ref={said} role="status" tabIndex={-1} className="focus:outline-none">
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
    </div>
  );
  const latest = async () => {
    // without a network the read would wait, and the run would start by itself later
    if (!navigator.onLine) throw new TypeError('offline');
    const { data, error } = await floor.refetch();
    if (error) throw error;
    return data?.lines.find((l) => l.id === lineId);
  };
  if (lineId) {
    const line = floor.data?.lines.find((l) => l.id === lineId);
    if (floor.isPending) return <LoadingState title={tx.floor.loading} />;
    if (line) return <LinePage key={line.id} line={line} backHref={hrefWith({})} permissions={permissions} notice={told} tell={tell} latest={latest} />;
    return (
      <div className="p-6 max-md:p-4">
        {told}
        {floor.data ? (
          <EmptyState
            title={tx.floor.lineGone}
            action={
              <Button size="sm" onClick={() => router.push(hrefWith({}))}>
                {tx.floor.backToList}
              </Button>
            }
          />
        ) : (
          failed
        )}
      </div>
    );
  }

  const lines = floor.data?.lines ?? [];
  const centers = [...new Map(lines.map((l) => [l.workCenterId, l])).values()];
  const shown = centers.some((c) => c.workCenterId === wc) ? centers.filter((c) => c.workCenterId === wc) : centers;
  return (
    <EnterprisePage title={tx.floor.title}>
      {told}
      <OpenDifferences plant={plant} />
      <Card className="mb-4 grid grid-cols-[220px_minmax(0,320px)] gap-4 p-5 max-md:grid-cols-1 max-md:p-4">
        <div className="flex flex-col gap-1.5">
          <span aria-hidden="true" className="text-[13px] font-medium text-ink">
            {tx.productionDate}
          </span>
          <DatePicker
            label={tx.productionDate}
            value={(date || floor.data?.date || '') as IsoDate}
            today={floor.data?.plantToday as IsoDate | undefined}
            clearable={false}
            onChange={(v) => router.replace(hrefWith({ date: v ?? '' }))}
          />
        </div>
        <Field label={tx.workCenter}>
          {(control) => (
            <Select
              {...control}
              value={shown.length < centers.length ? wc : ''}
              onValueChange={(v) => router.replace(hrefWith({ wc: v }))}
              disabled={centers.length < 2}
              emptyLabel={tx.floor.allCenters}
              placeholder={tx.floor.allCenters}
              options={centers.map((c) => ({ value: c.workCenterId, label: `${c.workCenterCode} · ${c.workCenterName}` }))}
            />
          )}
        </Field>
      </Card>
      {floor.isPending ? (
        <Card>
          <LoadingState title={tx.floor.loading} />
        </Card>
      ) : !floor.data ? (
        <Card>{failed}</Card>
      ) : lines.length === 0 ? (
        <Card>
          <EmptyState title={tx.floor.nothing} />
        </Card>
      ) : (
        <div className="flex flex-col gap-4">
          {shown.map((c) => (
            <CenterCard
              key={c.workCenterId}
              center={c}
              day={floor.data.date}
              lines={lines.filter((l) => l.workCenterId === c.workCenterId)}
              permissions={permissions}
              open={(l) => {
                setNotice(null);
                router.push(hrefWith({ line: l.id }));
              }}
            />
          ))}
        </div>
      )}
    </EnterprisePage>
  );
}

/** The server asks for both; the production leader holds only `post`. */
const canTakeMaterial = (permissions: readonly string[]) => permissions.includes('materials.issue.create') && permissions.includes('materials.issue.post');

/** What the reader can do next on a line: the button says it, so the page opens on that step. */
function nextAct(tx: ProductionTexts, l: FloorLine, permissions: readonly string[]): string {
  const step = stepOf(l);
  if (step === 'material' && canTakeMaterial(permissions)) return tx.floor.takeMaterial;
  if (step === 'ready' && permissions.includes('production.run.post')) return tx.floor.start;
  if (step === 'running' && permissions.includes('production.posting.post')) return tx.floor.enterResult;
  return tx.floor.look;
}

function StepBadge({ line }: { line: FloorLine }) {
  const tx = useText(productionText);
  return (
    <Badge tone={TONE[stepOf(line)]} className="max-md:h-auto max-md:py-1 max-md:whitespace-normal">
      {stepName(tx, line)}
    </Badge>
  );
}

function CenterCard({
  center,
  day,
  lines,
  permissions,
  open,
}: {
  center: FloorLine;
  day: string;
  lines: FloorLine[];
  permissions: readonly string[];
  open: (l: FloorLine) => void;
}) {
  const tx = useText(productionText);
  const phone = useMediaQuery('(max-width: 767px)');
  // finished parts are counted in pieces: the unit is written only when it is another one, so the row fits the screen
  const qty = (v: string, uom: string) => <Quantity value={v} uom={uom === 'PCS' ? '' : uom} decimals={uom === 'PCS' ? 0 : undefined} />;
  const act: EoraColumn<FloorLine> = {
    id: 'act',
    header: tx.floor.next,
    critical: true,
    minWidth: 140,
    cell: (l) => {
      const act = nextAct(tx, l, permissions);
      return (
        <Button
          size="sm"
          className="max-md:h-11"
          variant={act === tx.floor.look ? undefined : 'primary'}
          aria-label={`${act} ${lineName(l)}`}
          onClick={() => open(l)}
        >
          {act}
        </Button>
      );
    },
  };
  const columns: EoraColumn<FloorLine>[] = [
    { id: 'itemName', header: tx.partName, lead: true, textCol: true, cell: partOf, title: partOf },
    // beside the part, so it never scrolls out of sight; at the foot of a card on a phone
    ...(phone ? [] : [act]),
    { id: 'partNo', header: tx.partNo, cell: (l) => <span className="font-mono">{l.partNo ?? l.itemCode}</span> },
    { id: 'process', header: tx.process, cell: (l) => l.processName },
    { id: 'machine', header: tx.machine, cell: (l) => l.machineCode, sub: (l) => (l.shiftCode ? tx.shift(l.shiftCode) : undefined) },
    { id: 'planned', header: tx.floor.planned, numeric: true, cell: (l) => qty(l.plannedQty, l.uomCode) },
    { id: 'made', header: tx.made, numeric: true, cell: (l) => qty(l.progress.doneQty, l.uomCode) },
    { id: 'remaining', header: tx.floor.remaining, numeric: true, critical: true, cell: (l) => qty(l.progress.remainingQty, l.uomCode) },
    {
      id: 'step',
      header: tx.status,
      cell: (l) => <StepBadge line={l} />,
      // an earlier day is on the list only because its run was never finished
      sub: (l) => (l.productionDate < day ? tx.floor.ofDay(formatDay(l.productionDate)) : undefined),
    },
    {
      id: 'material',
      header: tx.floor.atLine,
      cell: (l) => {
        const there = [
          ...(l.before && Number(l.before.atLineQty) > 0 ? [formatQty(l.before.atLineQty, l.uomCode)] : []),
          // a leftover is the same item as what the process before made: counted once
          ...l.materials.filter((m) => !m.leftover && Number(m.atLineQty) > 0).map((m) => formatQty(m.atLineQty, m.baseUomCode)),
        ];
        return there.length ? there.join(' + ') : '—';
      },
    },
    ...(phone ? [act] : []),
  ];
  return (
    <Card>
      <CardHeader>
        <CardTitle>{`${center.workCenterCode} · ${center.workCenterName}`}</CardTitle>
      </CardHeader>
      <CardContent>
        <DataTable
          label={tx.floor.linesOf(center.workCenterCode)}
          columns={columns}
          rows={lines}
          getRowId={(l) => l.id}
          rowLabel={lineName}
          status="ready"
          sort={[]}
          onSortChange={() => undefined}
          empty={<EmptyState title={tx.floor.nothing} />}
        />
      </CardContent>
    </Card>
  );
}

function LinePage({
  line: l,
  backHref,
  permissions,
  notice,
  tell,
  latest,
}: {
  line: FloorLine;
  backHref: string;
  permissions: readonly string[];
  notice: React.ReactNode;
  tell: (message: string) => void;
  latest: () => Promise<FloorLine | undefined>;
}) {
  const tx = useText(productionText);
  const facts = [
    { label: tx.floor.planned, value: formatQty(l.plannedQty, l.uomCode) },
    { label: tx.made, value: formatQty(l.progress.doneQty, l.uomCode) },
    { label: tx.floor.remaining, value: formatQty(l.progress.remainingQty, l.uomCode) },
    { label: tx.floor.spk, value: `${l.spkCode} · ${formatDay(l.productionDate)}` },
    { label: tx.workCenter, value: `${l.workCenterCode} · ${l.processName}` },
    { label: tx.machine, value: `${l.machineCode} · ${l.machineName}${l.shiftCode ? ` · ${tx.shift(l.shiftCode)}` : ''}` },
    ...(l.note ? [{ label: tx.note, value: l.note }] : []),
  ];
  return (
    <EnterprisePage
      title={partOf(l)}
      // the lines of one work order differ by their process only
      description={`${l.ownMaterials ? `${l.processName} · ` : ''}${tx.runSummary(l.workOrderCode, l.partNo ?? l.itemCode, l.machineCode)}`}
      meta={<StepBadge line={l} />}
      actions={
        <Link href={backHref} className={buttonVariants({})}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          {tx.floor.backToList}
        </Link>
      }
    >
      {notice}
      <div className="grid grid-cols-[minmax(0,1fr)_300px] items-start gap-4 max-lg:grid-cols-1">
        <Card className="lg:order-last">
          <CardContent className="pt-5">
            <dl className="m-0 grid grid-cols-1 gap-y-3 text-[13.5px] max-lg:grid-cols-3 max-lg:gap-x-4 max-md:grid-cols-2">
              {facts.map((f) => (
                <div key={f.label}>
                  <dt className="text-ink-2">{f.label}</dt>
                  <dd className="m-0 break-words text-ink tabular-nums">{f.value}</dd>
                </div>
              ))}
            </dl>
          </CardContent>
        </Card>
        <div className="flex min-w-0 flex-col gap-4">
          {stepOf(l) === 'closed' || stepOf(l) === 'cancelled' ? (
            <InlineAlert tone="info" title={stepName(tx, l)}>
              {tx.floor.closedNote(l.workOrderCode)}
            </InlineAlert>
          ) : l.progress.counted === false ? (
            <InlineAlert tone="info" title={tx.floor.reportedAt(l.progress.reportedBy?.processName ?? '')}>
              {tx.floor.reportedAtNote(l.progress.reportedBy?.processName ?? '')}
            </InlineAlert>
          ) : (
            <>
              <TakeMaterial line={l} permissions={permissions} onDone={tell} />
              <Run line={l} permissions={permissions} onDone={tell} latest={latest} />
              <Leftover line={l} permissions={permissions} onDone={tell} />
            </>
          )}
        </div>
      </div>
    </EnterprisePage>
  );
}

function TakeMaterial({ line: l, permissions, onDone }: { line: FloorLine; permissions: readonly string[]; onDone: (message: string) => void }) {
  const tx = useText(productionText);
  const canTake = canTakeMaterial(permissions);
  // it works on the pieces of the process before only
  const fetchesNothing = l.ownMaterials === true && l.materials.length === 0;
  // nothing at the line yet: taking material is the step to do
  const [open, setOpen] = React.useState(() => canTake && stepOf(l) === 'material');
  const order = useQuery({
    queryKey: ['master', 'planning.work_orders', 'one', l.workOrderId],
    queryFn: async () =>
      (await call(() => api.GET('/planning/work-orders/{order}', { params: { path: { order: l.workOrderId } } }))) as unknown as { data: WorkOrder },
    enabled: open,
    retry: false,
  });
  const columns: EoraColumn<Material>[] = [
    {
      id: 'itemName',
      header: tx.materialName,
      lead: true,
      textCol: true,
      cell: (m) => m.itemName,
      title: (m) => m.itemName,
      sub: (m) => (m.leftover ? tx.floor.leftover : undefined),
    },
    {
      id: 'requiredQty',
      header: l.ownMaterials ? tx.floor.neededHere : tx.floor.needed,
      numeric: true,
      cell: (m) => <Quantity value={m.requiredQty} uom={m.uomCode} />,
    },
    { id: 'issuedQty', header: tx.floor.taken, numeric: true, cell: (m) => <Quantity value={m.issuedQty} uom={m.baseUomCode} /> },
    { id: 'atLineQty', header: tx.floor.atLine, numeric: true, critical: true, cell: (m) => <Quantity value={m.atLineQty} uom={m.baseUomCode} /> },
  ];
  return (
    <Card>
      <CardHeader>
        <CardTitle>{tx.floor.stepMaterial}</CardTitle>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        {l.before ? (
          <dl className="m-0 flex flex-wrap items-baseline gap-x-2 text-[13.5px]">
            <dt className="text-ink-2">{tx.floor.from(l.before.processName)}</dt>
            <dd className="m-0 font-medium text-ink tabular-nums">{`${l.before.itemName}, ${tx.floor.here(formatQty(l.before.atLineQty, l.uomCode))}`}</dd>
          </dl>
        ) : null}
        {/* the form names each material with the same figures */}
        {open ? null : fetchesNothing ? (
          <p className="m-0 text-[13px] text-ink-2">{tx.floor.noMaterialToFetch}</p>
        ) : (
          <DataTable
            label={tx.floor.materialOf(l.workOrderCode)}
            columns={columns}
            rows={l.materials}
            getRowId={(m) => `${m.itemId}|${m.uomCode}`}
            rowLabel={(m) => m.itemName}
            status="ready"
            sort={[]}
            onSortChange={() => undefined}
            empty={<EmptyState title={tx.floor.noMaterialNeeded} />}
          />
        )}
        {!canTake ? (
          stepOf(l) === 'material' ? (
            <p className="m-0 text-[13px] text-ink-2">{tx.floor.warehouseTakes}</p>
          ) : null
        ) : fetchesNothing ? null : !open ? (
          <Button className="self-start" onClick={() => setOpen(true)}>
            {tx.floor.takeMore}
          </Button>
        ) : order.isPending ? (
          <LoadingState title={tx.floor.loadingLots} />
        ) : !order.data ? (
          <ErrorState
            title={tx.floor.lotsNotLoaded}
            description={failureMessage(order.error)}
            action={
              <Button size="sm" onClick={() => void order.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        ) : (
          <IssueForm
            propose={{ owner: l.materialOwner }}
            // with several processes only what this one uses is offered, its leftovers too
            order={
              l.ownMaterials
                ? { ...order.data.data, materials: l.materials.map((m, i) => ({ ...m, lineNo: i, atProductionQty: m.atLineQty })) }
                : order.data.data
            }
            workCenter={l.workCenterId}
            onIssued={(message) => {
              setOpen(false);
              onDone(message);
            }}
          />
        )}
      </CardContent>
    </Card>
  );
}

/** Start and result: the run started from the line, and what it made. */
function Run({
  line: l,
  permissions,
  onDone,
  latest,
}: {
  line: FloorLine;
  permissions: readonly string[];
  onDone: (message: string) => void;
  /** The line as the server has it now; fails when it cannot be read. */
  latest: () => Promise<FloorLine | undefined>;
}) {
  const tx = useText(productionText);
  const waits = React.useId();
  const client = useQueryClient();
  const canRun = permissions.includes('production.run.post');
  const canPost = permissions.includes('production.posting.post');
  const runId = l.progress.openRunId;
  const run = useRun(runId);
  const r = run.data?.data;
  const [starting, setStarting] = React.useState(false);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [finishing, setFinishing] = React.useState(false);
  // a run takes one result per shift: the form comes back when the user asks for the next shift's
  const [again, setAgain] = React.useState(false);
  // and stays from the moment an answer was lost until the result is saved, so a refusal of the retry can be read
  const keep = React.useCallback(() => setAgain(true), []);
  const refresh = () => client.invalidateQueries({ queryKey: ['master'] });

  const start = async () => {
    setStarting(true);
    setProblem(null);
    try {
      // the page may be hours old, or an earlier start may have lost its answer: never a second run on the line
      const now = await latest();
      if (!now || now.progress.openRunId) {
        if (now?.progress.openRunCode) onDone(tx.floor.alreadyRunning(now.progress.openRunCode));
        setStarting(false);
        return;
      }
      const res = (await call(() => api.POST('/production/runs', { body: { spkLineId: l.id } }))) as unknown as { data: { code: string } };
      onDone(tx.floor.wasStarted(res.data.code));
    } catch (e) {
      setProblem(failureMessage(e, tx.couldNotOpen));
    }
    // also after a refusal: someone else may have started it
    await refresh();
    setStarting(false);
  };
  const finish = async () => {
    try {
      await call(() => api.POST('/production/runs/{run}/actions/close', { params: { path: { run: r!.id } }, headers: { 'If-Match': `"${r!.version}"` } }));
    } catch (e) {
      void refresh();
      throw new Error(failureMessage(e, tx.couldNotChange));
    }
    setAgain(false);
    onDone(tx.floor.wasFinished(r!.code));
    void refresh();
  };

  return (
    <>
      <Card>
        <CardHeader>
          <CardTitle>{tx.floor.stepStart}</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-3">
          {problem ? (
            <InlineAlert tone="danger" title={tx.floor.notStarted}>
              {problem}
            </InlineAlert>
          ) : null}
          {runId ? (
            <div className="flex flex-wrap items-center justify-between gap-3">
              <p className="m-0 text-[13.5px]">{tx.floor.runningNow(l.progress.openRunCode ?? '')}</p>
              {/* cancelling, corrections and measuring what was used stay on the run's own page */}
              <Link href={`/production/runs?run=${runId}`} className={buttonVariants({ size: 'sm' })}>
                {tx.floor.runPage}
              </Link>
            </div>
          ) : canRun ? (
            <>
              {stepOf(l) === 'waiting' ? (
                <p id={waits} className="m-0 text-[13px] text-ink-2">
                  {tx.floor.waitingNote(l.before!.processName)}
                </p>
              ) : stepOf(l) === 'material' ? (
                <p className="m-0 text-[13px] text-ink-2">
                  {missingHere(l).length > 0 && (l.before || hasMaterial(l))
                    ? tx.floor.materialMissing(
                        missingHere(l)
                          .map((m) => m.itemName)
                          .join(', '),
                      )
                    : tx.floor.materialFirst}
                </p>
              ) : null}
              <Button
                variant={stepOf(l) === 'ready' ? 'primary' : undefined}
                className="self-start max-md:h-11"
                disabled={starting || stepOf(l) === 'waiting'}
                aria-describedby={stepOf(l) === 'waiting' ? waits : undefined}
                onClick={() => void start()}
              >
                <Play aria-hidden="true" className="size-4" />
                {starting ? tx.opening : tx.floor.start}
              </Button>
            </>
          ) : (
            <p className="m-0 text-[13px] text-ink-2">{tx.floor.leaderStarts}</p>
          )}
        </CardContent>
      </Card>
      <Card>
        <CardHeader>
          <CardTitle>{tx.floor.stepResult}</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          {!runId ? (
            <p className="m-0 text-[13px] text-ink-2">{tx.floor.startFirst}</p>
          ) : run.isPending ? (
            <LoadingState title={tx.loadingRun} />
          ) : !r ? (
            <ErrorState
              title={tx.runNotLoaded}
              description={failureMessage(run.error)}
              action={
                <Button size="sm" onClick={() => void run.refetch()}>
                  {tx.tryAgain}
                </Button>
              }
            />
          ) : (
            <>
              {r.postings > 0 ? (
                <div className="flex flex-col gap-3">
                  <p className="m-0 text-[13.5px]">{tx.madeSummary(r.goodQty, r.ngReworkQty, formatQty(r.ngRejectQty, r.uomCode))}</p>
                  <p className="m-0 text-[13px] text-ink-2">{tx.floor.finishNote}</p>
                  <div className="flex flex-wrap gap-2">
                    {canRun ? (
                      <Button variant="primary" className="max-md:h-11" onClick={() => setFinishing(true)}>
                        {tx.floor.finish}
                      </Button>
                    ) : null}
                    {canPost && !again ? (
                      <Button className="max-md:h-11" onClick={() => setAgain(true)}>
                        {tx.floor.nextShift}
                      </Button>
                    ) : null}
                  </div>
                </div>
              ) : null}
              {!canPost ? (
                r.postings === 0 ? (
                  <p className="m-0 text-[13px] text-ink-2">{tx.floor.leaderPosts}</p>
                ) : null
              ) : r.postings === 0 || again ? (
                <ResultForm
                  key={r.id}
                  run={r}
                  onLost={keep}
                  onPosted={(message) => {
                    setAgain(false);
                    onDone(message);
                  }}
                />
              ) : null}
            </>
          )}
        </CardContent>
      </Card>
      <ConfirmDialog
        open={finishing}
        onOpenChange={setFinishing}
        title={tx.floor.askFinish(r?.code ?? '')}
        description={tx.closeNote}
        confirmLabel={tx.floor.finish}
        onConfirm={finish}
      />
    </>
  );
}
