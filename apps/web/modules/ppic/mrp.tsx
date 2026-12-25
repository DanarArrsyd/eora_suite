'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { ConfirmDialog, EnterprisePage } from '@eora/features/patterns';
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
  InlineAlert,
  LoadingState,
  PermissionDeniedState,
  useText,
} from '@eora/ui';
import { TextScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import type { MasterResource } from '@/modules/master/types';
import { when } from '@/modules/master/version-ui';
import { isoWeek } from './mps';
import { labelOf } from '@/components/text/fields';
import { formatDay, formatQty } from '@/components/format';
import { planningText, type PlanningTexts } from './text';

/*
 * M5 step 4 (doc 34 §1.4, D-124, D-059, BR-PLN-06): PPIC → MRP Results on the live API. A run is a read-only snapshot
 * made from the plant's approved MPS (Run MRP on the MPS page): planned work orders for finished and semi-finished items,
 * and the material shortage list with need and order-by dates. No purchasing document (M5-D5).
 */

type RunRow = {
  id: string;
  code: string;
  plantId: string;
  plantCode: string;
  mpsVersionId: string;
  mpsNo: string;
  mpsStatus: string;
  planDate: string;
  horizonStart: string;
  horizonEnd: string;
  plannedOrderCount: number;
  shortageCount: number;
  shortItemCount: number;
  createdAt: string;
  createdByName: string | null;
  version: number;
};

type Order = {
  id: string;
  kind: 'MAKE' | 'BUY';
  source: 'MPS' | 'MRP';
  weekStart: string;
  qty: string;
  dueDate: string;
  startDate: string;
  bomVersionNo: number | null;
  warnings: string[];
  pegs: { requirementId: string | null; qty: string }[];
  pairedWorkload?: { pairedItemCode: string; sheets: string; cycleUnit?: string; runHours: string; setupMinutes: string } | null;
  /** Its counted processes (D-173): what each makes and what of its input comes from a rack; none for a part with one process. */
  stages?: { no: number; outputItemCode: string | null; plannedQty: string; fromStockQty: string }[];
  workOrder: { id: string; code: string; status: string; qty?: string } | null;
  /** MAKE: the production customer its work order gets; BUY: the customer who must supply the material (null = company) */
  customerCode?: string | null;
  customerName?: string | null;
};
type Requirement = { id: string; dueDate: string; qty: string; parentOrderId: string; parentItemCode: string; customerCode?: string | null };
type Supply = { kind: 'INBOUND' | 'WORK_ORDER'; reference: string; date: string; qty: string; ownerCode?: string | null };
type RunItem = {
  id: string;
  itemId: string;
  itemCode: string;
  itemName: string;
  itemType: string;
  uomCode: string;
  kind: 'MAKE' | 'BUY';
  level: number;
  onHand: string;
  committed: string;
  plannedWorkOrderNeed: string;
  safetyStock: string | null;
  leadTimeDays: number | null;
  warnings: string[];
  requirements: Requirement[];
  supplies: Supply[];
  orders: Order[];
};
type Run = RunRow & { items: RunItem[]; releasable: boolean };

const warnings = (tx: PlanningTexts): Record<string, string> => ({
  LATE_START: tx.lateStart,
  LEAD_TIME_NOT_CONFIGURED: tx.leadTimeMissing,
  NO_BOM: tx.noBom,
  UOM_CONVERSION_MISSING: tx.conversionMissing,
  LEFTOVER_MISSING: tx.leftoverMissing,
});
const BASE = '/ppic/mrp';

export const mrpRuns = (tx: PlanningTexts): MasterResource<RunRow> => ({
  id: 'mrp',
  resource: 'planning.mrp_runs',
  permission: { view: 'planning.mrp.view', create: 'planning.mrp.create', label: tx.runsNoun },
  noCreate: true,
  title: tx.mrpResults,
  itemLabel: tx.runs,
  singular: tx.runOne,
  searchPlaceholder: tx.searchRun,
  rowLabel: (r) => r.code,
  openHref: (r) => `${BASE}?run=${r.id}`,
  defaultSort: [{ id: 'createdAt', desc: true }],
  filters: [PLANT_FILTER],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'code', header: tx.mrpRun, lead: true, sortable: true, cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
    {
      id: 'mpsNo',
      header: tx.fromMps,
      cell: (r) => <span className="font-mono">{r.mpsNo}</span>,
      sub: (r) => `${formatDay(r.horizonStart)} – ${formatDay(r.horizonEnd)}`,
    },
    { id: 'plannedOrderCount', header: tx.plannedWorkOrders, numeric: true, cell: (r) => String(r.plannedOrderCount) },
    { id: 'shortItemCount', header: tx.materialsShort, numeric: true, cell: (r) => String(r.shortItemCount), sub: (r) => tx.linesCount(r.shortageCount) },
    { id: 'createdAt', header: tx.run, sortable: true, cell: (r) => when(r.createdAt) },
    { id: 'createdByName', header: tx.runBy, cell: (r) => r.createdByName ?? '—' },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('MRP is run from an approved MPS.')),
  update: () => Promise.reject(new Error('An MRP run is a snapshot.')),
  readOnly: () => tx.snapshot,
});

