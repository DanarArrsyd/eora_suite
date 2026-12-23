'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Plus } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, useMe } from '@eora/features/auth';
import type { Option } from '@eora/features/data';
import { ConfirmDialog, DataTable, DomainStatusBadge, EnterprisePage, type EoraColumn } from '@eora/features/patterns';
import { ReviseDialog } from './revise-dialog';
import { Button, Card, CardContent, CardHeader, CardTitle, EmptyState, ErrorState, InlineAlert, LoadingState, PermissionDeniedState, useText } from '@eora/ui';
import { MasterEditor } from '@/modules/master/editor';
import { useFormParam } from '@/modules/master/form-url';
import { MasterScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryAll } from '@/modules/master/source';
import type { FormValues, MasterResource } from '@/modules/master/types';
import { when } from '@/modules/master/version-ui';
import { Quantity } from '@/components/quantity';
import { formatDay, formatQty } from '@/components/format';
import { demandText, type DemandTexts } from './text';

/*
 * M4 step 1 (doc 33 §1.1, D-107, D-034, doc 16 §12): Sales Orders on the live API, in Demand and in PPIC. A planner
 * drafts an order for a customer at a plant, adds lines (customer part, customer PO number and line) with their delivery
 * schedule, and confirms it: the schedule lines become firm demand. A confirmed order gains lines and deliveries or
 * cancels a firm delivery with a reason; nothing firm is edited. A draft that is not used is cancelled, never deleted.
 */

type OrderStatus = 'DRAFT' | 'CONFIRMED' | 'CANCELLED';
type ScheduleStatus = 'DRAFT' | 'FIRM' | 'PARTIALLY_FULFILLED' | 'FULFILLED' | 'CANCELLED' | 'SUPERSEDED';

export type SalesOrderRow = {
  id: string;
  code: string;
  version: number;
  status: OrderStatus;
  plantId: string;
  plantCode: string;
  customerId: string;
  customerCode: string;
  customerName: string;
  customerPoNos: string | null;
  lineCount: number;
  nextDueDate: string | null;
  note: string | null;
  createdAt: string;
  createdByName: string | null;
  confirmedAt: string | null;
  confirmedByName: string | null;
  cancelledAt: string | null;
  cancelledByName: string | null;
  cancelReason: string | null;
};

type Schedule = {
  id: string;
  scheduleNo: number;
  requirementDate: string;
  qty: string;
  deliveredQty: string;
  outstandingQty: string;
  status: ScheduleStatus;
  revision: number;
  supersededById: string | null;
  cancelReason: string | null;
  cancelledAt: string | null;
  cancelledByName: string | null;
};

type Line = {
  id: string;
  lineNo: number;
  customerItemId: string;
  customerPartNo: string;
  customerDrawingRev: string | null;
  itemCode: string;
  itemName: string;
  uomCode: string;
  uomDecimals: number;
  customerPoNo: string;
  customerPoLine: string;
  status: 'ACTIVE' | 'CANCELLED';
  qty: string;
  schedules: Schedule[];
};

type SalesOrder = SalesOrderRow & { lines: Line[]; plantToday: string };

const statusOptions = (tx: DemandTexts): Option[] => [
  { value: 'DRAFT', label: tx.draftStatus },
  { value: 'CONFIRMED', label: tx.confirmedStatus },
  { value: 'CANCELLED', label: tx.cancelled },
];

const ifMatch = (version: number) => ({ 'If-Match': `"${version}"` });

