'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Pencil } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import type { Option } from '@eora/features/data';
import { ConfirmDialog, DataTable, DomainStatusBadge, EnterprisePage, type EoraColumn } from '@eora/features/patterns';
import { Button, Card, CardContent, CardHeader, CardTitle, EmptyState, ErrorState, InlineAlert, LoadingState, PermissionDeniedState } from '@eora/ui';
import { useSelfApproval } from '@/modules/admin/self-approval';
import { MasterEditor } from '@/modules/master/editor';
import { ReconciliationCard } from '@/modules/ppic/reconciliation-card';
import { useFormParam } from '@/modules/master/form-url';
import { MasterScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import type { FormValues, MasterResource } from '@/modules/master/types';
import { ApprovalPanel, when } from '@/modules/master/version-ui';
import { ApprovalNotice } from '@/components/approval-notice';
import { Quantity } from '@/components/quantity';
import { formatDay, formatQty } from '@/components/format';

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

type WorkOrder = WorkOrderRow & {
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
export const WO_REASONS: Option[] = [
  { value: 'URGENT_ORDER', label: 'Urgent customer order' },
  { value: 'NO_MPS_YET', label: 'No MPS yet' },
  { value: 'SAMPLE_TRIAL', label: 'Sample or trial' },
  { value: 'NG_REPLACEMENT', label: 'Replacement of NG output' },
  { value: 'OTHER', label: 'Other (explain in the note)' },
];
/** Reasons a work order shows but nobody chooses: made from the plan, by Generate SPK, or by a report of unplanned output (D-162). */
const MADE_BY: Option[] = [
  { value: 'PLANNED', label: 'From the plan (MRP)' },
  { value: 'SPK', label: 'Generate SPK' },
  { value: 'UNPLANNED', label: 'Unplanned output' },
];
const ALL_REASONS = [...WO_REASONS, ...MADE_BY];
const reason = (code: string) => ALL_REASONS.find((r) => r.value === code)?.label ?? code;
const STATUS_OPTIONS: Option[] = [
  { value: 'DRAFT', label: 'Draft' },
  { value: 'SUBMITTED', label: 'Waiting for release' },
  { value: 'RELEASED', label: 'Released' },
  { value: 'IN_PROGRESS', label: 'In production' },
  { value: 'CANCELLED', label: 'Cancelled' },
];
const ifMatch = (version: number) => ({ 'If-Match': `"${version}"` });
const BLANK = { plantId: '', itemId: '', qty: '', dueDate: '', reasonCode: '', note: '', scheduleLineId: '', productionCustomerId: '' };

function fields(minDate?: string): MasterResource<WorkOrderRow>['fields'] {
  return [
    { key: 'plantId', label: 'Plant', kind: 'select', required: true, options: 'plants', createOnly: true },
    {
      key: 'itemId',
      label: 'Item',
      kind: 'select',
      required: true,
      options: 'finishedItems',
      hint: 'A finished or semi-finished item; its approved BOM and routing are copied at release.',
    },
    {
      key: 'qty',
      label: 'Quantity',
      kind: 'number',
      required: true,
      decimals: 6,
      positive: true,
      hint: 'In the item’s base unit; it may differ from the delivery it serves.',
    },
    {
      key: 'dueDate',
      label: 'Due date',
      kind: 'date',
      required: true,
      // the plant's calendar day once the WO exists; on creation the plant is not chosen yet, so the server checks it
      ...(minDate ? { minDate } : {}),
      hint: 'Today or later at the plant.',
    },
    {
      key: 'productionCustomerId',
      label: 'Production customer',
      kind: 'select',
      options: 'customers',
      hint: 'Needed to use customer material. Must match the customer of the delivery.',
    },
    { key: 'reasonCode', label: 'Reason (outside MPS)', kind: 'select', required: true, options: WO_REASONS },
    { key: 'note', label: 'Note', kind: 'text', maxLength: 500, hint: 'Required when the reason is Other.' },
    {
      key: 'scheduleLineId',
      label: 'For delivery (optional)',
      kind: 'select',
      options: 'firmDeliveries',
      hint: 'A firm delivery of this item at this plant. It does not change the demand.',
    },
  ];
}

function workOrders(base: string): MasterResource<WorkOrderRow> {
  return {
    id: 'work-orders',
    resource: 'planning.work_orders',
    permission: { view: 'planning.wo.view', create: 'planning.wo.create', label: 'work orders', alsoView: ['planning.wo.approve'] },
    title: 'Work Orders',
    // A18 (D-166): many work orders at once; the Supervisor in single-operator mode asks and releases in one step (D-167)
    bulk: {
      noun: 'work orders',
      actions: [
        { action: 'submit', label: 'Ask for release', statuses: ['DRAFT'], permission: 'planning.wo.submit' },
        { action: 'submit_release', label: 'Ask and release', statuses: ['DRAFT'], permission: 'planning.wo.approve', selfApproval: true },
        { action: 'release', label: 'Release', statuses: ['SUBMITTED'], permission: 'planning.wo.approve' },
        { action: 'return', label: 'Return', statuses: ['SUBMITTED'], permission: 'planning.wo.approve', reason: true },
        { action: 'cancel', label: 'Cancel', statuses: ['DRAFT', 'SUBMITTED'], permission: 'planning.wo.create', reason: true, danger: true },
      ],
    },
    itemLabel: 'work orders',
    singular: 'work order',
    createLabel: 'New work order',
    searchPlaceholder: 'Search work order or item…',
    rowLabel: (r) => `${r.code} ${r.itemCode}`,
    openHref: (r) => `${base}?order=${r.id}`,
    defaultSort: [{ id: 'createdAt', desc: true }],
    filters: [
      PLANT_FILTER,
      { key: 'status', type: 'multiselect', source: 'static', label: 'Status', options: STATUS_OPTIONS },
      { key: 'reasonCode', type: 'multiselect', source: 'static', label: 'Reason', options: ALL_REASONS },
    ],
    filterPermissions: { plantId: 'master.org.view' },
    columns: [
      { id: 'code', header: 'Work order', lead: true, sortable: true, cell: (r) => <span className="font-mono">{r.code}</span> },
      { id: 'plantCode', header: 'Plant', cell: (r) => r.plantCode },
      { id: 'itemName', header: 'Item name', textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName ?? undefined },
      { id: 'itemCode', header: 'Item code', sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
      { id: 'qty', header: 'Quantity', numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
      { id: 'dueDate', header: 'Due', sortable: true, cell: (r) => formatDay(r.dueDate) },
      {
        id: 'salesOrderCode',
        header: 'For delivery',
        cell: (r) => r.salesOrderCode ?? '—',
      },
      { id: 'customerCode', header: 'Customer', cell: (r) => r.customerCode ?? '—' },
      { id: 'scheduleDate', header: 'Delivery date', cell: (r) => (r.scheduleDate ? formatDay(r.scheduleDate) : '—') },
      { id: 'reasonCode', header: 'Reason', cell: (r) => reason(r.reasonCode) },
      {
        id: 'status',
        header: 'Status',
        sortable: true,
        cell: (r) => (
          <DomainStatusBadge
            domain="document"
            status={r.status === 'SUBMITTED' || r.status === 'RELEASED' || r.status === 'IN_PROGRESS' || r.status === 'CANCELLED' ? r.status : 'DRAFT'}
          />
        ),
      },
    ],
    fields: fields(),
    blank: BLANK,
    toForm: () => BLANK,
    check: async (v): Promise<Record<string, string>> =>
      v.reasonCode === 'OTHER' && (v.note ?? '').trim().length < 3 ? { note: 'Explain the work order when the reason is Other.' } : {},
    savedMessage: (result) => `${(result as { data: WorkOrderRow }).data.code} drafted; ask for its release when it is ready`,
    create: (v) =>
      call(() =>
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
      ),
    update: () => Promise.reject(new Error('A work order is changed on its own page.')),
  };
}

/** PPIC → Work Orders: the list, or one WO's page with `?order=<id>`. */
export function WorkOrdersScreen({ base }: { base: string }) {
  const order = useSearchParams()?.get('order');
  const config = React.useMemo(() => workOrders(base), [base]);
  return order ? <WorkOrderPage key={order} id={order} base={base} /> : <MasterScreen config={config} />;
}

function WorkOrderPage({ id, base }: { id: string; base: string }) {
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

  if (me.isPending || (canView && order.isPending)) return <LoadingState title="Loading work order" />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState
          title="Work orders are not available for your roles"
          description="Ask a tenant administrator for a role that includes work orders."
        />
      </div>
    );
  }
  if (!o) {
    const missing = order.error instanceof ApiError && order.error.status === 404;
    return (
      <div className="p-6 max-md:p-4">
        {missing ? (
          <EmptyState
            title="Work order not found in your plants"
            action={
              <Button size="sm" onClick={() => router.push(base)}>
                Back to work orders
              </Button>
            }
          />
        ) : (
          <ErrorState
            title="The work order could not be loaded"
            description="Check your connection and try again."
            action={
              <Button size="sm" onClick={() => void order.refetch()}>
                Try again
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
      throw new Error(failureMessage(e, 'The work order could not be changed.'));
    });
  const editConfig: MasterResource<WorkOrderRow> = {
    ...workOrders(base),
    // a work order from the plan keeps its item and has no planning-exception reason (D-125)
    fields: fields(o.plantToday).filter((f) => !f.createOnly && !(o.plannedFrom && (f.key === 'itemId' || f.key === 'reasonCode'))),
    drawerTitle: () => `Edit ${o.code}`,
    update: (_row: WorkOrderRow, v: FormValues) =>
      call(() =>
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
      ),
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
    { label: 'Item', value: `${o.itemCode} · ${o.itemName}` },
    { label: 'Production customer', value: o.customerCode ?? 'None (company material only)' },
    { label: 'Quantity', value: <span className="font-semibold tabular-nums">{`${formatQty(o.qty, o.uomCode)}`}</span> },
    ...(o.pairedOutput
      ? [{ label: 'Paired output', value: `${formatQty(o.qty, o.uomCode)} of ${o.pairedOutput.itemCode} · ${o.pairedOutput.pairsPerSheet} of each per cycle` }]
      : []),
    { label: 'Due', value: formatDay(o.dueDate) },
    { label: 'Plant', value: o.plantCode },
    { label: 'Reason', value: o.plannedFrom ? `From the plan (${o.plannedFrom})` : reason(o.reasonCode) },
    { label: 'Note', value: o.note ?? '—' },
    {
      label: 'For delivery',
      value: o.salesOrderCode ? `${o.salesOrderCode} · ${o.customerCode} · ${formatDay(o.scheduleDate)} · ${formatQty(o.scheduleQty, o.uomCode)}` : '—',
    },
    { label: 'Created', value: `${when(o.createdAt)}${o.createdByName ? ` · ${o.createdByName}` : ''}` },
    ...(o.submittedAt ? [{ label: 'Release asked', value: `${when(o.submittedAt)}${o.submittedByName ? ` · ${o.submittedByName}` : ''}` }] : []),
    ...(o.releasedAt ? [{ label: 'Released', value: `${when(o.releasedAt)}${o.releasedByName ? ` · ${o.releasedByName}` : ''}` }] : []),
    ...(o.releasedAt
      ? [
          {
            label: 'Copied at release',
            value: `BOM v${o.bomVersionNo} · routing ${o.routingCode} v${o.routingVersionNo}${o.standardYield ? ` · standard yield ${o.standardYield}` : ''}`,
          },
        ]
      : []),
    ...(o.status === 'CANCELLED' ? [{ label: 'Cancelled because', value: o.cancelReason ?? '—' }] : []),
    ...(o.closedAt ? [{ label: 'Closed', value: `${when(o.closedAt)}${o.closedByName ? ` · ${o.closedByName}` : ''}` }] : []),
  ];
  const materialColumns: EoraColumn<Material>[] = [
    { id: 'itemName', header: 'Material name', lead: true, textCol: true, cell: (m) => m.itemName, title: (m) => m.itemName ?? undefined },
    { id: 'itemCode', header: 'Material code', cell: (m) => <span className="font-mono">{m.itemCode}</span> },
    { id: 'grossQtyPer', header: 'Per piece', numeric: true, cell: (m) => <Quantity value={m.grossQtyPer} uom={m.uomCode} /> },
    { id: 'requiredQty', header: 'Required', numeric: true, critical: true, cell: (m) => <Quantity value={m.requiredQty} uom={m.uomCode} /> },
    { id: 'issuedQty', header: 'Issued', numeric: true, cell: (m) => <Quantity value={m.issuedQty} uom={m.baseUomCode} /> },
    { id: 'atProductionQty', header: 'At production', numeric: true, cell: (m) => <Quantity value={m.atProductionQty} uom={m.baseUomCode} /> },
    { id: 'conversionProfileVersion', header: 'Conversion profile', cell: (m) => (m.conversionProfileVersion ? `v${m.conversionProfileVersion}` : '—') },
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
        back={{ label: `Back to ${o.code}`, href: formUrl.closeHref }}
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
      description={`${o.itemCode} · ${formatQty(o.qty, o.uomCode)} · due ${formatDay(o.dueDate)}`}
      meta={<DomainStatusBadge domain="document" status={status} />}
      actions={
        <div className="flex flex-wrap gap-2">
          {/* back first, destructive next, the main action of the status last (D-154 U-7, U-8) */}
          <Button onClick={() => router.push(base)}>
            <ArrowLeft aria-hidden="true" className="size-4" />
            All work orders
          </Button>
          {((o.status === 'DRAFT' || o.status === 'SUBMITTED') && canCreate) || (o.status === 'RELEASED' && canPost) ? (
            <Button variant="danger-outline" onClick={() => setAsk('cancel')}>
              Cancel work order
            </Button>
          ) : null}
          {o.status === 'DRAFT' && canCreate ? (
            <Button onClick={() => formUrl.open('edit')}>
              <Pencil aria-hidden="true" className="size-4" />
              Edit
            </Button>
          ) : null}
          {o.status === 'SUBMITTED' && mine && canSubmit ? <Button onClick={() => setAsk('withdraw')}>Withdraw request</Button> : null}
          {o.status === 'SUBMITTED' && canApprove && !mine ? <Button onClick={() => setAsk('return')}>Return</Button> : null}
          {(o.status === 'RELEASED' || o.status === 'IN_PROGRESS') && canRun ? (
            <Button onClick={() => router.push(`/production/runs?wo=${o.id}`)}>Open run</Button>
          ) : null}
          {closable && canPost ? (
            <Button onClick={() => setAsk('close')} disabled={blockers.length > 0}>
              Close work order
            </Button>
          ) : null}
          {o.status === 'DRAFT' && canSubmit && canApprove && own ? (
            <Button variant="primary" onClick={() => setAsk('both')}>
              Ask and release
            </Button>
          ) : null}
          {o.status === 'DRAFT' && canSubmit ? (
            <Button variant={canApprove && own ? 'secondary' : 'primary'} onClick={() => setAsk('submit')}>
              Ask for release
            </Button>
          ) : null}
          {o.status === 'SUBMITTED' && canApprove && (!mine || own) ? (
            <Button variant="primary" onClick={() => setAsk('release')}>
              Release
            </Button>
          ) : null}
          {(o.status === 'RELEASED' || o.status === 'IN_PROGRESS') && canIssue ? (
            <Button variant="primary" onClick={() => router.push(`/materials/material-issue?wo=${o.id}`)}>
              Issue material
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
              Dismiss
            </Button>
          }
        />
      ) : null}
      {held ? (
        <InlineAlert tone="warning" title="Asked, but not released" className="mb-4">
          {held}
        </InlineAlert>
      ) : null}
      {o.status === 'DRAFT' && o.returnReason ? (
        <InlineAlert tone="warning" title="Returned for changes" className="mb-4">
          {o.returnReason}
        </InlineAlert>
      ) : null}
      {o.status === 'SUBMITTED' && mine && !own ? (
        <InlineAlert tone="info" title="You asked for this release" className="mb-4">
          Another person releases or returns it.
        </InlineAlert>
      ) : null}
      <ApprovalNotice kind="work_order" id={o.id} waiting={o.status === 'SUBMITTED'} className="mb-4" />
      <div className="grid grid-cols-[minmax(0,1fr)_340px] gap-4 max-lg:grid-cols-1">
        <Card>
          <CardHeader>
            <CardTitle>Materials</CardTitle>
          </CardHeader>
          <CardContent>
            {o.materials.length === 0 ? (
              <EmptyState title="Materials are copied at release" />
            ) : (
              <DataTable
                label={`Materials of ${o.code}`}
                columns={materialColumns}
                rows={o.materials}
                getRowId={(m) => String(m.lineNo)}
                rowLabel={(m) => `${m.itemCode} ${m.requiredQty} ${m.uomCode}`}
                status="ready"
                sort={[]}
                onSortChange={() => undefined}
                empty={<EmptyState title="The BOM version has no lines" />}
              />
            )}
          </CardContent>
        </Card>
        <Card>
          <CardHeader>
            <CardTitle>Work order</CardTitle>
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
              <CardTitle>Closing</CardTitle>
            </CardHeader>
            <CardContent>
              {blockers.length === 0 ? (
                <p className="m-0 text-[13.5px] text-ink">Nothing keeps it open: no open run and no material left at production.</p>
              ) : (
                <ul className="m-0 flex list-disc flex-col gap-1 pl-5 text-[13.5px] text-ink" aria-label="What keeps it open">
                  {blockers.map((b) => (
                    <li key={b}>{b}</li>
                  ))}
                </ul>
              )}
              {atProduction.length > 0 ? (
                <>
                  <h3 className="mt-4 mb-1 text-[13px] font-semibold text-ink">Left at production</h3>
                  <ul className="m-0 flex list-none flex-col gap-1 p-0 text-[13px] text-ink-2 tabular-nums">
                    {atProduction.map((m) => (
                      <li key={`${m.locationCode}|${m.itemCode}|${m.lotNo ?? ''}`}>
                        {m.locationCode} · <span className="font-mono text-ink">{m.itemCode}</span> · {m.lotNo ?? 'no lot'} · {formatQty(m.qty, m.uomCode)}
                      </li>
                    ))}
                  </ul>
                  <p className="m-0 mt-3 text-[13px] text-ink-2">
                    Return it to a raw-material rack (Material Return), or ask a close exception: once approved it moves to the scrap yard.
                  </p>
                  {canAskException && !pendingException ? (
                    <div className="mt-3 flex justify-end">
                      <Button onClick={() => setAsk('exception')}>Ask close exception</Button>
                    </div>
                  ) : null}
                </>
              ) : null}
              {exception?.status === 'REJECTED' ? (
                <InlineAlert tone="warning" title="The last close exception was rejected" className="mt-4">
                  {exception.rejectReason ?? '—'}
                </InlineAlert>
              ) : null}
            </CardContent>
          </Card>
          {pendingException ? (
            <ApprovalPanel
              label="Exception"
              approval={{ kind: 'wo_close_exception', id: exception.id }}
              record={{ status: 'SUBMITTED', preparedByName: exception.requestedByName, approvedByName: null, approvedAt: null }}
              can={{ view: true, create: false, submit: false, approve: canDecideException && (me.data?.user.id !== exception.requestedById || own) }}
              approvedNote="Posted: the material went to the scrap yard."
              rejectNote="Nothing moves; the planner sees the reason."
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
              onDone={(message) => changed(message.replace(/approved$/, 'approved: the material went to the scrap yard'))}
            />
          ) : null}
        </div>
      ) : null}
      {pendingException ? (
        <InlineAlert tone="info" title="A close exception waits for its decision" className="mt-4">
          {exception.reason}
        </InlineAlert>
      ) : null}

      <ConfirmDialog
        open={ask === 'submit'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Ask to release ${o.code}?`}
        description="A second person decides; it cannot be edited while it waits."
        confirmLabel="Ask for release"
        onConfirm={async () => {
          await act('submit');
          setAsk(null);
          changed(`Release of ${o.code} asked; it waits for a second person`);
        }}
      />
      <ConfirmDialog
        open={ask === 'both'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Ask and release ${o.code}: ${formatQty(o.qty, o.uomCode)} of ${o.itemCode}, due ${formatDay(o.dueDate)}?`}
        description="Single-operator mode is on: you release your own work order, marked self-approved. The approved BOM and routing in force today are copied onto it with its materials."
        confirmLabel="Ask and release"
        onConfirm={async () => {
          const asked = (await act('submit')) as { data: { version: number } };
          setAsk(null);
          try {
            await act('release', undefined, asked.data.version);
            changed(`${o.code} released (self-approved)`);
          } catch (e) {
            changed(`Release of ${o.code} asked`);
            setHeld(e instanceof Error ? e.message : 'Try Release again.');
          }
        }}
      />
      <ConfirmDialog
        open={ask === 'withdraw'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Withdraw the release request of ${o.code}?`}
        description="It goes back to draft so you can change it."
        confirmLabel="Withdraw request"
        onConfirm={async () => {
          await act('withdraw');
          setAsk(null);
          changed('Request withdrawn; the work order is a draft again');
        }}
      />
      <ConfirmDialog
        open={ask === 'release'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Release ${o.code}: ${formatQty(o.qty, o.uomCode)} of ${o.itemCode}, due ${formatDay(o.dueDate)}?`}
        description="The approved BOM and routing in force today are copied onto it with its materials."
        confirmLabel="Release"
        onConfirm={async () => {
          await act('release');
          setAsk(null);
          changed(`${o.code} released`);
        }}
      />
      <ConfirmDialog
        open={ask === 'return'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Return ${o.code} to the planner?`}
        description="It goes back to draft with your reason."
        confirmLabel="Return"
        reason={{ label: 'Reason', minLength: 3 }}
        onConfirm={async (why) => {
          await act('return', { reason: why ?? '' });
          setAsk(null);
          changed(`${o.code} returned to the planner`);
        }}
      />
      <ConfirmDialog
        open={ask === 'close'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Close ${o.code}?`}
        description="Nothing more is issued or produced for it."
        confirmLabel="Close work order"
        onConfirm={async () => {
          await act('close');
          setAsk(null);
          changed(`${o.code} closed`);
        }}
      />
      <ConfirmDialog
        open={ask === 'exception'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Ask to close ${o.code} with ${atProduction.map((m) => `${m.itemCode} ${formatQty(m.qty, m.uomCode)}`).join(', ')} to scrap?`}
        description="Nothing moves until a second person approves it."
        confirmLabel="Ask close exception"
        reason={{ label: 'Reason', minLength: 3 }}
        onConfirm={async (why) => {
          await call(() =>
            api.POST('/planning/work-orders/{order}/close-exceptions', {
              params: { path: { order: id }, header: { 'Idempotency-Key': exceptionKey.current } },
              body: { reason: why ?? '', scrapLocationId: null },
            }),
          ).catch((e: unknown) => {
            throw new Error(failureMessage(e, 'The close exception could not be asked.'));
          });
          exceptionKey.current = `wcx-${crypto.randomUUID()}`;
          setAsk(null);
          changed('Close exception asked; it waits for a second person');
        }}
      />
      <ConfirmDialog
        open={ask === 'cancel'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={`Cancel ${o.code}?`}
        description="It stays as Cancelled with your reason; its number is not reused."
        confirmLabel="Cancel work order"
        tone="danger"
        reason={{ label: 'Reason', minLength: 3 }}
        onConfirm={async (why) => {
          await act('cancel', { reason: why ?? '' });
          setAsk(null);
          changed(`${o.code} cancelled`);
        }}
      />
    </EnterprisePage>
  );
}
