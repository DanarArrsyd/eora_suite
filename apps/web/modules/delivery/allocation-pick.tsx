'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { ConfirmDialog, EnterprisePage } from '@eora/features/patterns';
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
} from '@eora/ui';
import { TextScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryAll } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { unitPrecisionError } from '@/modules/materials/resources';
import { Quantity } from '@/components/quantity';
import { formatDay } from '@/components/format';
import { deliveryText, type DeliveryTexts } from './text';

/*
 * M4 step 7a (doc 33 §1.7, D-115, doc 04 rows 2 and 11, BR-FG-02, BR-DEM-10): Delivery → Allocation & Pick on the live
 * API. Delivery allocates FG to a firm schedule line from a FIFO proposal (oldest lot first) and may release what is
 * allocated, with the reason; the FG warehouse picks allocated FG to staging (part or all) and puts staged goods back
 * into an FG rack (unpick). On-hand stays until shipment; allocation lowers what is available to others.
 * A10 PR-2 (doc 45 §3.3): the same page with `?replacement=<id>` serves a replacement obligation instead of a schedule line.
 */

type OpenLine = {
  id: string;
  code: string;
  version: number;
  plantCode: string;
  customerCode: string;
  customerName: string;
  itemCode: string;
  itemName: string;
  lineNo: number;
  scheduleNo: number;
  customerPoNo: string | null;
  requirementDate: string;
  requiredQty: string;
  allocatedQty: string;
  stagedQty: string;
  deliveredQty: string;
  toAllocateQty: string;
  uomCode: string;
};

type LineDetail = {
  id: string;
  status: string;
  plantId: string;
  plantCode: string;
  soNo: string;
  lineNo: number;
  scheduleNo: number;
  customerPoNo: string | null;
  customerCode: string;
  customerName: string;
  itemCode: string;
  itemName: string;
  requirementDate: string;
  requiredQty: string;
  allocatedQty: string;
  stagedQty: string;
  deliveredQty: string;
  toAllocateQty: string;
  uomCode: string;
  uomDecimals: number;
  allocations: { id: string; stockLineId: string; locationCode: string; lotNo: string | null; qty: string }[];
  staged: { stockLineId: string; locationCode: string; lotNo: string | null; qty: string }[];
};

/** A replacement obligation as the API answers it; shown on the same page as a schedule line. */
type ReplacementDetail = Omit<LineDetail, 'soNo' | 'lineNo' | 'scheduleNo' | 'customerPoNo' | 'requirementDate'> & {
  returnId: string;
  returnCode: string;
  needDate: string;
  cancelAsked: boolean;
};

/** What the page needs of either kind of demand. */
type Demand = Pick<
  LineDetail,
  | 'id'
  | 'plantId'
  | 'plantCode'
  | 'customerCode'
  | 'customerName'
  | 'itemCode'
  | 'itemName'
  | 'requiredQty'
  | 'allocatedQty'
  | 'stagedQty'
  | 'deliveredQty'
  | 'toAllocateQty'
  | 'uomCode'
  | 'uomDecimals'
  | 'allocations'
  | 'staged'
> & { name: string; due: string; reference: string; open: boolean; cancelAsked: boolean };

const ofLine = (l: LineDetail): Demand => ({
  ...l,
  name: `${l.soNo} · ${l.lineNo}/${l.scheduleNo}`,
  due: l.requirementDate,
  reference: l.customerPoNo ?? '—',
  open: true,
  cancelAsked: false,
});
const ofReplacement = (r: ReplacementDetail): Demand => ({
  ...r,
  name: r.returnCode,
  due: r.needDate,
  reference: r.returnCode,
  open: ['OPEN', 'PARTIALLY_REPLACED'].includes(r.status) && !r.cancelAsked,
});

type Proposal = {
  toAllocate: string;
  lines: { stockLineId: string; locationCode: string; lotNo: string | null; availableQty: string; proposedQty: string }[];
};

