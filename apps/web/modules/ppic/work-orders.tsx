'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Pencil } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import type { Option } from '@eora/features/data';
import { ConfirmDialog, DataTable, DomainStatusBadge, EnterprisePage, type EoraColumn } from '@eora/features/patterns';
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
  text,
  useLocale,
  useText,
} from '@eora/ui';
import { useSelfApproval } from '@/modules/admin/self-approval';
import { MasterEditor } from '@/modules/master/editor';
import { ReconciliationCard } from '@/modules/ppic/reconciliation-card';
import { useFormParam } from '@/modules/master/form-url';
import { MasterScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import type { FormValues, MasterResource } from '@/modules/master/types';
import { recordText } from '@/modules/master/text';
import { ApprovalPanel, when } from '@/modules/master/version-ui';
import { ApprovalNotice } from '@/components/approval-notice';
import { Quantity } from '@/components/quantity';
import { formatDay, formatNumber, formatQty } from '@/components/format';
import { serverReason } from './server-reasons';
import { planningText, type PlanningTexts } from './text';

/*
 * M4 step 2 (doc 33 §1.2, D-109, G-MPS-6, BR-PLN-01): PPIC → Work Orders on the live API. A planner drafts a manual WO for
 * a finished item with its planning-exception reason, optionally for a firm delivery, and asks for release; a second
 * person releases it (BOM and routing versions are copied onto the WO with its material lines) or returns it with a
 * reason. A WO is cancelled with a reason, never deleted.
 */

type Status = 'DRAFT' | 'SUBMITTED' | 'RELEASED' | 'IN_PROGRESS' | 'ON_HOLD' | 'PRODUCTION_COMPLETE' | 'CLOSED' | 'CANCELLED';

export type WorkOrderRow = {
  id: string;
  code: string;
  version: number;
  status: Status;
  plantId: string;
  plantCode: string;
  itemId: string;
  itemCode: string;
  itemName: string;
  qty: string;
  uomCode: string;
  dueDate: string;
  reasonCode: string;
  plannedFrom: string | null;
  note: string | null;
  scheduleLineId: string | null;
  salesOrderId: string | null;
  salesOrderCode: string | null;
  customerCode: string | null;
  productionCustomerId: string | null;
  scheduleDate: string | null;
  scheduleQty: string | null;
  bomVersionNo: number | null;
  routingCode: string | null;
  routingVersionNo: number | null;
  standardYield: string | null;
  createdAt: string;
  createdByName: string | null;
  submittedById: string | null;
  submittedByName: string | null;
  submittedAt: string | null;
  releasedByName: string | null;
  releasedAt: string | null;
  returnReason: string | null;
  cancelledByName: string | null;
  cancelReason: string | null;
};

type Material = {
  lineNo: number;
  itemId: string;
  itemCode: string;
  itemName: string;
  uomCode: string;
  grossQtyPer: string;
  requiredQty: string;
  /** Sheets only: pieces one sheet gives. */
  piecesPerSheet?: string | null;
  conversionProfileVersion: number | null;
  /** D-110: issued so far (less reversals) and still at the work centers (less returns). */
  issuedQty: string;
  atProductionQty: string;
  /** The unit issued and at-production quantities are in (the material's base unit; the ledger posts in it). */
  baseUomCode: string;
};

type CloseException = {
  id: string;
  status: 'SUBMITTED' | 'REJECTED' | 'POSTED' | 'REVERSED';
  docNo: string | null;
  reason: string;
  rejectReason: string | null;
  requestedById: string;
  requestedByName: string | null;
  decidedByName: string | null;
  at: string;
};

/** A counted process of a work order (D-173): its plan and what was posted; the first has none before it to wait for. */
type Stage = {
  id: string;
  no: number;
  processName: string;
  workCenterCode: string;
  outputItemCode: string | null;
  plannedQty: string;
  fromStockQty: string;
  goodQty: string;
  ngQty: string;
  atLineQty: string | null;
};

type WorkOrder = WorkOrderRow & {
  stages?: Stage[];
  pairedOutput?: { itemCode: string; pairsPerSheet: number } | null;
  materials: Material[];
  plantToday: string;
  /** D-117: what still keeps it open, what is left at production, who closed it, its latest close exception. */
  closeBlockers: string[];
  atProduction: { locationCode: string; itemCode: string; lotNo: string | null; qty: string; uomCode: string }[];
  closedAt: string | null;
  closedByName: string | null;
  closeException: CloseException | null;
};

const CLOSABLE: Status[] = ['RELEASED', 'IN_PROGRESS', 'ON_HOLD', 'PRODUCTION_COMPLETE'];

/** G-MPS-6 planning-exception reasons (D-109). */
const woReasons = (tx: PlanningTexts): Option[] => [
  { value: 'URGENT_ORDER', label: tx.urgentOrder },
  { value: 'NO_MPS_YET', label: tx.noMpsYet },
  { value: 'SAMPLE_TRIAL', label: tx.sampleTrial },
  { value: 'NG_REPLACEMENT', label: tx.ngReplacement },
  { value: 'OTHER', label: tx.otherExplain },
];
/** Reasons a work order shows but nobody chooses: made from the plan, by Generate SPK, or by a report of unplanned output (D-162). */
const madeBy = (tx: PlanningTexts): Option[] => [
  { value: 'PLANNED', label: tx.fromPlanMrp },
  { value: 'SPK', label: tx.generateSpk },
  { value: 'UNPLANNED', label: tx.unplannedOutput },
];
const allReasons = (tx: PlanningTexts) => [...woReasons(tx), ...madeBy(tx)];
const reason = (tx: PlanningTexts, code: string) => allReasons(tx).find((r) => r.value === code)?.label ?? code;
const statusOptions = (tx: PlanningTexts): Option[] => [
  { value: 'DRAFT', label: tx.draft },
  { value: 'SUBMITTED', label: tx.waitingRelease },
  { value: 'RELEASED', label: tx.released },
  { value: 'IN_PROGRESS', label: tx.inProduction },
  { value: 'CANCELLED', label: tx.cancelled },
];
const ifMatch = (version: number) => ({ 'If-Match': `"${version}"` });
/** Said when the server made the quantity larger so that its sheets are whole (D-174). */
const wholeSheets = (tx: PlanningTexts, asked: string, made: string, uom: string) =>
  Number(made) > Number(asked) ? tx.madeForSheets(formatQty(asked, uom), formatQty(made, uom)) : null;
/** The page of a work order; `asked` only when it makes more than was asked for. */
export const orderHref = (base: string, id: string, asked: string | undefined, made: string) =>
  `${base}?order=${id}${asked && Number(made) > Number(asked) ? `&asked=${asked}` : ''}`;
const BLANK = { plantId: '', itemId: '', qty: '', dueDate: '', reasonCode: '', note: '', scheduleLineId: '', productionCustomerId: '' };

function fields(tx: PlanningTexts, minDate?: string): MasterResource<WorkOrderRow>['fields'] {
  return [
    { key: 'plantId', label: tx.plant, kind: 'select', required: true, options: 'plants', createOnly: true },
    {
      key: 'itemId',
      label: tx.item,
      kind: 'select',
      required: true,
      options: 'finishedItems',
      hint: tx.itemHint,
    },
    {
      key: 'qty',
      label: tx.quantity,
      kind: 'number',
      required: true,
      decimals: 6,
      positive: true,
      hint: tx.qtyHint,
    },
    {
      key: 'dueDate',
      label: tx.dueDate,
      kind: 'date',
      required: true,
      // the plant's calendar day once the WO exists; on creation the plant is not chosen yet, so the server checks it
      ...(minDate ? { minDate } : {}),
      hint: tx.dueHint,
    },
    {
      key: 'productionCustomerId',
      label: tx.productionCustomer,
      kind: 'select',
      options: 'customers',
      hint: tx.productionCustomerHint,
    },
    { key: 'reasonCode', label: tx.reasonOutsideMps, kind: 'select', required: true, options: woReasons(tx) },
    { key: 'note', label: tx.note, kind: 'text', maxLength: 500, hint: tx.noteHint },
    {
      key: 'scheduleLineId',
      label: tx.forDeliveryOptional,
      kind: 'select',
      options: 'firmDeliveries',
      hint: tx.forDeliveryHint,
    },
  ];
}

function workOrders(tx: PlanningTexts, base: string): MasterResource<WorkOrderRow> {
  return {
    id: 'work-orders',
    resource: 'planning.work_orders',
    permission: { view: 'planning.wo.view', create: 'planning.wo.create', label: tx.workOrdersNoun, alsoView: ['planning.wo.approve'] },
    title: tx.workOrders,
    // A18 (D-166): many work orders at once; the Supervisor in single-operator mode asks and releases in one step (D-167)
    bulk: {
      noun: tx.workOrdersNoun,
      actions: [
        { action: 'submit', label: tx.askForRelease, statuses: ['DRAFT'], permission: 'planning.wo.submit' },
        { action: 'submit_release', label: tx.askAndRelease, statuses: ['DRAFT'], permission: 'planning.wo.approve', selfApproval: true },
        { action: 'release', label: tx.release, statuses: ['SUBMITTED'], permission: 'planning.wo.approve' },
        { action: 'return', label: tx.returnIt, statuses: ['SUBMITTED'], permission: 'planning.wo.approve', reason: true },
        { action: 'cancel', label: tx.cancel, statuses: ['DRAFT', 'SUBMITTED'], permission: 'planning.wo.create', reason: true, danger: true },
      ],
    },
    itemLabel: tx.workOrdersNoun,
    singular: tx.workOrderOne,
    createLabel: tx.newWorkOrder,
    searchPlaceholder: tx.searchWorkOrder,
    rowLabel: (r) => `${r.code} ${r.itemCode}`,
    openHref: (r) => orderHref(base, r.id, (r as { asked?: string }).asked, r.qty),
    defaultSort: [{ id: 'createdAt', desc: true }],
    filters: [
      PLANT_FILTER,
      { key: 'status', type: 'multiselect', source: 'static', label: tx.status, options: statusOptions(tx) },
      { key: 'reasonCode', type: 'multiselect', source: 'static', label: tx.reason, options: allReasons(tx) },
    ],
    filterPermissions: { plantId: 'master.org.view' },
    columns: [
      { id: 'code', header: tx.workOrder, lead: true, sortable: true, cell: (r) => <span className="font-mono">{r.code}</span> },
      { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
      { id: 'itemName', header: tx.itemName, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName ?? undefined },
      { id: 'itemCode', header: tx.itemCode, sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
      { id: 'qty', header: tx.quantity, numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
      { id: 'dueDate', header: tx.due, sortable: true, cell: (r) => formatDay(r.dueDate) },
      {
        id: 'salesOrderCode',
        header: tx.forDelivery,
        cell: (r) => r.salesOrderCode ?? '—',
      },
      { id: 'customerCode', header: tx.customer, cell: (r) => r.customerCode ?? '—' },
      { id: 'scheduleDate', header: tx.deliveryDate, cell: (r) => (r.scheduleDate ? formatDay(r.scheduleDate) : '—') },
      { id: 'reasonCode', header: tx.reason, cell: (r) => reason(tx, r.reasonCode) },
      {
        id: 'status',
        header: tx.status,
        sortable: true,
        cell: (r) => (
          <DomainStatusBadge
            domain="document"
            status={r.status === 'SUBMITTED' || r.status === 'RELEASED' || r.status === 'IN_PROGRESS' || r.status === 'CANCELLED' ? r.status : 'DRAFT'}
          />
        ),
      },
    ],
    fields: fields(tx),
    blank: BLANK,
    toForm: () => BLANK,
    check: async (v): Promise<Record<string, string>> => (v.reasonCode === 'OTHER' && (v.note ?? '').trim().length < 3 ? { note: tx.explainOther } : {}),
    savedMessage: (result) => tx.drafted((result as { data: WorkOrderRow }).data.code),
    create: async (v) => {
      const { data } = (await call(() =>
        api.POST('/planning/work-orders', {
          body: {
            plantId: v.plantId!,
            itemId: v.itemId!,
            qty: v.qty!,
            dueDate: v.dueDate!,
            reasonCode: v.reasonCode as 'URGENT_ORDER' | 'NO_MPS_YET' | 'SAMPLE_TRIAL' | 'NG_REPLACEMENT' | 'OTHER',
            note: v.note || null,
            scheduleLineId: v.scheduleLineId || null,
            productionCustomerId: v.productionCustomerId || null,
          },
        }),
      )) as unknown as { data: WorkOrderRow };
      // its page tells when it was made larger than asked
      return { data: { ...data, asked: v.qty } };
    },
    update: () => Promise.reject(new Error('A work order is changed on its own page.')),
  };
}

/** PPIC → Work Orders: the list, or one WO's page with `?order=<id>`. */
export function WorkOrdersScreen({ base }: { base: string }) {
  const order = useSearchParams()?.get('order');
  const tx = useText(planningText);
  const config = React.useMemo(() => workOrders(tx, base), [tx, base]);
  return order ? <WorkOrderPage key={order} id={order} base={base} /> : <MasterScreen config={config} />;
}

function WorkOrderPage({ id, base }: { id: string; base: string }) {
  const tx = useText(planningText);
  const locale = useLocale();
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('planning.wo.view') || permissions.includes('planning.wo.approve');
  const canCreate = permissions.includes('planning.wo.create');
  const canSubmit = permissions.includes('planning.wo.submit');
  const canPost = permissions.includes('planning.wo.post');
  const canApprove = permissions.includes('planning.wo.approve');
  const canIssue = permissions.includes('materials.issue.post') && permissions.includes('materials.issue.create');
  const canRun = permissions.includes('production.run.post');
  const canAskException = permissions.includes('planning.wo_close_exception.request_correction');
  const canDecideException = permissions.includes('planning.wo_close_exception.approve');
  const router = useRouter();
  const client = useQueryClient();
  const [notice, setNotice] = React.useState<string | null>(null);
  // came from Daily Recovery, which asked for this many
  const askedFor = useSearchParams()?.get('asked') ?? '';
  // asked but not released (Ask and release): the order waits, and the reason is shown as a warning
  const [held, setHeld] = React.useState<string | null>(null);
  // editing the draft has its own address (`?form=edit`, D-140): reloadable, shareable, closed by the browser's Back
  const formUrl = useFormParam();
  const editing = formUrl.form === 'edit';
  const [ask, setAsk] = React.useState<null | 'submit' | 'both' | 'withdraw' | 'release' | 'return' | 'cancel' | 'close' | 'exception'>(null);
  // D-167: the Supervisor in single-operator mode releases their own work order, in one step if they like (S-3)
  const own = useSelfApproval();
  // one key per exception request and approval attempt: a retry replays instead of asking or posting twice (ADR-0014)
  const exceptionKey = React.useRef(`wcx-${crypto.randomUUID()}`);

  const order = useQuery({
    queryKey: ['master', 'planning.work_orders', 'one', id],
    queryFn: async () => (await call(() => api.GET('/planning/work-orders/{order}', { params: { path: { order: id } } }))) as unknown as { data: WorkOrder },
    enabled: canView,
    retry: false,
  });
  const o = order.data?.data;
  const changed = (message: string) => {
    setNotice(message);
    setHeld(null);
    void client.invalidateQueries({ queryKey: ['master'] });
  };

  if (me.isPending || (canView && order.isPending)) return <LoadingState title={tx.loadingWorkOrder} />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.denied} description={tx.deniedNote} />
      </div>
    );
  }
  if (!o) {
    const missing = order.error instanceof ApiError && order.error.status === 404;
    return (
      <div className="p-6 max-md:p-4">
        {missing ? (
          <EmptyState
            title={tx.notFound}
            action={
              <Button size="sm" onClick={() => router.push(base)}>
                {tx.backToWorkOrders}
              </Button>
            }
          />
        ) : (
          <ErrorState
            title={tx.notLoaded}
            description={tx.checkConnection}
            action={
              <Button size="sm" onClick={() => void order.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const mine = me.data?.user.id === o.submittedById;
  // the dialog shows the server's explanation (e.g. which master is missing), not only its title
  const act = (action: 'submit' | 'withdraw' | 'release' | 'return' | 'cancel' | 'close', body?: { reason: string }, version = o.version) =>
    call(() =>
      api.POST(`/planning/work-orders/{order}/actions/${action}` as '/planning/work-orders/{order}/actions/submit', {
        params: { path: { order: id } },
        headers: ifMatch(version),
        ...(body ? { body: body as never } : {}),
      }),
    ).catch((e: unknown) => {
      throw new Error(failureMessage(e, tx.couldNotChange));
    });
  const editConfig: MasterResource<WorkOrderRow> = {
    ...workOrders(tx, base),
    // a work order from the plan keeps its item and has no planning-exception reason (D-125)
    fields: fields(tx, o.plantToday).filter((f) => !f.createOnly && !(o.plannedFrom && (f.key === 'itemId' || f.key === 'reasonCode'))),
    drawerTitle: () => tx.editCode(o.code),
    savedMessage: (result) => {
      const { data, asked } = result as { data: WorkOrderRow; asked: string };
      return [tx.savedCode(data.code), wholeSheets(tx, asked, data.qty, data.uomCode)].filter(Boolean).join('. ');
    },
    update: async (_row: WorkOrderRow, v: FormValues) => ({
      asked: v.qty!,
      ...((await call(() =>
        api.PATCH('/planning/work-orders/{order}', {
          params: { path: { order: id } },
          headers: ifMatch(o.version),
          body: {
            ...(o.plannedFrom
              ? {}
              : { itemId: v.itemId!, reasonCode: v.reasonCode as 'URGENT_ORDER' | 'NO_MPS_YET' | 'SAMPLE_TRIAL' | 'NG_REPLACEMENT' | 'OTHER' }),
            qty: v.qty!,
            dueDate: v.dueDate!,
            note: v.note || null,
            scheduleLineId: v.scheduleLineId || null,
            productionCustomerId: v.productionCustomerId || null,
          },
        }),
      )) as object),
    }),
    toForm: (r) => ({
      plantId: r.plantId,
      itemId: r.itemId,
      qty: r.qty,
      dueDate: r.dueDate,
      reasonCode: r.reasonCode,
      note: r.note ?? '',
      scheduleLineId: r.scheduleLineId ?? '',
      productionCustomerId: r.productionCustomerId ?? '',
    }),
  };

  const facts: { label: string; value: React.ReactNode }[] = [
    { label: tx.item, value: `${o.itemCode} · ${o.itemName}` },
    { label: tx.productionCustomer, value: o.customerCode ?? tx.noneCompanyOnly },
    { label: tx.quantity, value: <span className="font-semibold tabular-nums">{`${formatQty(o.qty, o.uomCode)}`}</span> },
    ...(o.pairedOutput
      ? [{ label: tx.pairedOutput, value: tx.pairedQty(formatQty(o.qty, o.uomCode), o.pairedOutput.itemCode, o.pairedOutput.pairsPerSheet) }]
      : []),
    { label: tx.due, value: formatDay(o.dueDate) },
    { label: tx.plant, value: o.plantCode },
    { label: tx.reason, value: o.plannedFrom ? tx.fromPlan(o.plannedFrom) : reason(tx, o.reasonCode) },
    { label: tx.note, value: o.note ?? '—' },
    {
      label: tx.forDelivery,
      value: o.salesOrderCode ? `${o.salesOrderCode} · ${o.customerCode} · ${formatDay(o.scheduleDate)} · ${formatQty(o.scheduleQty, o.uomCode)}` : '—',
    },
    { label: tx.created, value: `${when(o.createdAt)}${o.createdByName ? ` · ${o.createdByName}` : ''}` },
    ...(o.submittedAt ? [{ label: tx.releaseAsked, value: `${when(o.submittedAt)}${o.submittedByName ? ` · ${o.submittedByName}` : ''}` }] : []),
    ...(o.releasedAt ? [{ label: tx.released, value: `${when(o.releasedAt)}${o.releasedByName ? ` · ${o.releasedByName}` : ''}` }] : []),
    ...(o.releasedAt
      ? [
          {
            label: tx.copiedAtRelease,
            value: tx.bomAndRouting(
              String(o.bomVersionNo),
              o.routingCode ?? '—',
              String(o.routingVersionNo),
              o.standardYield ? tx.standardYield(o.standardYield) : '',
            ),
          },
        ]
      : []),
    ...(o.status === 'CANCELLED' ? [{ label: tx.cancelledBecause, value: o.cancelReason ?? '—' }] : []),
    ...(o.closedAt ? [{ label: tx.closed, value: `${when(o.closedAt)}${o.closedByName ? ` · ${o.closedByName}` : ''}` }] : []),
  ];
  const materialColumns: EoraColumn<Material>[] = [
    { id: 'itemName', header: tx.materialName, lead: true, textCol: true, cell: (m) => m.itemName, title: (m) => m.itemName ?? undefined },
    { id: 'itemCode', header: tx.materialCode, cell: (m) => <span className="font-mono">{m.itemCode}</span> },
    { id: 'grossQtyPer', header: tx.perPiece, numeric: true, cell: (m) => <Quantity value={m.grossQtyPer} uom={m.uomCode} /> },
    { id: 'requiredQty', header: tx.required, numeric: true, critical: true, cell: (m) => <Quantity value={m.requiredQty} uom={m.uomCode} /> },
    ...(o.materials.some((m) => m.piecesPerSheet)
      ? [
          {
            id: 'piecesPerSheet',
            header: tx.piecesPerSheet,
            numeric: true,
            cell: (m: Material) => (m.piecesPerSheet ? formatNumber(m.piecesPerSheet, 'PCS') : '—'),
          },
        ]
      : []),
    { id: 'issuedQty', header: tx.issued, numeric: true, cell: (m) => <Quantity value={m.issuedQty} uom={m.baseUomCode} /> },
    { id: 'atProductionQty', header: tx.atProduction, numeric: true, cell: (m) => <Quantity value={m.atProductionQty} uom={m.baseUomCode} /> },
    { id: 'conversionProfileVersion', header: tx.conversionProfile, cell: (m) => (m.conversionProfileVersion ? `v${m.conversionProfileVersion}` : '—') },
  ];
  // the leftover column only for an order that uses some
  const stages = o.stages ?? [];
  const stageColumns: EoraColumn<Stage>[] = [
    { id: 'processName', header: tx.process, lead: true, cell: (x) => `${x.no}. ${x.processName}` },
    { id: 'workCenterCode', header: tx.workCenter, cell: (x) => x.workCenterCode },
    { id: 'plannedQty', header: tx.planned, numeric: true, critical: true, cell: (x) => <Quantity value={x.plannedQty} uom={o.uomCode} /> },
    { id: 'goodQty', header: tx.good, numeric: true, critical: true, cell: (x) => <Quantity value={x.goodQty} uom={o.uomCode} /> },
    { id: 'ngQty', header: 'NG', numeric: true, cell: (x) => <Quantity value={x.ngQty} uom={o.uomCode} /> },
    ...(stages.some((x) => Number(x.fromStockQty) > 0)
      ? [{ id: 'fromStockQty', header: tx.fromLeftovers, numeric: true, cell: (x: Stage) => <Quantity value={x.fromStockQty} uom={o.uomCode} /> }]
      : []),
    { id: 'atLineQty', header: tx.waitingAtLine, numeric: true, cell: (x) => (x.atLineQty === null ? '—' : <Quantity value={x.atLineQty} uom={o.uomCode} />) },
    { id: 'outputItemCode', header: tx.makes, cell: (x) => <span className="font-mono">{x.outputItemCode ?? o.itemCode}</span> },
  ];
  const status =
    o.status === 'SUBMITTED' || o.status === 'RELEASED' || o.status === 'IN_PROGRESS' || o.status === 'CANCELLED' || o.status === 'CLOSED' ? o.status : 'DRAFT';
  const closable = CLOSABLE.includes(o.status);
  const blockers = o.closeBlockers ?? [];
  const atProduction = o.atProduction ?? [];
  const exception = o.closeException ?? null;
  const pendingException = exception?.status === 'SUBMITTED';

  // editing the draft is a form page of its own (D-140); Back returns to this work order
  if (editing) {
    return (
      <MasterEditor
        mode="page"
        config={editConfig}
        row={o}
        canEdit={canCreate}
        back={{ label: tx.backTo(o.code), href: formUrl.closeHref }}
        onClose={formUrl.close}
        onSaved={(message) => {
          formUrl.close();
          changed(message);
        }}
      />
    );
  }

  return (
    <EnterprisePage
      title={o.code}
      description={tx.summary(o.itemCode, formatQty(o.qty, o.uomCode), formatDay(o.dueDate))}
      meta={<DomainStatusBadge domain="document" status={status} />}
      actions={
        <div className="flex flex-wrap gap-2">
          {/* back first, destructive next, the main action of the status last (D-154 U-7, U-8) */}
          <Button onClick={() => router.push(base)}>
            <ArrowLeft aria-hidden="true" className="size-4" />
            {tx.allWorkOrders}
          </Button>
          {((o.status === 'DRAFT' || o.status === 'SUBMITTED') && canCreate) || (o.status === 'RELEASED' && canPost) ? (
            <Button variant="danger-outline" onClick={() => setAsk('cancel')}>
              {tx.cancelWorkOrder}
            </Button>
          ) : null}
          {o.status === 'DRAFT' && canCreate ? (
            <Button onClick={() => formUrl.open('edit')}>
              <Pencil aria-hidden="true" className="size-4" />
              {tx.edit}
            </Button>
          ) : null}
          {o.status === 'SUBMITTED' && mine && canSubmit ? <Button onClick={() => setAsk('withdraw')}>{tx.withdrawRequest}</Button> : null}
          {o.status === 'SUBMITTED' && canApprove && !mine ? <Button onClick={() => setAsk('return')}>{tx.returnIt}</Button> : null}
          {(o.status === 'RELEASED' || o.status === 'IN_PROGRESS') && canRun ? (
            <Button onClick={() => router.push(`/production/runs?wo=${o.id}`)}>{tx.openRun}</Button>
          ) : null}
          {closable && canPost ? (
            <Button onClick={() => setAsk('close')} disabled={blockers.length > 0}>
              {tx.closeWorkOrder}
            </Button>
          ) : null}
          {o.status === 'DRAFT' && canSubmit && canApprove && own ? (
            <Button variant="primary" onClick={() => setAsk('both')}>
              {tx.askAndRelease}
            </Button>
          ) : null}
          {o.status === 'DRAFT' && canSubmit ? (
            <Button variant={canApprove && own ? 'secondary' : 'primary'} onClick={() => setAsk('submit')}>
              {tx.askForRelease}
            </Button>
          ) : null}
          {o.status === 'SUBMITTED' && canApprove && (!mine || own) ? (
            <Button variant="primary" onClick={() => setAsk('release')}>
              {tx.release}
            </Button>
          ) : null}
          {(o.status === 'RELEASED' || o.status === 'IN_PROGRESS') && canIssue ? (
            <Button variant="primary" onClick={() => router.push(`/materials/material-issue?wo=${o.id}`)}>
              {tx.issueMaterial}
            </Button>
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
      {o.status === 'DRAFT' && /^\d+(\.\d+)?$/.test(askedFor) && wholeSheets(tx, askedFor, o.qty, o.uomCode) ? (
        <InlineAlert tone="info" title={wholeSheets(tx, askedFor, o.qty, o.uomCode)} className="mb-4" />
      ) : null}
      {held ? (
        <InlineAlert tone="warning" title={tx.askedNotReleased} className="mb-4">
          {held}
        </InlineAlert>
      ) : null}
      {o.status === 'DRAFT' && o.returnReason ? (
        <InlineAlert tone="warning" title={tx.returnedForChanges} className="mb-4">
          {o.returnReason}
        </InlineAlert>
      ) : null}
      {o.status === 'SUBMITTED' && mine && !own ? (
        <InlineAlert tone="info" title={tx.youAsked} className="mb-4">
          {tx.anotherReleases}
        </InlineAlert>
      ) : null}
      <ApprovalNotice kind="work_order" id={o.id} waiting={o.status === 'SUBMITTED'} className="mb-4" />
      <div className="grid grid-cols-[minmax(0,1fr)_340px] items-start gap-4 max-lg:grid-cols-1">
        <div className="flex min-w-0 flex-col gap-4">
          {stages.length > 0 ? (
            <Card>
              <CardHeader>
                <CardTitle>{tx.processes}</CardTitle>
              </CardHeader>
              <CardContent>
                <DataTable
                  label={tx.processesOf(o.code)}
                  columns={stageColumns}
                  rows={stages}
                  getRowId={(x) => x.id}
                  rowLabel={(x) => x.processName}
                  status="ready"
                  sort={[]}
                  onSortChange={() => undefined}
                  empty={null}
                />
              </CardContent>
            </Card>
          ) : null}
          <Card>
            <CardHeader>
              <CardTitle>{tx.materials}</CardTitle>
            </CardHeader>
            <CardContent>
              {o.materials.length === 0 ? (
                <EmptyState title={tx.materialsAtRelease} />
              ) : (
                <DataTable
                  label={tx.materialsOf(o.code)}
                  columns={materialColumns}
                  rows={o.materials}
                  getRowId={(m) => String(m.lineNo)}
                  rowLabel={(m) => `${m.itemCode} ${m.requiredQty} ${m.uomCode}`}
                  status="ready"
                  sort={[]}
                  onSortChange={() => undefined}
                  empty={<EmptyState title={tx.noBomLines} />}
                />
              )}
            </CardContent>
          </Card>
        </div>
        <Card>
          <CardHeader>
            <CardTitle>{tx.workOrder}</CardTitle>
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

      {['IN_PROGRESS', 'ON_HOLD', 'PRODUCTION_COMPLETE', 'CLOSED'].includes(o.status) ? (
        <div className="mt-4 grid grid-cols-[minmax(0,1fr)_340px] gap-4 max-lg:grid-cols-1">
          <ReconciliationCard workOrderId={o.id} uomCode={o.uomCode} />
        </div>
      ) : null}

      {closable && (canPost || canAskException || canDecideException) ? (
        <div className="mt-4 grid grid-cols-[minmax(0,1fr)_340px] gap-4 max-lg:grid-cols-1">
          <Card>
            <CardHeader>
              <CardTitle>{tx.closing}</CardTitle>
            </CardHeader>
            <CardContent>
              {blockers.length === 0 ? (
                <p className="m-0 text-[13.5px] text-ink">{tx.nothingKeepsOpen}</p>
              ) : (
                <ul className="m-0 flex list-disc flex-col gap-1 pl-5 text-[13.5px] text-ink" aria-label={tx.whatKeepsOpen}>
                  {blockers.map((b) => (
                    <li key={b}>{serverReason(b, locale)}</li>
                  ))}
                </ul>
              )}
              {atProduction.length > 0 ? (
                <>
                  <h3 className="mt-4 mb-1 text-[13px] font-semibold text-ink">{tx.leftAtProduction}</h3>
                  <ul className="m-0 flex list-none flex-col gap-1 p-0 text-[13px] text-ink-2 tabular-nums">
                    {atProduction.map((m) => (
                      <li key={`${m.locationCode}|${m.itemCode}|${m.lotNo ?? ''}`}>
                        {m.locationCode} · <span className="font-mono text-ink">{m.itemCode}</span> · {m.lotNo ?? tx.noLot} · {formatQty(m.qty, m.uomCode)}
                      </li>
                    ))}
                  </ul>
                  <p className="m-0 mt-3 text-[13px] text-ink-2">{tx.returnOrException}</p>
                  {canAskException && !pendingException ? (
                    <div className="mt-3 flex justify-end">
                      <Button onClick={() => setAsk('exception')}>{tx.askException}</Button>
                    </div>
                  ) : null}
                </>
              ) : null}
              {exception?.status === 'REJECTED' ? (
                <InlineAlert tone="warning" title={tx.lastExceptionRejected} className="mt-4">
                  {exception.rejectReason ?? '—'}
                </InlineAlert>
              ) : null}
            </CardContent>
          </Card>
          {pendingException ? (
            <ApprovalPanel
              label={tx.exception}
              approval={{ kind: 'wo_close_exception', id: exception.id }}
              record={{ status: 'SUBMITTED', preparedByName: exception.requestedByName, approvedByName: null, approvedAt: null }}
              can={{ view: true, create: false, submit: false, approve: canDecideException && (me.data?.user.id !== exception.requestedById || own) }}
              approvedNote={tx.exceptionPosted}
              rejectNote={tx.exceptionRejectNote}
              act={async () => {
                const posted = await call(() =>
                  api.POST('/planning/wo-close-exceptions/{exception}/approve', {
                    params: { path: { exception: exception.id }, header: { 'Idempotency-Key': exceptionKey.current } },
                  }),
                );
                exceptionKey.current = `wcx-${crypto.randomUUID()}`;
                return posted;
              }}
              reject={(why) =>
                call(() =>
                  api.POST('/planning/wo-close-exceptions/{exception}/reject', { params: { path: { exception: exception.id } }, body: { reason: why } }),
                )
              }
              onDone={(message) => changed(message === text(recordText).words.approve.did(tx.exception) ? tx.exceptionApproved : message)}
            />
          ) : null}
        </div>
      ) : null}
      {pendingException ? (
        <InlineAlert tone="info" title={tx.exceptionWaits} className="mt-4">
          {exception.reason}
        </InlineAlert>
      ) : null}

      <ConfirmDialog
        open={ask === 'submit'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askReleaseOf(o.code)}
        description={tx.askReleaseNote}
        confirmLabel={tx.askForRelease}
        onConfirm={async () => {
          await act('submit');
          setAsk(null);
          changed(tx.releaseAskedFor(o.code));
        }}
      />
      <ConfirmDialog
        open={ask === 'both'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askBoth(o.code, formatQty(o.qty, o.uomCode), o.itemCode, formatDay(o.dueDate))}
        description={tx.askBothNote}
        confirmLabel={tx.askAndRelease}
        onConfirm={async () => {
          const asked = (await act('submit')) as { data: { version: number } };
          setAsk(null);
          try {
            await act('release', undefined, asked.data.version);
            changed(tx.releasedSelf(o.code));
          } catch (e) {
            changed(tx.releaseWasAsked(o.code));
            setHeld(e instanceof Error ? e.message : tx.tryRelease);
          }
        }}
      />
      <ConfirmDialog
        open={ask === 'withdraw'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askWithdraw(o.code)}
        description={tx.withdrawNote}
        confirmLabel={tx.withdrawRequest}
        onConfirm={async () => {
          await act('withdraw');
          setAsk(null);
          changed(tx.withdrawn);
        }}
      />
      <ConfirmDialog
        open={ask === 'release'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askReleaseNow(o.code, formatQty(o.qty, o.uomCode), o.itemCode, formatDay(o.dueDate))}
        description={tx.releaseNote}
        confirmLabel={tx.release}
        onConfirm={async () => {
          await act('release');
          setAsk(null);
          changed(tx.wasReleased(o.code));
        }}
      />
      <ConfirmDialog
        open={ask === 'return'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askReturnTo(o.code)}
        description={tx.returnNote}
        confirmLabel={tx.returnIt}
        reason={{ label: tx.reason, minLength: 3 }}
        onConfirm={async (why) => {
          await act('return', { reason: why ?? '' });
          setAsk(null);
          changed(tx.wasReturned(o.code));
        }}
      />
      <ConfirmDialog
        open={ask === 'close'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askClose(o.code)}
        description={tx.closeNote}
        confirmLabel={tx.closeWorkOrder}
        onConfirm={async () => {
          await act('close');
          setAsk(null);
          changed(tx.wasClosed(o.code));
        }}
      />
      <ConfirmDialog
        open={ask === 'exception'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askExceptionFor(o.code, atProduction.map((m) => `${m.itemCode} ${formatQty(m.qty, m.uomCode)}`).join(', '))}
        description={tx.nothingMovesYet}
        confirmLabel={tx.askException}
        reason={{ label: tx.reason, minLength: 3 }}
        onConfirm={async (why) => {
          await call(() =>
            api.POST('/planning/work-orders/{order}/close-exceptions', {
              params: { path: { order: id }, header: { 'Idempotency-Key': exceptionKey.current } },
              body: { reason: why ?? '', scrapLocationId: null },
            }),
          ).catch((e: unknown) => {
            throw new Error(failureMessage(e, tx.couldNotAskException));
          });
          exceptionKey.current = `wcx-${crypto.randomUUID()}`;
          setAsk(null);
          changed(tx.exceptionAsked);
        }}
      />
      <ConfirmDialog
        open={ask === 'cancel'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askCancel(o.code)}
        description={tx.cancelNote}
        confirmLabel={tx.cancelWorkOrder}
        tone="danger"
        reason={{ label: tx.reason, minLength: 3 }}
        onConfirm={async (why) => {
          await act('cancel', { reason: why ?? '' });
          setAsk(null);
          changed(tx.wasCancelled(o.code));
        }}
      />
    </EnterprisePage>
  );
}
