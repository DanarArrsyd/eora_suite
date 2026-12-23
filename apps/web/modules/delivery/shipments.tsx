'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { ConfirmDialog, DomainStatusBadge, EnterprisePage } from '@eora/features/patterns';
import {
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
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
import { when } from '@/modules/master/version-ui';
import { unitPrecisionError } from '@/modules/materials/resources';
import { formatDay, formatQty } from '@/components/format';
import { optionsOf } from '@/components/text/fields';
import { movedGoods } from '@/components/text/moved-goods';
import { deliveryText, type DeliveryTexts } from './text';

/*
 * M4 step 7b (doc 33 §1.7, D-115, D-116, doc 04 row 11, BR-FG-03, BR-DEM-10): Delivery → Shipments on the live API.
 * Delivery or the FG warehouse ships what is staged for one customer — several schedule lines, possibly of different
 * orders — with the vehicle and driver. Delivered follows the posted shipment; a wrong one is corrected by its reversal.
 */

type ShipmentRow = {
  id: string;
  code: string;
  version: number;
  status: 'POSTED' | 'REVERSED';
  plantCode: string;
  customerCode: string;
  customerName: string;
  vehicleNo: string | null;
  driverName: string | null;
  lines: number;
  orders: string | null;
  replacement: boolean;
  shipped: string | null;
  note: string | null;
  postedByName: string | null;
  postedAt: string;
};

type Staged = {
  scheduleLineId: string;
  soNo: string;
  lineNo: number;
  scheduleNo: number;
  requirementDate: string;
  customerPoNo: string | null;
  itemCode: string;
  itemName: string;
  stockLineId: string;
  locationCode: string;
  lotNo: string | null;
  stagedQty: string;
  outstandingQty: string;
  uomCode: string;
  uomDecimals: number;
};

type StagedReplacement = Omit<Staged, 'scheduleLineId' | 'soNo' | 'lineNo' | 'scheduleNo' | 'requirementDate' | 'customerPoNo'> & {
  replacementObligationId: string;
  returnCode: string;
  needDate: string;
};

/** A staged row of either kind: what it serves, and how the shipment names it. */
type Row = Pick<Staged, 'itemCode' | 'itemName' | 'stockLineId' | 'locationCode' | 'lotNo' | 'stagedQty' | 'outstandingQty' | 'uomCode' | 'uomDecimals'> & {
  demand: { scheduleLineId: string } | { replacementObligationId: string };
  demandId: string;
  name: string;
  short: string;
  due: string;
  po: string | null;
};
const ofSchedule = (r: Staged): Row => ({
  ...r,
  demand: { scheduleLineId: r.scheduleLineId },
  demandId: r.scheduleLineId,
  name: `${r.soNo} · ${r.lineNo}/${r.scheduleNo}`,
  short: `${r.soNo} ${r.lineNo}/${r.scheduleNo}`,
  due: r.requirementDate,
  po: r.customerPoNo,
});
const ofReplacement = (r: StagedReplacement): Row => ({
  ...r,
  demand: { replacementObligationId: r.replacementObligationId },
  demandId: r.replacementObligationId,
  name: r.returnCode,
  short: r.returnCode,
  due: r.needDate,
  po: null,
});

type Kind = 'ORDER' | 'REPLACEMENT';
type Posted = { data: { docNo: string; replayed: boolean } };

const shipmentStatus = (tx: DeliveryTexts) => [
  { value: 'POSTED', label: tx.posted },
  { value: 'REVERSED', label: tx.reversed },
];

/** A quantity as an integer at the ledger's scale (numeric 20,6): comparisons without float drift. */
const scaled = (qty: string): bigint => {
  const [whole = '0', fraction = ''] = qty.split('.');
  return BigInt(whole + fraction.padEnd(6, '0').slice(0, 6));
};
const keyOf = (r: Row) => `${r.demandId}|${r.stockLineId}`;

export const shipments = (tx: DeliveryTexts): MasterResource<ShipmentRow> => ({
  id: 'shipments',
  resource: 'delivery.shipments',
  permission: { view: 'delivery.shipment.view', create: 'delivery.shipment.post', label: tx.shipmentsNoun },
  title: tx.shipments,
  itemLabel: tx.shipmentsNoun,
  singular: tx.shipmentOne,
  createLabel: tx.ship,
  createHref: '/delivery/shipments?new=1',
  searchPlaceholder: tx.searchShipment,
  rowLabel: (r) => `${r.code} ${r.customerCode}`,
  defaultSort: [{ id: 'postedAt', desc: true }],
  filters: [PLANT_FILTER, { key: 'status', type: 'multiselect', source: 'static', label: tx.status, options: shipmentStatus(tx) }],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'postedAt', header: tx.shipped, lead: true, sortable: true, cell: (r) => when(r.postedAt) },
    { id: 'code', header: tx.shipment, cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'customerCode', header: tx.customer, cell: (r) => r.customerCode },
    { id: 'orders', header: tx.orders, textCol: true, cell: (r) => r.orders ?? '—', title: (r) => r.orders ?? undefined },
    { id: 'replacement', header: tx.kind, cell: (r) => (r.replacement ? tx.kindReplacement : tx.kindDelivery) },
    { id: 'vehicleNo', header: tx.vehicle, cell: (r) => r.vehicleNo ?? '—' },
    { id: 'driverName', header: tx.driver, cell: (r) => r.driverName ?? '—' },
    { id: 'lines', header: tx.lines, numeric: true, cell: (r) => r.lines },
    { id: 'status', header: tx.status, sortable: true, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  facts: (r) => [
    { label: tx.shipped, value: when(r.postedAt) },
    { label: tx.customer, value: `${r.customerCode} · ${r.customerName}` },
    { label: tx.plant, value: r.plantCode },
    { label: tx.vehicle, value: r.vehicleNo ?? '—' },
    { label: tx.driver, value: r.driverName ?? '—' },
    { label: tx.shippedGoods, value: r.shipped ? movedGoods(r.shipped) : '—' },
    { label: tx.note, value: r.note ?? '—' },
    { label: tx.by, value: r.postedByName ?? '—' },
    { label: tx.status, value: <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Shipments are made on their own page.')),
  update: () => Promise.reject(new Error(tx.shipmentCorrection)),
  readOnly: () => tx.shipmentCorrection,
});

/** Delivery → Shipments: the list, or the ship page with `?new=1`. */
export function ShipmentsScreen() {
  return useSearchParams()?.get('new') ? <ShipPage /> : <TextScreen texts={deliveryText} config={shipments} />;
}

function refusal(e: unknown, fallback: string): string {
  if (e instanceof ApiError) {
    const errors = (e.problem as { errors?: Record<string, string[]> } | undefined)?.errors;
    const first = errors ? Object.values(errors)[0]?.[0] : undefined;
    if (first) return first;
  }
  return failureMessage(e, fallback);
}

function ShipPage() {
  const tx = useText(deliveryText);
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canShip = permissions.includes('delivery.shipment.post');
  const router = useRouter();
  const client = useQueryClient();
  const plants = me.data?.plants ?? [];
  const [plantId, setPlantId] = React.useState('');
  const [customerId, setCustomerId] = React.useState('');
  const [kind, setKind] = React.useState<Kind>(useSearchParams()?.get('kind') === 'replacement' ? 'REPLACEMENT' : 'ORDER');
  const [qty, setQty] = React.useState<Record<string, string> | null>(null);
  const [vehicle, setVehicle] = React.useState('');
  const [driver, setDriver] = React.useState('');
  const [note, setNote] = React.useState('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [notice, setNotice] = React.useState<string | null>(null);
  const [confirming, setConfirming] = React.useState(false);
  // one key per shipment attempt: a retried post replays instead of shipping twice (ADR-0014)
  const key = React.useRef(`shp-${crypto.randomUUID()}`);
  const plant = plantId || me.data?.activePlantId || plants[0]?.id || '';

  const customers = useQuery({
    queryKey: ['master', 'core.customers', 'active'],
    queryFn: ({ signal }) => queryAll<{ id: string; code: string; name: string }>('core.customers', { status: 'ACTIVE' }, signal, 'code'),
    enabled: canShip,
  });
  const staged = useQuery({
    queryKey: ['master', 'delivery.staged', plant, customerId, kind],
    queryFn: async () => {
      const params = { query: { plantId: plant, customerId } };
      return kind === 'REPLACEMENT'
        ? ((await call(() => api.GET('/delivery/staged-replacements', { params }))) as unknown as { data: StagedReplacement[] }).data.map(ofReplacement)
        : ((await call(() => api.GET('/delivery/staged', { params }))) as unknown as { data: Staged[] }).data.map(ofSchedule);
    },
    enabled: canShip && !!plant && !!customerId,
  });

  if (me.isPending) return <LoadingState title={tx.loading} />;
  if (!canShip) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.shipDenied} description={tx.askDeliveryRole} />
      </div>
    );
  }

  const rows = staged.data ?? [];
  // what is staged is proposed in full; change it for a partial shipment
  const values = qty ?? Object.fromEntries(rows.map((r) => [keyOf(r), r.stagedQty]));
  const chosen = rows.filter((r) => (values[keyOf(r)] ?? '') !== '');
  const check = (): string | null => {
    if (!customerId) return tx.chooseTheCustomer;
    if (chosen.length === 0) return tx.enterOneStaged;
    for (const r of chosen) {
      const q = values[keyOf(r)]!;
      const name = `${r.short} ${r.lotNo ?? tx.noLot}`;
      if (!/^\d+(\.\d+)?$/.test(q) || scaled(q) <= 0n) return tx.lotAboveZero(name);
      const precision = unitPrecisionError(q, r.uomCode, r.uomDecimals);
      if (precision) return tx.lotProblem(name, precision);
      if (scaled(q) > scaled(r.stagedQty)) return tx.onlyStagedFor(name, formatQty(r.stagedQty, r.uomCode));
    }
    return null;
  };
  const ship = async () => {
    const r = (await call(() =>
      api.POST('/delivery/shipments', {
        params: { header: { 'Idempotency-Key': key.current } },
        body: {
          plantId: plant,
          customerId,
          vehicleNo: vehicle.trim() || null,
          driverName: driver.trim() || null,
          note: note.trim() || null,
          lines: chosen.map((x) => ({ ...x.demand, stockLineId: x.stockLineId, qty: values[keyOf(x)]! })),
        },
      }),
    )) as Posted;
    key.current = `shp-${crypto.randomUUID()}`;
    setQty(null);
    setVehicle('');
    setDriver('');
    setNote('');
    setProblem(null);
    setNotice(r.data.replayed ? tx.alreadyShipped(r.data.docNo) : tx.wasShipped(r.data.docNo));
    void client.invalidateQueries({ queryKey: ['master'] });
  };
  const customer = (customers.data ?? []).find((c) => c.id === customerId);

  return (
    <EnterprisePage
      title={tx.ship}
      actions={
        <Button onClick={() => router.push('/delivery/shipments')}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          {tx.allShipments}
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
        >
          {kind === 'REPLACEMENT' ? tx.replacementCounts : tx.deliveredCounts}
        </InlineAlert>
      ) : null}
      {problem ? (
        <InlineAlert tone="danger" title={tx.notShipped} className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      <Card className="mb-4">
        <CardHeader>
          <CardTitle>{tx.shipment}</CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
            {plants.length > 1 ? (
              <Field label={tx.plant} required>
                {(control) => (
                  <Select
                    {...control}
                    value={plant}
                    onValueChange={(v) => {
                      setPlantId(v);
                      setQty(null);
                    }}
                    options={plants.map((p) => ({ value: p.id, label: `${p.code} · ${p.name}` }))}
                  />
                )}
              </Field>
            ) : null}
            <Field label={tx.customer} required>
              {(control) => (
                <Select
                  {...control}
                  value={customerId}
                  onValueChange={(v) => {
                    setCustomerId(v);
                    setQty(null);
                    setProblem(null);
                  }}
                  placeholder={customers.isPending ? tx.loadingDots : tx.chooseCustomer}
                  options={(customers.data ?? []).map((c) => ({ value: c.id, label: `${c.code} · ${c.name}` }))}
                />
              )}
            </Field>
            <Field label={tx.ships} required>
              {(control) => (
                <Select
                  {...control}
                  value={kind}
                  onValueChange={(v) => {
                    setKind(v as Kind);
                    setQty(null);
                    setProblem(null);
                  }}
                  options={optionsOf(tx.shipmentKinds)}
                />
              )}
            </Field>
            <Field label={tx.vehicleNumber}>
              {(control) => <Input {...control} maxLength={30} value={vehicle} onChange={(e) => setVehicle(e.target.value)} />}
            </Field>
            <Field label={tx.driver}>{(control) => <Input {...control} maxLength={80} value={driver} onChange={(e) => setDriver(e.target.value)} />}</Field>
            <Field label={tx.note} className="col-span-2 max-md:col-span-1">
              {(control) => <Input {...control} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}
            </Field>
          </div>
        </CardContent>
      </Card>

      {customerId ? (
        <Card>
          <CardHeader>
            <CardTitle>{tx.stagedFor(customer?.code ?? tx.theCustomer)}</CardTitle>
          </CardHeader>
          <CardContent>
            {staged.isError ? <InlineAlert tone="danger" title={tx.stagedNotLoaded} className="mb-3" /> : null}
            {staged.isPending ? (
              <LoadingState title={tx.loadingStaged} />
            ) : rows.length === 0 ? (
              <EmptyState title={tx.nothingStaged} />
            ) : (
              <ul className="m-0 flex list-none flex-col divide-y divide-line p-0">
                {rows.map((r) => (
                  <li key={keyOf(r)} className="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_160px] items-center gap-3 py-3 first:pt-0 max-md:grid-cols-1">
                    <div className="min-w-0 text-[13.5px]">
                      <span className="font-mono text-ink">{r.name}</span>
                      <div className="text-[13px] text-ink-2">
                        {tx.itemDue(r.itemCode, formatDay(r.due))}
                        {r.po ? tx.poNote(r.po) : ''}
                      </div>
                    </div>
                    <div className="text-[13px] text-ink-2 tabular-nums">
                      {r.locationCode} · <span className="font-mono text-ink">{r.lotNo ?? tx.noLot}</span> ·{' '}
                      {tx.stagedToDeliver(formatQty(r.stagedQty, r.uomCode), r.outstandingQty)}
                    </div>
                    <Field label={tx.shipIn(r.uomCode)}>
                      {(control) => (
                        <Input
                          {...control}
                          aria-label={tx.shipLine(r.short, r.lotNo ?? tx.noLot, r.uomCode)}
                          inputMode="decimal"
                          className="tabular-nums"
                          value={values[keyOf(r)] ?? ''}
                          onChange={(e) => setQty({ ...values, [keyOf(r)]: e.target.value.trim() })}
                        />
                      )}
                    </Field>
                  </li>
                ))}
              </ul>
            )}
            <div className="mt-4 flex justify-end">
              <Button
                variant="primary"
                disabled={rows.length === 0}
                onClick={() => {
                  const why = check();
                  setProblem(why);
                  if (!why) setConfirming(true);
                }}
              >
                {tx.ship}
              </Button>
            </div>
          </CardContent>
        </Card>
      ) : null}

      <ConfirmDialog
        open={confirming}
        onOpenChange={(v) => (v ? undefined : setConfirming(false))}
        title={tx.askShip(chosen.length, customer?.code ?? tx.theCustomer, vehicle.trim() ? tx.onVehicle(vehicle.trim()) : '')}
        description={tx.shipNote(chosen.map((r) => `${r.short} ${values[keyOf(r)]} ${r.uomCode}`).join(', '))}
        confirmLabel={tx.ship}
        onConfirm={async () => {
          try {
            await ship();
          } catch (e) {
            setProblem(refusal(e, tx.couldNotShip));
          }
          setConfirming(false);
        }}
      />
    </EnterprisePage>
  );
}