/** PPIC → MRP Results: the runs, or one run's page with `?run=<id>`. */
export function MrpScreen() {
  const run = useSearchParams()?.get('run');
  return run ? <RunPage id={run} /> : <TextScreen texts={planningText} config={mrpRuns} />;
}

function RunPage({ id }: { id: string }) {
  const tx = useText(planningText);
  const me = useMe();
  const canView = (me.data?.permissions ?? []).includes('planning.mrp.view');
  const canRelease = (me.data?.permissions ?? []).includes('planning.planned_order_release.post');
  const router = useRouter();
  const client = useQueryClient();
  const [picked, setPicked] = React.useState<string[]>([]);
  const [confirming, setConfirming] = React.useState(false);
  const [notice, setNotice] = React.useState<string | null>(null);
  const query = useQuery({
    queryKey: ['master', 'planning.mrp_runs', 'one', id],
    queryFn: async () => (await call(() => api.GET('/planning/mrp-runs/{run}', { params: { path: { run: id } } }))) as unknown as { data: Run },
    enabled: canView,
    retry: false,
  });
  const r = query.data?.data;

  if (me.isPending || (canView && query.isPending)) return <LoadingState title={tx.loadingRun} />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.mrpDenied} description={tx.mrpDeniedNote} />
      </div>
    );
  }
  if (!r) {
    return (
      <div className="p-6 max-md:p-4">
        {query.error instanceof ApiError && [403, 404].includes(query.error.status) ? (
          <EmptyState
            title={tx.runNotFound}
            action={
              <Button size="sm" onClick={() => router.push(BASE)}>
                {tx.backToRuns}
              </Button>
            }
          />
        ) : (
          <ErrorState
            title={tx.runNotLoaded}
            description={tx.checkConnection}
            action={
              <Button size="sm" onClick={() => void query.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const make = r.items.flatMap((i) => i.orders.filter((o) => o.kind === 'MAKE').map((o) => ({ item: i, order: o })));
  const buy = r.items.flatMap((i) => i.orders.filter((o) => o.kind === 'BUY').map((o) => ({ item: i, order: o })));
  // a column of their own, only where a part has several
  const withStages = make.some(({ order }) => (order.stages ?? []).length > 1);
  const releasing = canRelease && r.releasable;
  const open = make.filter(({ order }) => order.workOrder === null).map(({ order }) => order.id);
  const toggle = (orderId: string) => setPicked(picked.includes(orderId) ? picked.filter((x) => x !== orderId) : [...picked, orderId]);
  const release = async () => {
    try {
      const result = (await call(() =>
        api.POST('/planning/mrp-runs/{run}/actions/release', { params: { path: { run: id } }, body: { orderIds: picked } }),
      )) as unknown as { data: Run };
      const codes = result.data.items.flatMap((i) => i.orders.filter((o) => picked.includes(o.id) && o.workOrder).map((o) => o.workOrder!.code));
      setPicked([]);
      setNotice(tx.workOrdersDrafted(codes.length, codes.join(', ')));
      void client.invalidateQueries({ queryKey: ['master'] });
    } catch (e) {
      throw new Error(failureMessage(e, tx.notReleased));
    }
  };
  const requirementById = new Map(r.items.flatMap((i) => i.requirements.map((q) => [q.id, q] as const)));
  const covers = (o: Order) =>
    o.pegs.map((p) => {
      const q = p.requirementId ? requirementById.get(p.requirementId) : undefined;
      return q ? `${q.parentItemCode} · ${formatDay(q.dueDate)} · ${p.qty}` : tx.safetyStockPeg(p.qty);
    });

  return (
    <EnterprisePage
      title={r.code}
      description={tx.runSummary(
        r.plantCode,
        r.mpsNo,
        formatDay(r.horizonStart),
        formatDay(r.horizonEnd),
        when(r.createdAt),
        r.createdByName ? tx.byName(r.createdByName) : '',
      )}
      meta={
        r.mpsStatus === 'APPROVED' ? <Badge tone="success">{tx.fromApprovedMps}</Badge> : <Badge tone="neutral">{labelOf(tx.mpsStatuses, r.mpsStatus)}</Badge>
      }
      actions={
        <div className="flex flex-wrap gap-2">
          <Button onClick={() => router.push(BASE)}>
            <ArrowLeft aria-hidden="true" className="size-4" />
            {tx.allRuns}
          </Button>
          <Button onClick={() => router.push(`/ppic/mps?version=${r.mpsVersionId}`)}>{tx.openMps}</Button>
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
      {!r.releasable ? (
        <InlineAlert tone="info" title={tx.notCurrentPlan} className="mb-4">
          {tx.notCurrentNote}
        </InlineAlert>
      ) : null}
      <Card>
        <CardHeader>
          <CardTitle>{tx.shortagesTitle(buy.length)}</CardTitle>
        </CardHeader>
        <CardContent>
          {buy.length === 0 ? (
            <p className="m-0 text-ink-2">{tx.allCovered}</p>
          ) : (
            <div className="overflow-x-auto" tabIndex={0} role="region" aria-label={tx.shortagesTable}>
              <table className="w-full border-collapse text-[13.5px]" aria-label={tx.shortages}>
                <thead>
                  <tr className="border-b border-line text-left text-ink-2">
                    <th className="px-2 py-2 font-medium">{tx.material}</th>
                    <th className="px-2 py-2 font-medium">{tx.action}</th>
                    <th className="px-2 py-2 font-medium">{tx.customer}</th>
                    <th className="px-2 py-2 text-right font-medium">{tx.short}</th>
                    <th className="px-2 py-2 font-medium">{tx.neededOn}</th>
                    <th className="px-2 py-2 font-medium">{tx.orderBy}</th>
                    <th className="px-2 py-2 font-medium">{tx.forWhat}</th>
                    <th className="px-2 py-2 font-medium">{tx.notes}</th>
                  </tr>
                </thead>
                <tbody>
                  {buy.map(({ item, order }) => (
                    <tr key={order.id} className="border-b border-line align-top">
                      <td className="px-2 py-2">
                        <span className="font-mono">{item.itemCode}</span> <span className="text-ink-2">· {item.itemName}</span>
                      </td>
                      <td className="px-2 py-2">
                        {order.customerCode ? <Badge tone="warning">{tx.customerToSupply}</Badge> : <Badge tone="info">{tx.companyToBuy}</Badge>}
                      </td>
                      <td className="px-2 py-2 font-mono" title={order.customerName ?? undefined}>
                        {order.customerCode ?? '—'}
                      </td>
                      <td className="px-2 py-2 text-right font-semibold tabular-nums">{formatQty(order.qty, item.uomCode)}</td>
                      <td className="px-2 py-2 tabular-nums">{formatDay(order.dueDate)}</td>
                      <td className="px-2 py-2 tabular-nums">
                        {item.leadTimeDays === null ? <Badge tone="neutral">{tx.notConfigured}</Badge> : formatDay(order.startDate)}
                      </td>
                      <td className="px-2 py-2 text-[12.5px]">
                        {covers(order).map((c, i) => (
                          <span key={i} className="block">
                            {c}
                          </span>
                        ))}
                      </td>
                      <td className="px-2 py-2">
                        <div className="flex flex-wrap gap-1">
                          {order.warnings
                            .filter((w) => w !== 'LEAD_TIME_NOT_CONFIGURED')
                            .map((w) => (
                              <Badge key={w} tone={w === 'LATE_START' ? 'danger' : 'warning'}>
                                {w === 'LATE_START' ? tx.orderDatePassed : labelOf(warnings(tx), w)}
                              </Badge>
                            ))}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <p className="mt-3 mb-0 text-[13px] text-ink-2">{tx.shortFormula}</p>
        </CardContent>
      </Card>

      <Card className="mt-4">
        <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
          <CardTitle>{tx.plannedTitle(make.length)}</CardTitle>
          {releasing ? (
            <Button variant="primary" size="sm" disabled={picked.length === 0} onClick={() => setConfirming(true)}>
              {tx.releaseToWo}
              {picked.length > 0 ? ` (${picked.length})` : ''}
            </Button>
          ) : null}
        </CardHeader>
        <CardContent>
          {make.length === 0 ? (
            <p className="m-0 text-ink-2">{tx.noPlanned}</p>
          ) : (
            <div className="overflow-x-auto" tabIndex={0} role="region" aria-label={tx.plannedTable}>
              <table className="w-full border-collapse text-[13.5px]" aria-label={tx.plannedWorkOrders}>
                <thead>
                  <tr className="border-b border-line text-left text-ink-2">
                    {releasing ? (
                      <th className="w-8 px-2 py-2">
                        <Checkbox
                          aria-label={tx.selectAllPlanned}
                          checked={open.length > 0 && picked.length === open.length}
                          indeterminate={picked.length > 0 && picked.length < open.length}
                          disabled={open.length === 0}
                          onChange={() => setPicked(picked.length === open.length ? [] : open)}
                        />
                      </th>
                    ) : null}
                    <th className="px-2 py-2 font-medium">{tx.item}</th>
                    <th className="px-2 py-2 font-medium">{tx.customer}</th>
                    <th className="px-2 py-2 text-right font-medium">{tx.quantity}</th>
                    {withStages ? <th className="px-2 py-2 font-medium">{tx.processes}</th> : null}
                    <th className="px-2 py-2 font-medium">{tx.due}</th>
                    <th className="px-2 py-2 font-medium">{tx.start}</th>
                    <th className="px-2 py-2 font-medium">{tx.from}</th>
                    <th className="px-2 py-2 font-medium">{tx.workOrder}</th>
                    <th className="px-2 py-2 font-medium">{tx.notes}</th>
                  </tr>
                </thead>
                <tbody>
                  {make.map(({ item, order }) => (
                    <tr key={order.id} className="border-b border-line align-top">
                      {releasing ? (
                        <td className="px-2 py-2">
                          <Checkbox
                            aria-label={tx.selectPlanned(item.itemCode, order.qty, formatDay(order.dueDate))}
                            checked={picked.includes(order.id)}
                            disabled={order.workOrder !== null}
                            onChange={() => toggle(order.id)}
                          />
                        </td>
                      ) : null}
                      <td className="px-2 py-2">
                        <span className="font-mono">{item.itemCode}</span> <span className="text-ink-2">· {labelOf(tx.itemTypes, item.itemType)}</span>
                      </td>
                      <td className="px-2 py-2 font-mono" title={order.customerName ?? undefined}>
                        {order.customerCode ?? tx.company}
                      </td>
                      <td className="px-2 py-2 text-right font-semibold tabular-nums">
                        {formatQty(order.qty, item.uomCode)}
                        {order.pairedWorkload ? (
                          <span className="block text-ink-2">
                            {tx.pairedWith(
                              order.pairedWorkload.pairedItemCode,
                              tx.cycles(order.pairedWorkload.sheets, order.pairedWorkload.cycleUnit === 'STROKE'),
                              order.pairedWorkload.runHours,
                              order.pairedWorkload.setupMinutes,
                            )}
                          </span>
                        ) : null}
                      </td>
                      {withStages ? (
                        <td className="px-2 py-2 text-[12.5px] tabular-nums">
                          {(order.stages ?? []).length > 1
                            ? order.stages!.map((x) => (
                                <span key={x.no} className="block text-[12.5px] whitespace-nowrap">
                                  {tx.stageOf(x.outputItemCode ?? item.itemCode, formatQty(x.plannedQty, item.uomCode))}
                                  {Number(x.fromStockQty) > 0 ? ` · ${tx.stageFromRack(formatQty(x.fromStockQty, item.uomCode))}` : ''}
                                </span>
                              ))
                            : null}
                        </td>
                      ) : null}
                      <td className="px-2 py-2 tabular-nums">
                        {formatDay(order.dueDate)} <span className="text-ink-2">W{isoWeek(order.weekStart)}</span>
                      </td>
                      <td className="px-2 py-2 tabular-nums">{formatDay(order.startDate)}</td>
                      <td className="px-2 py-2 text-[12.5px]">
                        {order.source === 'MPS'
                          ? 'MPS'
                          : covers(order).map((c, i) => (
                              <span key={i} className="block">
                                {c}
                              </span>
                            ))}
                        {order.bomVersionNo !== null ? <span className="block text-ink-2">BOM v{order.bomVersionNo}</span> : null}
                      </td>
                      <td className="px-2 py-2">
                        {order.workOrder ? (
                          <>
                            <a className="font-mono text-link" href={`/ppic/work-orders?order=${order.workOrder.id}`}>
                              {order.workOrder.code}
                            </a>
                            {order.workOrder.qty && Number(order.workOrder.qty) !== Number(order.qty) ? (
                              <span className="block font-sans text-[12.5px] text-ink-2 tabular-nums">
                                {tx.woQuantity(formatQty(order.workOrder.qty, item.uomCode))}
                              </span>
                            ) : null}
                          </>
                        ) : (
                          <span className="text-ink-2">—</span>
                        )}
                      </td>
                      <td className="px-2 py-2">
                        <div className="flex flex-wrap gap-1">
                          {order.warnings.map((w) => (
                            <Badge key={w} tone={w === 'LATE_START' || w === 'NO_BOM' ? 'danger' : 'warning'}>
                              {labelOf(warnings(tx), w)}
                            </Badge>
                          ))}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <p className="mt-3 mb-0 text-[13px] text-ink-2">{tx.plannedNote}</p>
        </CardContent>
      </Card>

      <Card className="mt-4">
        <CardHeader>
          <CardTitle>{tx.perItem}</CardTitle>
        </CardHeader>
        <CardContent>
          <div className="overflow-x-auto" tabIndex={0} role="region" aria-label={tx.itemsTable}>
            <table className="w-full border-collapse text-[13.5px]" aria-label={tx.itemsOfRun}>
              <thead>
                <tr className="border-b border-line text-left text-ink-2">
                  <th className="px-2 py-2 font-medium">{tx.item}</th>
                  <th className="px-2 py-2 text-right font-medium">{tx.level}</th>
                  <th className="px-2 py-2 text-right font-medium">{tx.needed}</th>
                  <th className="px-2 py-2 text-right font-medium">{tx.onHand}</th>
                  <th className="px-2 py-2 text-right font-medium">{tx.forReleased}</th>
                  <th className="px-2 py-2 text-right font-medium">{tx.forPlanWos}</th>
                  <th className="px-2 py-2 text-right font-medium">{tx.incoming}</th>
                  <th className="px-2 py-2 text-right font-medium">{tx.safetyStock}</th>
                  <th className="px-2 py-2 text-right font-medium">{tx.leadTime}</th>
                </tr>
              </thead>
              <tbody>
                {r.items.map((i) => (
                  <tr key={i.id} className="border-b border-line">
                    <td className="px-2 py-2">
                      <span className="font-mono">{i.itemCode}</span> <span className="text-ink-2">· {labelOf(tx.itemTypes, i.itemType)}</span>
                      {i.warnings.map((w) => (
                        <Badge key={w} tone="warning" className="ml-1">
                          {w === 'UOM_CONVERSION_MISSING' ? tx.notNetted : labelOf(warnings(tx), w)}
                        </Badge>
                      ))}
                    </td>
                    <td className="px-2 py-2 text-right tabular-nums">{i.level}</td>
                    <td className="px-2 py-2 text-right tabular-nums">{sum(i.requirements.map((q) => q.qty)) || '—'}</td>
                    <td className="px-2 py-2 text-right tabular-nums">
                      {i.onHand} {i.uomCode}
                    </td>
                    <td className="px-2 py-2 text-right tabular-nums">{i.committed}</td>
                    <td className="px-2 py-2 text-right tabular-nums">{Number(i.plannedWorkOrderNeed) === 0 ? '—' : i.plannedWorkOrderNeed}</td>
                    <td className="px-2 py-2 text-right tabular-nums">{sum(i.supplies.map((s) => s.qty)) || '—'}</td>
                    <td className="px-2 py-2 text-right tabular-nums">{i.safetyStock ?? <Badge tone="neutral">{tx.notConfigured}</Badge>}</td>
                    <td className="px-2 py-2 text-right tabular-nums">
                      {i.leadTimeDays === null ? <Badge tone="neutral">{tx.notConfigured}</Badge> : tx.workingDays(i.leadTimeDays)}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>
      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={tx.askReleasePlanned(picked.length)}
        description={tx.countsAsSupply}
        confirmLabel={tx.releaseToWo}
        onConfirm={release}
      />
    </EnterprisePage>
  );
}

/** Sum of decimal strings for display (6 decimals at most). */
function sum(values: string[]): string {
  if (values.length === 0) return '';
  const total = values.reduce((acc, v) => acc + BigInt(Math.round(Number(v) * 1e6)), 0n);
  return (Number(total) / 1e6).toLocaleString('en-US', { maximumFractionDigits: 6, useGrouping: false });
}