type Location = { id: string; code: string; name: string; plantId: string };
type Posted = { data: { docNo: string; replayed: boolean } };

/** A quantity as an integer at the ledger's scale (numeric 20,6): sums and comparisons without float drift. */
const scaled = (qty: string): bigint => {
  const [whole = '0', fraction = ''] = qty.split('.');
  return BigInt(whole + fraction.padEnd(6, '0').slice(0, 6));
};
const isQty = (q: string) => /^\d+(\.\d+)?$/.test(q) && scaled(q) > 0n;

export const openDemand = (tx: DeliveryTexts): MasterResource<OpenLine> => ({
  id: 'allocation-pick',
  resource: 'delivery.schedule_lines',
  permission: { view: 'delivery.shipment.view', create: 'delivery.shipment.create', label: tx.deliveriesNoun },
  noCreate: true,
  title: tx.allocationPick,
  itemLabel: tx.scheduleLines,
  singular: tx.scheduleLine,
  searchPlaceholder: tx.searchSalesOrder,
  rowLabel: (r) => tx.rowName(r.code, r.lineNo, r.scheduleNo, r.itemCode),
  openHref: (r) => `/delivery/allocation-pick?line=${r.id}`,
  defaultSort: [{ id: 'requirementDate', desc: false }],
  filters: [PLANT_FILTER],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'requirementDate', header: tx.due, lead: true, sortable: true, cell: (r) => formatDay(r.requirementDate) },
    { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
    {
      id: 'code',
      header: tx.salesOrder,
      sortable: true,
      cell: (r) => <span className="font-mono">{`${r.code} · ${r.lineNo}/${r.scheduleNo}`}</span>,
    },
    { id: 'customerCode', header: tx.customer, cell: (r) => r.customerCode },
    { id: 'itemName', header: tx.partName, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName ?? undefined },
    { id: 'itemCode', header: tx.partNo, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'requiredQty', header: tx.required, numeric: true, cell: (r) => <Quantity value={r.requiredQty} uom={r.uomCode} /> },
    { id: 'allocatedQty', header: tx.allocated, numeric: true, cell: (r) => r.allocatedQty },
    { id: 'stagedQty', header: tx.staged, numeric: true, cell: (r) => r.stagedQty },
    { id: 'toAllocateQty', header: tx.toAllocate, numeric: true, critical: true, cell: (r) => r.toAllocateQty },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Demand comes from sales orders.')),
  update: () => Promise.reject(new Error(tx.scheduleReadOnly)),
  readOnly: () => tx.scheduleReadOnly,
});

/** Delivery → Allocation & Pick: open demand, one schedule line with `?line=<id>`, or one replacement with `?replacement=<id>`. */
export function AllocationPickScreen() {
  const params = useSearchParams();
  const replacement = params?.get('replacement');
  if (replacement) return <DemandPage key={replacement} id={replacement} replacement />;
  const line = params?.get('line');
  return line ? <DemandPage key={line} id={line} /> : <TextScreen texts={deliveryText} config={openDemand} />;
}

function refusal(e: unknown, fallback: string): string {
  if (e instanceof ApiError) {
    const errors = (e.problem as { errors?: Record<string, string[]> } | undefined)?.errors;
    const first = errors ? Object.values(errors)[0]?.[0] : undefined;
    if (first) return first;
  }
  return failureMessage(e, fallback);
}

