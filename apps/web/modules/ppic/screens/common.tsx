import * as React from 'react';
import type { FilterField } from '@eora/features/patterns';
import { QuantityWithUom } from '@/components/quantity';
import { queryOptions } from '@/modules/master/source';
import { CUSTOMERS, PARTS } from '../mock/world';
import { PLANT_FIELD } from '../components/ct-screen';

export { PLANT_FIELD };
export const q = (value: number, uom: string) => <QuantityWithUom value={value} uom={uom} />;
/** Code · name; a live row brings its own name (D-146), a mock row takes it from the sample world. */
export const partLabel = (p: string, name?: string) => `${p} · ${name ?? PARTS[p]?.name ?? ''}`;
export const partName = (p: string, name?: string) => name ?? PARTS[p]?.name ?? '—';
export const customerLabel = (c: string, name?: string) => (name ? `${c} · ${name}` : (CUSTOMERS[c] ?? c));

export const CUSTOMER_FIELD: FilterField = {
  key: 'customer',
  type: 'select',
  source: 'static',
  label: 'Customer',
  options: Object.entries(CUSTOMERS).map(([value, label]) => ({ value, label })),
};
export const PART_FIELD: FilterField = {
  key: 'part',
  type: 'select',
  source: 'static',
  label: 'Part',
  options: Object.keys(PARTS).map((value) => ({ value, label: partLabel(value) })),
};
export const DUE_FIELD: FilterField = { key: 'due', type: 'daterange', label: 'Due date' };

/* Live screens (D-146): the server filters by id, the plant chip comes from the reader's own plants. */
export const LIVE_PLANT_FIELD: FilterField = {
  key: 'plantId',
  type: 'entity',
  entity: 'plant',
  label: 'Plant',
  loadOptions: (_deps, signal) => queryOptions('core.plants', (r) => `${String(r.code)} · ${String(r.name)}`, {}, signal),
};
export const LIVE_CUSTOMER_FIELD: FilterField = {
  key: 'customerId',
  type: 'entity',
  entity: 'customer',
  label: 'Customer',
  loadOptions: (_deps, signal) => queryOptions('core.customers', (r) => `${String(r.code)} · ${String(r.name)}`, {}, signal),
};
export const LIVE_PART_FIELD: FilterField = {
  key: 'itemId',
  type: 'entity',
  entity: 'part',
  label: 'Part',
  loadOptions: (_deps, signal) =>
    queryOptions('core.items', (r) => `${String(r.code)} · ${String(r.name)}`, { itemType: ['FINISHED', 'SEMI_FINISHED'] }, signal),
};
export const LIVE_DUE_FIELD: FilterField = { key: 'dueDate', type: 'daterange', label: 'Due date' };
export const SHIFT_FIELD: FilterField = {
  key: 'shift',
  type: 'select',
  source: 'static',
  label: 'Shift',
  options: [
    { value: 'S1', label: 'Shift 1' },
    { value: 'S2', label: 'Shift 2' },
    { value: 'S3', label: 'Shift 3' },
  ],
};

/** Planned module pages used as drill targets (they re-check permission and say when they are delivered). */
export const HREF = {
  customerPo: '/demand/customer-po',
  salesOrders: '/ppic/sales-orders',
  schedules: '/ppic/delivery-schedules',
  forecast: '/ppic/forecast',
  deliveryOrders: '/delivery/delivery-orders',
  shipments: '/delivery/shipments',
  rawMaterial: '/inventory/raw-material',
  movements: '/inventory/movements',
  allocations: '/inventory/allocations',
  finishedGoods: '/inventory/finished-goods',
  fgReceipt: '/warehouse/fg-receipt',
  workOrders: '/ppic/work-orders',
  runs: '/production/runs',
  postings: '/production/postings',
  measurements: '/production/measurements',
  inspectionLots: '/quality/inspection-lots',
  remnants: '/materials/remnants',
  materialIssue: '/materials/material-issue',
  cases: '/traceability/reconciliation-cases',
  backwardTrace: '/traceability/backward-trace',
};