/** The page of the list this screen runs in (Demand or PPIC both list Sales Orders). */
function salesOrders(tx: DemandTexts, base: string): MasterResource<SalesOrderRow> {
  return {
    id: 'sales-orders',
    resource: 'demand.sales_orders',
    permission: { view: 'demand.sales_order.view', create: 'demand.sales_order.create', label: tx.salesOrdersNoun },
    title: tx.salesOrders,
    itemLabel: tx.salesOrdersNoun,
    singular: tx.salesOrderOne,
    searchPlaceholder: tx.searchOrder,
    rowLabel: (r) => `${r.code} ${r.customerCode}`,
    openHref: (r) => `${base}?order=${r.id}`,
    defaultSort: [{ id: 'createdAt', desc: true }],
    filters: [PLANT_FILTER, { key: 'status', type: 'multiselect', source: 'static', label: tx.status, options: statusOptions(tx) }],
    filterPermissions: { plantId: 'master.org.view' },
    columns: [
      { id: 'code', header: tx.salesOrder, lead: true, sortable: true, cell: (r) => <span className="font-mono">{r.code}</span> },
      { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
      { id: 'customerName', header: tx.customerName, textCol: true, cell: (r) => r.customerName, title: (r) => r.customerName },
      { id: 'customerCode', header: tx.customerCode, sortable: true, cell: (r) => r.customerCode },
      { id: 'customerPoNos', header: tx.customerPo, cell: (r) => r.customerPoNos ?? '—' },
      { id: 'lineCount', header: tx.lines, numeric: true, cell: (r) => String(r.lineCount) },
      { id: 'nextDueDate', header: tx.nextDelivery, cell: (r) => formatDay(r.nextDueDate) },
      { id: 'createdAt', header: tx.created, sortable: true, cell: (r) => when(r.createdAt) },
      { id: 'createdByName', header: tx.createdBy, cell: (r) => r.createdByName ?? '—' },
      { id: 'status', header: tx.status, sortable: true, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
    ],
    fields: [
      { key: 'plantId', label: tx.plant, kind: 'select', required: true, options: 'plants', hint: tx.plantHint },
      { key: 'customerId', label: tx.customer, kind: 'select', required: true, options: 'customers' },
      { key: 'note', label: tx.note, kind: 'text', maxLength: 500 },
    ],
    blank: { plantId: '', customerId: '', note: '' },
    toForm: () => ({ plantId: '', customerId: '', note: '' }),
    createLabel: tx.newSalesOrder,
    savedMessage: (result) => tx.drafted((result as { data: SalesOrderRow }).data.code),
    create: (v) => call(() => api.POST('/demand/sales-orders', { body: { plantId: v.plantId!, customerId: v.customerId!, note: v.note || null } })),
    update: () => Promise.reject(new Error('An order is changed on its own page.')),
  };
}

/** Demand → Sales Orders and PPIC → Sales Orders: the list, or one order's page with `?order=<id>`. */
export function SalesOrdersScreen({ base }: { base: string }) {
  const order = useSearchParams()?.get('order');
  const tx = useText(demandText);
  const config = React.useMemo(() => salesOrders(tx, base), [tx, base]);
  return order ? <SalesOrderPage key={order} id={order} base={base} /> : <MasterScreen config={config} />;
}

/** A form's 422 field errors from the order endpoints, moved onto the drawer's own fields. */
function onFields(error: unknown): never {
  if (error instanceof ApiError && error.status === 422) {
    const fields: Record<string, string[]> = {};
    for (const [key, messages] of Object.entries(error.problem?.errors ?? {})) {
      const field = key.replace(/^lines\.\d+\./, '').replace(/^schedules\.\d+\./, '');
      fields[field] = messages;
    }
    const known = ['customerItemId', 'customerPoNo', 'customerPoLine', 'requirementDate', 'qty', 'lineId'];
    const stray = Object.keys(fields).find((k) => !known.includes(k));
    if (stray) {
      throw new ApiError(409, { ...error.problem!, detail: fields[stray]?.[0] ?? error.problem?.detail, errors: undefined });
    }
    throw new ApiError(422, { ...error.problem!, errors: fields });
  }
  throw error;
}

type LineBody = { customerItemId: string; customerPoNo: string; customerPoLine: string; schedules: { requirementDate: string; qty: string }[] };

/** The draft's lines as the PUT body (cancelled rows do not exist in a draft). */
const draftLines = (o: SalesOrder): LineBody[] =>
  o.lines.map((l) => ({
    customerItemId: l.customerItemId,
    customerPoNo: l.customerPoNo,
    customerPoLine: l.customerPoLine,
    schedules: l.schedules.map((s) => ({ requirementDate: s.requirementDate, qty: s.qty })),
  }));

/** A drawer form on this page (the master editor in create mode, with this order's own action). */
function drawerConfig(
  tx: DemandTexts,
  title: string,
  fields: MasterResource<SalesOrderRow>['fields'],
  create: (v: FormValues) => Promise<unknown>,
  savedMessage: string,
): MasterResource<SalesOrderRow> {
  return {
    ...salesOrders(tx, ''),
    singular: title,
    createLabel: title,
    submitLabel: title,
    fields,
    blank: Object.fromEntries(fields.map((f) => [f.key, ''])),
    savedMessage: () => savedMessage,
    create: (v) => create(v).catch(onFields),
  };
}

function SalesOrderPage({ id, base }: { id: string; base: string }) {
  const tx = useText(demandText);
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('demand.sales_order.view');
  const canDraft = permissions.includes('demand.sales_order.create');
  const canPost = permissions.includes('demand.sales_order.post');
  const router = useRouter();
  const client = useQueryClient();
  const [notice, setNotice] = React.useState<string | null>(null);
  // adding a line or a delivery has its own address (`?form=line`, `?form=delivery&line=<id>`, D-140)
  const formUrl = useFormParam(['line']);
  const [revise, setRevise] = React.useState<null | { line: Line; schedule: Schedule }>(null);
  const [ask, setAsk] = React.useState<
    null | { kind: 'confirm' } | { kind: 'cancel' } | { kind: 'removeLine'; line: Line } | { kind: 'cancelDelivery'; line: Line; schedule: Schedule }
  >(null);

  const order = useQuery({
    queryKey: ['master', 'demand.sales_orders', 'one', id],
    queryFn: async () => (await call(() => api.GET('/demand/sales-orders/{order}', { params: { path: { order: id } } }))) as unknown as { data: SalesOrder },
    enabled: canView,
    retry: false,
  });
  const o = order.data?.data;
  const deliveryFor = formUrl.form === 'delivery' ? (o?.lines.find((l) => l.id === formUrl.get('line')) ?? null) : null;
  const drawer: null | { kind: 'line' } | { kind: 'delivery'; line: Line } =
    formUrl.form === 'line' ? { kind: 'line' } : deliveryFor ? { kind: 'delivery', line: deliveryFor } : null;
  const parts = useQuery({
    queryKey: ['master', 'picker', 'customerParts', o?.customerId],
    queryFn: async () =>
      (
        await queryAll<{ id: string; code: string; itemCode: string; itemName: string }>(
          'core.customer_items',
          { customerId: o!.customerId, status: 'ACTIVE' },
          undefined,
          'code',
        )
      ).map((p): Option => ({ value: p.id, label: `${p.code} · ${p.itemCode} ${p.itemName}` })),
    enabled: !!o && o.status !== 'CANCELLED',
    staleTime: 30_000,
  });

  const changed = (message: string) => {
    setNotice(message);
    void client.invalidateQueries({ queryKey: ['master'] });
  };

  if (me.isPending || (canView && order.isPending)) return <LoadingState title={tx.loadingOrder} />;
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
                {tx.backToOrders}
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

  const draft = o.status === 'DRAFT';
  const confirmed = o.status === 'CONFIRMED';
  const mayChange = (draft && canDraft) || (confirmed && canPost);
  const putLines = (lines: LineBody[]) =>
    call(() => api.PUT('/demand/sales-orders/{order}/lines', { params: { path: { order: id } }, headers: ifMatch(o.version), body: { lines } as never }));

  const lineFields: MasterResource<SalesOrderRow>['fields'] = [
    {
      key: 'customerItemId',
      label: tx.customerPart,
      kind: 'select',
      required: true,
      options: parts.data ?? [],
      hint: parts.isError ? tx.partsNotLoaded : tx.activeParts(o.customerCode),
    },
    { key: 'customerPoNo', label: tx.poNumber, kind: 'text', required: true, maxLength: 40 },
    {
      key: 'customerPoLine',
      label: tx.poLine,
      kind: 'text',
      required: true,
      maxLength: 20,
      hint: tx.poLineHint,
    },
    { key: 'requirementDate', label: tx.firstDelivery, kind: 'date', required: true, minDate: o.plantToday },
    {
      key: 'qty',
      label: tx.quantity,
      kind: 'number',
      required: true,
      decimals: 6,
      positive: true,
      hint: tx.qtyHintMore,
    },
  ];
  const deliveryFields: MasterResource<SalesOrderRow>['fields'] = [
    { key: 'requirementDate', label: tx.deliveryDate, kind: 'date', required: true, minDate: o.plantToday },
    { key: 'qty', label: tx.quantity, kind: 'number', required: true, decimals: 6, positive: true, hint: tx.qtyHint },
  ];

  const lineDrawer = drawerConfig(
    tx,
    tx.addLine,
    lineFields,
    (v) => {
      const line: LineBody = {
        customerItemId: v.customerItemId!,
        customerPoNo: v.customerPoNo!,
        customerPoLine: v.customerPoLine!,
        schedules: [{ requirementDate: v.requirementDate!, qty: v.qty! }],
      };
      return draft
        ? putLines([...draftLines(o), line])
        : call(() => api.POST('/demand/sales-orders/{order}/lines', { params: { path: { order: id } }, headers: ifMatch(o.version), body: line as never }));
    },
    draft ? tx.lineAddedDraft : tx.lineAdded,
  );
  const deliveryLine = drawer?.kind === 'delivery' ? drawer.line : null;
  const deliveryDrawer = drawerConfig(
    tx,
    deliveryLine ? tx.addDeliveryTo(deliveryLine.lineNo) : tx.addDelivery,
    deliveryFields,
    (v) =>
      draft
        ? putLines(
            draftLines(o).map((l, i) =>
              o.lines[i]!.id === deliveryLine!.id ? { ...l, schedules: [...l.schedules, { requirementDate: v.requirementDate!, qty: v.qty! }] } : l,
            ),
          )
        : call(() =>
            api.POST('/demand/sales-orders/{order}/schedule-lines', {
              params: { path: { order: id } },
              headers: ifMatch(o.version),
              body: { lineId: deliveryLine!.id, requirementDate: v.requirementDate!, qty: v.qty! },
            }),
          ),
    draft ? tx.deliveryAddedDraft : tx.deliveryAdded,
  );

  const facts: { label: string; value: React.ReactNode }[] = [
    { label: tx.customer, value: `${o.customerCode} · ${o.customerName}` },
    { label: tx.plant, value: o.plantCode },
    { label: tx.customerPo, value: o.customerPoNos ?? '—' },
    { label: tx.nextDelivery, value: formatDay(o.nextDueDate) },
    { label: tx.created, value: `${when(o.createdAt)}${o.createdByName ? ` · ${o.createdByName}` : ''}` },
    ...(o.confirmedAt ? [{ label: tx.confirmedStatus, value: `${when(o.confirmedAt)}${o.confirmedByName ? ` · ${o.confirmedByName}` : ''}` }] : []),
    ...(o.status === 'CANCELLED' ? [{ label: tx.cancelledBecause, value: o.cancelReason ?? '—' }] : []),
    { label: tx.note, value: o.note ?? '—' },
  ];

  const scheduleColumns = (line: Line): EoraColumn<Schedule>[] => [
    {
      id: 'requirementDate',
      header: tx.deliveryDate,
      lead: true,
      cell: (s) => formatDay(s.requirementDate),
    },
    { id: 'qty', header: tx.quantity, numeric: true, cell: (s) => <Quantity value={s.qty} uom={line.uomCode} /> },
    { id: 'deliveredQty', header: tx.delivered, numeric: true, cell: (s) => s.deliveredQty },
    { id: 'outstandingQty', header: tx.outstanding, numeric: true, critical: true, cell: (s) => s.outstandingQty },
    {
      id: 'status',
      header: tx.status,
      cell: (s) => (
        <div className="flex flex-col items-start gap-0.5">
          <DomainStatusBadge domain="schedule" status={s.status} />
          {s.revision > 1 && s.status !== 'SUPERSEDED' ? <span className="text-[12.5px] text-ink-2">{tx.revision(s.revision)}</span> : null}
          {s.status === 'SUPERSEDED' ? <span className="text-[12.5px] text-ink-2">{tx.supersededNote}</span> : null}
          {s.status === 'CANCELLED' && s.cancelReason ? (
            <span className="text-[12.5px] text-ink-2">
              {s.cancelReason}
              {s.cancelledByName ? ` · ${s.cancelledByName}` : ''}
            </span>
          ) : null}
        </div>
      ),
    },
    {
      id: 'actions',
      header: tx.actions,
      cell: (s) =>
        confirmed && canPost && (s.status === 'FIRM' || s.status === 'PARTIALLY_FULFILLED') ? (
          <div className="flex flex-wrap gap-1">
            {s.status === 'FIRM' ? (
              <Button size="sm" variant="danger-outline" onClick={() => setAsk({ kind: 'cancelDelivery', line, schedule: s })}>
                {tx.cancelDelivery}
              </Button>
            ) : null}
            <Button size="sm" onClick={() => setRevise({ line, schedule: s })}>
              {tx.revise}
            </Button>
          </div>
        ) : draft && canDraft && line.schedules.length > 1 ? (
          <Button
            size="sm"
            variant="danger-outline"
            onClick={() =>
              void putLines(
                draftLines(o).map((l, i) =>
                  o.lines[i]!.id === line.id ? { ...l, schedules: l.schedules.filter((_, j) => line.schedules[j]!.id !== s.id) } : l,
                ),
              )
                .then(() => changed(tx.deliveryRemoved))
                .catch((e: unknown) => setNotice(e instanceof ApiError ? (e.problem?.detail ?? e.message) : tx.couldNotRemove))
            }
          >
            {tx.removeDelivery}
          </Button>
        ) : null,
    },
  ];

  // adding a line or a delivery is a form page of its own (D-140); Back returns to this order
  if (drawer !== null) {
    return (
      <MasterEditor
        mode="page"
        config={drawer.kind === 'delivery' ? deliveryDrawer : lineDrawer}
        row={null}
        canEdit={mayChange}
        back={{ label: tx.backTo(o.code ?? tx.theSalesOrder), href: formUrl.closeHref }}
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
      meta={<DomainStatusBadge domain="document" status={o.status} />}
      actions={
        <div className="flex flex-wrap gap-2">
          <Button onClick={() => router.push(base)}>
            <ArrowLeft aria-hidden="true" className="size-4" />
            {tx.allOrders}
          </Button>
          {draft && canDraft ? (
            <Button variant="danger-outline" onClick={() => setAsk({ kind: 'cancel' })}>
              {tx.cancelDraft}
            </Button>
          ) : null}
          {mayChange ? (
            <Button onClick={() => formUrl.open('line')}>
              <Plus aria-hidden="true" className="size-4" />
              {tx.addLine}
            </Button>
          ) : null}
          {draft && canPost ? (
            <Button variant="primary" disabled={o.lines.length === 0} onClick={() => setAsk({ kind: 'confirm' })}>
              {tx.confirmOrder}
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
      {draft && !canPost && canDraft ? (
        <InlineAlert tone="info" title={tx.anotherConfirms} className="mb-4">
          {tx.draftOnly}
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_320px] gap-4 max-lg:grid-cols-1">
        <div className="flex min-w-0 flex-col gap-4">
          {o.lines.length === 0 ? (
            <Card>
              <CardContent>
                <EmptyState
                  title={tx.noLines}
                  action={
                    mayChange ? (
                      <Button size="sm" onClick={() => formUrl.open('line')}>
                        {tx.addLine}
                      </Button>
                    ) : undefined
                  }
                />
              </CardContent>
            </Card>
          ) : (
            o.lines.map((line) => (
              <Card key={line.id}>
                <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-2">
                  <div className="min-w-0">
                    <CardTitle>
                      {tx.lineNo(line.lineNo)} · <span className="font-mono">{line.customerPartNo}</span>
                    </CardTitle>
                    <p className="m-0 mt-1 text-[13px] text-ink-2">
                      {line.itemCode} · {line.itemName} · {tx.poAndLine(line.customerPoNo, line.customerPoLine)} ·{' '}
                      <span className="font-semibold text-ink tabular-nums">{formatQty(line.qty, line.uomCode)}</span>
                      {line.status === 'CANCELLED' ? ` · ${tx.cancelled}` : ''}
                    </p>
                  </div>
                  {mayChange && line.status === 'ACTIVE' ? (
                    <div className="flex gap-2">
                      {draft ? (
                        <Button size="sm" variant="danger-outline" onClick={() => setAsk({ kind: 'removeLine', line })}>
                          {tx.removeLine}
                        </Button>
                      ) : null}
                      <Button size="sm" onClick={() => formUrl.open('delivery', { line: line.id })}>
                        {tx.addDelivery}
                      </Button>
                    </div>
                  ) : null}
                </CardHeader>
                <CardContent>
                  <DataTable
                    label={tx.deliveriesOf(line.lineNo)}
                    columns={scheduleColumns(line)}
                    rows={line.schedules}
                    getRowId={(s) => s.id}
                    rowLabel={(s) => tx.deliveryRow(s.requirementDate, s.qty, line.uomCode)}
                    status="ready"
                    sort={[]}
                    onSortChange={() => undefined}
                    empty={<EmptyState title={tx.noDeliveries} />}
                  />
                </CardContent>
              </Card>
            ))
          )}
        </div>
        <Card>
          <CardHeader>
            <CardTitle>{tx.order}</CardTitle>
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

      <ReviseDialog
        open={revise !== null}
        onOpenChange={(v) => (v ? undefined : setRevise(null))}
        orderId={id}
        orderVersion={o.version}
        schedule={revise?.schedule ?? null}
        uomCode={revise?.line.uomCode ?? ''}
        uomDecimals={revise?.line.uomDecimals ?? 0}
        today={o.plantToday}
        onRevised={(message) => {
          setRevise(null);
          changed(message);
        }}
      />
      <ConfirmDialog
        open={ask?.kind === 'confirm'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askConfirm(o.code, o.lines.length)}
        description={tx.confirmNote}
        confirmLabel={tx.confirmOrder}
        onConfirm={async () => {
          await call(() => api.POST('/demand/sales-orders/{order}/actions/confirm', { params: { path: { order: id } }, headers: ifMatch(o.version) }));
          setAsk(null);
          changed(tx.wasConfirmed(o.code));
        }}
      />
      <ConfirmDialog
        open={ask?.kind === 'cancel'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={tx.askCancel(o.code)}
        description={tx.cancelNote}
        confirmLabel={tx.cancelDraft}
        tone="danger"
        reason={{ label: tx.reason, minLength: 3 }}
        onConfirm={async (why) => {
          await call(() =>
            api.POST('/demand/sales-orders/{order}/actions/cancel', {
              params: { path: { order: id } },
              headers: ifMatch(o.version),
              body: { reason: why ?? '' },
            }),
          );
          setAsk(null);
          changed(tx.wasCancelled(o.code));
        }}
      />
      <ConfirmDialog
        open={ask?.kind === 'removeLine'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={ask?.kind === 'removeLine' ? tx.askRemoveLine(ask.line.lineNo) : ''}
        description={tx.nothingFirm}
        confirmLabel={tx.removeLine}
        tone="danger"
        onConfirm={async () => {
          const target = ask?.kind === 'removeLine' ? ask.line.id : '';
          await putLines(draftLines(o).filter((_, i) => o.lines[i]!.id !== target));
          setAsk(null);
          changed(tx.lineRemoved);
        }}
      />
      <ConfirmDialog
        open={ask?.kind === 'cancelDelivery'}
        onOpenChange={(v) => (v ? undefined : setAsk(null))}
        title={ask?.kind === 'cancelDelivery' ? tx.askCancelDelivery(formatQty(ask.schedule.qty, ask.line.uomCode), ask.schedule.requirementDate) : ''}
        description={tx.cancelDeliveryNote}
        confirmLabel={tx.cancelDelivery}
        tone="danger"
        reason={{ label: tx.reason, minLength: 3 }}
        onConfirm={async (why) => {
          if (ask?.kind !== 'cancelDelivery') return;
          await call(() =>
            api.POST('/demand/sales-orders/{order}/schedule-lines/{schedule}/actions/cancel', {
              params: { path: { order: id, schedule: ask.schedule.id } },
              headers: ifMatch(o.version),
              body: { reason: why ?? '' },
            }),
          );
          setAsk(null);
          changed(tx.deliveryCancelled);
        }}
      />
    </EnterprisePage>
  );
}