function DemandPage({ id, replacement = false }: { id: string; replacement?: boolean }) {
  const tx = useText(deliveryText);
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('delivery.shipment.view');
  const canAllocate = permissions.includes('delivery.shipment.create');
  const canPick = permissions.includes('delivery.shipment.post');
  const router = useRouter();
  const client = useQueryClient();
  const [notice, setNotice] = React.useState<string | null>(null);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [allocQty, setAllocQty] = React.useState<Record<string, string> | null>(null);
  const [pickQty, setPickQty] = React.useState<Record<string, string>>({});
  const [backQty, setBackQty] = React.useState<Record<string, string>>({});
  const [stagingId, setStagingId] = React.useState('');
  const [fgId, setFgId] = React.useState('');
  const [confirm, setConfirm] = React.useState<null | 'allocate' | 'pick' | 'unpick'>(null);
  const [releasing, setReleasing] = React.useState<string | null>(null);
  // the dialog keeps the row it was opened for, also while a refetch drops it or the dialog closes
  const [releaseTitle, setReleaseTitle] = React.useState('');
  // one key per attempt: a retried write replays instead of writing twice (ADR-0014)
  const key = React.useRef(`dlv-${crypto.randomUUID()}`);
  const fresh = () => {
    key.current = `dlv-${crypto.randomUUID()}`;
  };

  const detail = useQuery({
    queryKey: ['master', 'delivery.schedule_lines', 'one', id, replacement],
    queryFn: async () =>
      replacement
        ? ofReplacement(
            (
              (await call(() => api.GET('/delivery/replacement-obligations/{obligation}', { params: { path: { obligation: id } } }))) as unknown as {
                data: ReplacementDetail;
              }
            ).data,
          )
        : ofLine(((await call(() => api.GET('/delivery/schedule-lines/{line}', { params: { path: { line: id } } }))) as unknown as { data: LineDetail }).data),
    enabled: canView,
    retry: false,
  });
  const l = detail.data;
  const proposal = useQuery({
    queryKey: ['master', 'delivery.schedule_lines', 'proposal', id, l?.toAllocateQty],
    queryFn: async () =>
      (await call(() =>
        replacement
          ? api.GET('/delivery/replacement-obligations/{obligation}/proposal', { params: { path: { obligation: id } } })
          : api.GET('/delivery/schedule-lines/{line}/proposal', { params: { path: { line: id } } }),
      )) as unknown as { data: Proposal },
    enabled: canAllocate && !!l?.open && scaled(l.toAllocateQty) > 0n,
  });
  const locations = useQuery({
    queryKey: ['master', 'core.locations', 'delivery', l?.plantId],
    queryFn: ({ signal }) =>
      queryAll<Location & { locationType: string }>(
        'core.locations',
        { plantId: l!.plantId, locationType: ['STAGING', 'FG_WAREHOUSE'], status: 'ACTIVE' },
        signal,
        'code',
      ),
    enabled: canPick && !!l,
  });

  const lotOf = (lotNo: string | null) => lotNo ?? tx.noLot;
  if (me.isPending || (canView && detail.isPending)) return <LoadingState title={replacement ? tx.loadingReplacement : tx.loadingSchedule} />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.deliveryDenied} description={tx.askDeliveryRole} />
      </div>
    );
  }
  if (detail.isError || !l) {
    return (
      <div className="p-6 max-md:p-4">
        <ErrorState
          title={replacement ? tx.replacementNotLoaded : tx.scheduleNotLoaded}
          description={tx.notReachable}
          action={
            <Button size="sm" onClick={() => router.push('/delivery/allocation-pick')}>
              {tx.backToOpen}
            </Button>
          }
        />
      </div>
    );
  }

  const proposed = proposal.data?.data.lines ?? [];
  // the FIFO proposal fills the form until delivery changes it
  const alloc = allocQty ?? Object.fromEntries(proposed.map((p) => [p.stockLineId, p.proposedQty === '0' ? '' : p.proposedQty]));
  const stagings = (locations.data ?? []).filter((x) => x.locationType === 'STAGING');
  const fgRacks = (locations.data ?? []).filter((x) => x.locationType === 'FG_WAREHOUSE');
  const staging = stagings.find((x) => x.id === stagingId) ?? stagings[0];
  const fgRack = fgRacks.find((x) => x.id === fgId) ?? fgRacks[0];
  const unit = l.uomCode;
  const name = replacement ? tx.replacementOf(l.name) : l.name;
  const demand = replacement ? { replacementObligationId: l.id } : { scheduleLineId: l.id };
  const done = (message: string) => {
    fresh();
    setProblem(null);
    setNotice(message);
    void client.invalidateQueries({ queryKey: ['master'] });
  };

  const allocLines = proposed.filter((p) => (alloc[p.stockLineId] ?? '') !== '');
  const pickLines = l.allocations.filter((a) => (pickQty[a.id] ?? '') !== '');
  const backLines = l.staged.filter((s) => (backQty[s.stockLineId] ?? '') !== '');
  const check = (kind: 'allocate' | 'pick' | 'unpick'): string | null => {
    const rows =
      kind === 'allocate'
        ? allocLines.map((p) => ({ name: `${p.locationCode} ${lotOf(p.lotNo)}`, q: alloc[p.stockLineId]!, max: p.availableQty, only: tx.onlyAvailableThere }))
        : kind === 'pick'
          ? pickLines.map((a) => ({ name: `${a.locationCode} ${lotOf(a.lotNo)}`, q: pickQty[a.id]!, max: a.qty, only: tx.onlyAllocated }))
          : backLines.map((s) => ({ name: `${s.locationCode} ${lotOf(s.lotNo)}`, q: backQty[s.stockLineId]!, max: s.qty, only: tx.onlyStagedForIt }));
    if (rows.length === 0) return tx.enterOne;
    let total = 0n;
    for (const r of rows) {
      if (!isQty(r.q)) return tx.lotAboveZero(r.name);
      const precision = unitPrecisionError(r.q, unit, l.uomDecimals);
      if (precision) return tx.lotProblem(r.name, precision);
      if (scaled(r.q) > scaled(r.max)) return r.only(r.name, r.max, unit);
      total += scaled(r.q);
    }
    if (kind === 'allocate' && total > scaled(l.toAllocateQty))
      return replacement ? tx.replacementNeeds(l.toAllocateQty, unit) : tx.scheduleNeeds(l.toAllocateQty, unit);
    if (kind === 'pick' && !staging) return tx.noStagingInPlant;
    if (kind === 'unpick' && !fgRack) return tx.noFgInPlant;
    return null;
  };
  const ask = (kind: 'allocate' | 'pick' | 'unpick') => {
    const why = check(kind);
    setProblem(why);
    if (!why) setConfirm(kind);
  };
  const run = async () => {
    if (confirm === 'allocate') {
      await call(() =>
        api.POST('/delivery/allocations', {
          params: { header: { 'Idempotency-Key': key.current } },
          body: { ...demand, lines: allocLines.map((p) => ({ stockLineId: p.stockLineId, qty: alloc[p.stockLineId]! })) },
        }),
      );
      setAllocQty(null);
      done(tx.allocatedDone);
    } else if (confirm === 'pick') {
      const r = (await call(() =>
        api.POST('/delivery/picks', {
          params: { header: { 'Idempotency-Key': key.current } },
          body: { plantId: l.plantId, stagingLocationId: staging!.id, note: null, lines: pickLines.map((a) => ({ allocationId: a.id, qty: pickQty[a.id]! })) },
        }),
      )) as Posted;
      setPickQty({});
      done(r.data.replayed ? tx.alreadyPicked(r.data.docNo) : tx.wasPicked(r.data.docNo, staging!.code));
    } else if (confirm === 'unpick') {
      const r = (await call(() =>
        api.POST('/delivery/unpicks', {
          params: { header: { 'Idempotency-Key': key.current } },
          body: {
            plantId: l.plantId,
            locationId: fgRack!.id,
            note: null,
            lines: backLines.map((s) => ({ ...demand, stockLineId: s.stockLineId, qty: backQty[s.stockLineId]! })),
          },
        }),
      )) as Posted;
      setBackQty({});
      done(r.data.replayed ? tx.alreadyPutBack(r.data.docNo) : tx.wasPutBack(r.data.docNo, fgRack!.code));
    }
  };

  const facts: { label: string; value: React.ReactNode }[] = [
    { label: tx.customer, value: `${l.customerCode} · ${l.customerName}` },
    { label: replacement ? tx.replaces : tx.customerPo, value: l.reference },
    { label: tx.part, value: `${l.itemCode} · ${l.itemName}` },
    { label: tx.due, value: formatDay(l.due) },
  ];
  const figures: [string, string][] = [
    [tx.required, l.requiredQty],
    [tx.allocated, l.allocatedQty],
    [tx.staged, l.stagedQty],
    [tx.delivered, l.deliveredQty],
    [tx.toAllocate, l.toAllocateQty],
  ];

  return (
    <EnterprisePage
      title={name}
      description={tx.summary(l.itemCode, l.customerCode, formatDay(l.due), l.plantCode)}
      actions={
        <Button onClick={() => router.push('/delivery/allocation-pick')}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          {tx.openDemand}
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
      {l.cancelAsked ? <InlineAlert tone="warning" title={tx.cancellationWaits} className="mb-4" /> : null}
      {problem ? (
        <InlineAlert tone="danger" title={tx.notDone} className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}

      <Card className="mb-4">
        <CardContent className="pt-5">
          <dl className="m-0 grid grid-cols-5 gap-3 max-md:grid-cols-2" aria-label={tx.quantities}>
            {figures.map(([label, value]) => (
              <div key={label} className="rounded-md border border-line px-3 py-2">
                <dt className="text-[12.5px] text-ink-2">{label}</dt>
                <dd className="m-0 text-[17px] font-semibold text-ink tabular-nums">
                  {value} <span className="text-[12.5px] font-normal text-ink-2">{unit}</span>
                </dd>
              </div>
            ))}
          </dl>
          <dl className="m-0 mt-4 grid grid-cols-[140px_minmax(0,1fr)] gap-x-4 gap-y-2 text-[13.5px] max-sm:grid-cols-1 max-sm:gap-y-1">
            {facts.map((f) => (
              <React.Fragment key={f.label}>
                <dt className="text-ink-2 max-sm:mt-2">{f.label}</dt>
                <dd className="m-0 text-ink">{f.value}</dd>
              </React.Fragment>
            ))}
          </dl>
        </CardContent>
      </Card>

      {canAllocate && l.open && scaled(l.toAllocateQty) > 0n ? (
        <Card className="mb-4">
          <CardHeader>
            <CardTitle>{tx.allocate}</CardTitle>
          </CardHeader>
          <CardContent>
            <p className="m-0 mb-3 text-[13px] text-ink-2">{tx.proposedNote(l.toAllocateQty, unit)}</p>
            {proposal.isPending ? (
              <LoadingState title={tx.loadingFg} />
            ) : proposed.length === 0 ? (
              <EmptyState title={tx.noFg} />
            ) : (
              <ul className="m-0 flex list-none flex-col divide-y divide-line p-0">
                {proposed.map((p) => (
                  <li key={p.stockLineId} className="grid grid-cols-[minmax(0,1fr)_180px] items-center gap-3 py-3 first:pt-0 max-md:grid-cols-1">
                    <div className="text-[13.5px]">
                      <span className="text-ink">{p.locationCode}</span> · <span className="font-mono text-ink">{lotOf(p.lotNo)}</span>
                      <span className="ml-2 text-[13px] text-ink-2 tabular-nums">{tx.qtyAvailable(p.availableQty, unit)}</span>
                    </div>
                    <Field label={tx.allocateIn(unit)}>
                      {(control) => (
                        <Input
                          {...control}
                          aria-label={tx.allocateFrom(p.locationCode, lotOf(p.lotNo), unit)}
                          inputMode="decimal"
                          className="tabular-nums"
                          value={alloc[p.stockLineId] ?? ''}
                          onChange={(e) => setAllocQty({ ...alloc, [p.stockLineId]: e.target.value.trim() })}
                        />
                      )}
                    </Field>
                  </li>
                ))}
              </ul>
            )}
            <div className="mt-4 flex justify-end">
              <Button variant="primary" disabled={proposed.length === 0} onClick={() => ask('allocate')}>
                {tx.allocate}
              </Button>
            </div>
          </CardContent>
        </Card>
      ) : null}

      <Card className="mb-4">
        <CardHeader>
          <CardTitle>{tx.allocated}</CardTitle>
        </CardHeader>
        <CardContent>
          {l.allocations.length === 0 ? (
            <p className="m-0 text-[13px] text-ink-2">{tx.nothingAllocated}</p>
          ) : (
            <>
              {canPick ? (
                <div className="mb-3 grid grid-cols-2 gap-4 max-md:grid-cols-1">
                  <Field label={tx.pickTo} hint={tx.pickToHint}>
                    {(control) => (
                      <Select
                        {...control}
                        value={staging?.id ?? ''}
                        onValueChange={setStagingId}
                        placeholder={stagings.length ? tx.chooseStaging : tx.noStaging}
                        disabled={stagings.length === 0}
                        options={stagings.map((x) => ({ value: x.id, label: `${x.code} · ${x.name}` }))}
                      />
                    )}
                  </Field>
                </div>
              ) : null}
              <ul className="m-0 flex list-none flex-col divide-y divide-line p-0">
                {l.allocations.map((a) => (
                  <li key={a.id} className="grid grid-cols-[minmax(0,1fr)_180px_auto] items-center gap-3 py-3 first:pt-0 max-md:grid-cols-1">
                    <div className="text-[13.5px]">
                      <span className="text-ink">{a.locationCode}</span> · <span className="font-mono text-ink">{lotOf(a.lotNo)}</span>
                      <span className="ml-2 text-[13px] text-ink-2 tabular-nums">{tx.qtyAllocated(a.qty, unit)}</span>
                    </div>
                    {canPick ? (
                      <Field label={tx.pickIn(unit)}>
                        {(control) => (
                          <Input
                            {...control}
                            aria-label={tx.pickFrom(a.locationCode, lotOf(a.lotNo), unit)}
                            inputMode="decimal"
                            className="tabular-nums"
                            value={pickQty[a.id] ?? ''}
                            onChange={(e) => setPickQty({ ...pickQty, [a.id]: e.target.value.trim() })}
                          />
                        )}
                      </Field>
                    ) : (
                      <div />
                    )}
                    {canAllocate ? (
                      <Button
                        size="sm"
                        variant="danger-outline"
                        onClick={() => {
                          setReleasing(a.id);
                          setReleaseTitle(tx.askRelease(lotOf(a.lotNo), a.locationCode));
                        }}
                        aria-label={tx.releaseLot(a.locationCode, lotOf(a.lotNo))}
                      >
                        {tx.release}
                      </Button>
                    ) : (
                      <div />
                    )}
                  </li>
                ))}
              </ul>
              {canPick ? (
                <div className="mt-4 flex justify-end">
                  <Button variant="primary" onClick={() => ask('pick')}>
                    {tx.pickToStaging}
                  </Button>
                </div>
              ) : null}
            </>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{tx.staged}</CardTitle>
        </CardHeader>
        <CardContent>
          {l.staged.length === 0 ? (
            <p className="m-0 text-[13px] text-ink-2">{tx.nothingPicked}</p>
          ) : (
            <>
              {canPick ? (
                <div className="mb-3 grid grid-cols-2 gap-4 max-md:grid-cols-1">
                  <Field label={tx.putBackInto} hint={tx.putBackHint}>
                    {(control) => (
                      <Select
                        {...control}
                        value={fgRack?.id ?? ''}
                        onValueChange={setFgId}
                        placeholder={fgRacks.length ? tx.chooseFgRack : tx.noFgLocation}
                        disabled={fgRacks.length === 0}
                        options={fgRacks.map((x) => ({ value: x.id, label: `${x.code} · ${x.name}` }))}
                      />
                    )}
                  </Field>
                </div>
              ) : null}
              <ul className="m-0 flex list-none flex-col divide-y divide-line p-0">
                {l.staged.map((s) => (
                  <li key={s.stockLineId} className="grid grid-cols-[minmax(0,1fr)_180px] items-center gap-3 py-3 first:pt-0 max-md:grid-cols-1">
                    <div className="text-[13.5px]">
                      <span className="text-ink">{s.locationCode}</span> · <span className="font-mono text-ink">{lotOf(s.lotNo)}</span>
                      <span className="ml-2 text-[13px] text-ink-2 tabular-nums">{tx.qtyStaged(s.qty, unit)}</span>
                    </div>
                    {canPick ? (
                      <Field label={tx.putBackIn(unit)}>
                        {(control) => (
                          <Input
                            {...control}
                            aria-label={tx.putBackFrom(s.locationCode, lotOf(s.lotNo), unit)}
                            inputMode="decimal"
                            className="tabular-nums"
                            value={backQty[s.stockLineId] ?? ''}
                            onChange={(e) => setBackQty({ ...backQty, [s.stockLineId]: e.target.value.trim() })}
                          />
                        )}
                      </Field>
                    ) : null}
                  </li>
                ))}
              </ul>
              {canPick ? (
                <div className="mt-4 flex justify-end">
                  <div className="flex flex-wrap gap-2">
                    <Button onClick={() => ask('unpick')}>{tx.putBack}</Button>
                    <Button onClick={() => router.push(`/delivery/shipments?new=1${replacement ? '&kind=replacement' : ''}`)}>{tx.ship}</Button>
                  </div>
                </div>
              ) : null}
            </>
          )}
        </CardContent>
      </Card>

      <ConfirmDialog
        open={confirm !== null}
        onOpenChange={(v) => (v ? undefined : setConfirm(null))}
        title={
          confirm === 'allocate'
            ? tx.askAllocate(allocLines.length, name)
            : confirm === 'pick'
              ? tx.askPick(pickLines.length, staging?.code ?? tx.stagingPlace)
              : confirm
                ? tx.askPutBack(backLines.length, fgRack?.code ?? tx.theFgRack)
                : ''
        }
        description={
          confirm === 'allocate'
            ? tx.allocateNote(allocLines.map((p) => `${lotOf(p.lotNo)} ${alloc[p.stockLineId]}`).join(', '), unit)
            : confirm === 'pick'
              ? tx.pickNote(pickLines.map((a) => `${lotOf(a.lotNo)} ${pickQty[a.id]}`).join(', '), unit)
              : tx.putBackNote(backLines.map((s) => `${lotOf(s.lotNo)} ${backQty[s.stockLineId]}`).join(', '), unit, fgRack?.code ?? '')
        }
        confirmLabel={confirm === 'allocate' ? tx.allocate : confirm === 'pick' ? tx.pickToStaging : tx.putBack}
        onConfirm={async () => {
          try {
            await run();
          } catch (e) {
            setProblem(refusal(e, tx.couldNotDo));
          }
          setConfirm(null);
        }}
      />
      <ConfirmDialog
        open={releasing !== null}
        onOpenChange={(v) => (v ? undefined : setReleasing(null))}
        title={releaseTitle}
        description={tx.releaseNote}
        confirmLabel={tx.release}
        tone="danger"
        reason={{ label: tx.reason, minLength: 3 }}
        onConfirm={async (reason) => {
          try {
            await call(() =>
              api.POST('/delivery/allocations/{allocation}/release', { params: { path: { allocation: releasing! } }, body: { reason: reason! } }),
            );
            done(tx.allocationReleased);
          } catch (e) {
            setProblem(refusal(e, tx.couldNotRelease));
          }
          setReleasing(null);
        }}
      />
    </EnterprisePage>
  );
}
