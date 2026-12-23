'use client';

import { Badge } from '@eora/ui';
import type { FilterField } from '@eora/features/patterns';
import { TextScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryOptions } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { formatQty } from '@/components/format';
import { labelOf, optionsOf } from '@/components/text/fields';
import { deliveryText, type DeliveryTexts } from './text';

/*
 * A10 PR-3 (doc 45 §3.4, D-152): Delivery → Customer Findings — what customers sent back, per part, month and reason, and
 * what was replaced, is still owed or was waived. A reversed return is not a finding.
 */

type FindingRow = {
  id: string;
  /** Required by the shared list; a report row has neither, so the drawer has its own title. */
  code: string;
  version: number;
  month: string;
  plantCode: string;
  customerCode: string;
  customerName: string;
  itemCode: string;
  itemName: string;
  reasonCode: string;
  returns: number;
  returnedQty: string;
  replacedQty: string;
  owedQty: string;
  waivedQty: string;
  replacement: 'OPEN' | 'DONE';
  uomCode: string;
};

const monthLabel = (day: string) =>
  new Intl.DateTimeFormat('en-GB', { month: 'short', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${day.slice(0, 7)}-01T00:00:00Z`));

/** The last 24 months, newest first, as the query reads a month: its first day. */
const months = () => {
  const now = new Date();
  return Array.from({ length: 24 }, (_, n) => {
    const day = new Date(Date.UTC(now.getFullYear(), now.getMonth() - n, 1)).toISOString().slice(0, 10);
    return { value: day, label: monthLabel(day) };
  });
};

const customerFilter = (tx: DeliveryTexts): FilterField => ({
  key: 'customerId',
  type: 'entity',
  entity: 'customer',
  label: tx.customer,
  loadOptions: (_deps, signal) => queryOptions('core.customers', (r) => `${String(r.code)} · ${String(r.name)}`, {}, signal),
});

const replacementStates = (tx: DeliveryTexts) => [
  { value: 'OPEN', label: tx.stillOwed },
  { value: 'DONE', label: tx.settled },
];

export const customerFindings = (tx: DeliveryTexts): MasterResource<FindingRow> => ({
  id: 'customer-findings',
  resource: 'delivery.customer_findings',
  permission: { view: 'delivery.customer_return.view', create: 'delivery.customer_return.post', label: tx.findingsNoun },
  noCreate: true,
  title: tx.customerFindings,
  itemLabel: tx.findings,
  singular: tx.findingOne,
  searchPlaceholder: tx.searchPart,
  rowLabel: (r) => `${monthLabel(r.month)} ${r.customerCode} ${r.itemCode}`,
  drawerTitle: (r) => `${monthLabel(r.month)} · ${r.customerCode} · ${r.itemCode}`,
  defaultSort: [{ id: 'month', desc: true }],
  filters: [
    PLANT_FILTER,
    { key: 'month', type: 'select', source: 'static', label: tx.month, options: months() },
    customerFilter(tx),
    { key: 'reasonCode', type: 'multiselect', source: 'static', label: tx.reason, options: optionsOf(tx.returnReasons) },
    { key: 'replacement', type: 'multiselect', source: 'static', label: tx.replacement, options: replacementStates(tx) },
  ],
  filterPermissions: { plantId: 'master.org.view', customerId: 'master.part.view' },
  columns: [
    { id: 'month', header: tx.month, lead: true, sortable: true, cell: (r) => monthLabel(r.month) },
    { id: 'customerCode', header: tx.customer, sortable: true, cell: (r) => r.customerCode, title: (r) => r.customerName },
    { id: 'itemName', header: tx.partName, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'itemCode', header: tx.partNo, sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'reasonCode', header: tx.reason, cell: (r) => labelOf(tx.returnReasons, r.reasonCode) },
    { id: 'returns', header: tx.returnsHeader, numeric: true, cell: (r) => r.returns },
    { id: 'returnedQty', header: tx.returnedQty, numeric: true, critical: true, cell: (r) => formatQty(r.returnedQty, r.uomCode) },
    { id: 'replacedQty', header: tx.replaced, numeric: true, cell: (r) => formatQty(r.replacedQty, r.uomCode) },
    { id: 'owedQty', header: tx.stillOwed, numeric: true, cell: (r) => formatQty(r.owedQty, r.uomCode) },
    { id: 'waivedQty', header: tx.waived, numeric: true, cell: (r) => formatQty(r.waivedQty, r.uomCode) },
    {
      id: 'replacement',
      header: tx.replacement,
      cell: (r) => (r.replacement === 'OPEN' ? <Badge tone="warning">{tx.stillOwed}</Badge> : <Badge tone="success">{tx.settled}</Badge>),
    },
  ],
  facts: (r) => [
    { label: tx.month, value: monthLabel(r.month) },
    { label: tx.plant, value: r.plantCode },
    { label: tx.customer, value: `${r.customerCode} · ${r.customerName}` },
    { label: tx.part, value: `${r.itemCode} · ${r.itemName}` },
    { label: tx.reason, value: labelOf(tx.returnReasons, r.reasonCode) },
    { label: tx.returnedQty, value: tx.returnedInReturns(formatQty(r.returnedQty, r.uomCode), r.returns) },
    { label: tx.replaced, value: formatQty(r.replacedQty, r.uomCode) },
    { label: tx.stillOwed, value: formatQty(r.owedQty, r.uomCode) },
    { label: tx.waived, value: formatQty(r.waivedQty, r.uomCode) },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error(tx.findingsReadOnly)),
  update: () => Promise.reject(new Error(tx.findingsReadOnly)),
  readOnly: () => tx.findingsReadOnly,
});

/** Delivery → Customer Findings. */
export function CustomerFindingsScreen() {
  return <TextScreen texts={deliveryText} config={customerFindings} />;
}
