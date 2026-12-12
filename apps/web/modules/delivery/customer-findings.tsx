'use client';

import { Badge } from '@eora/ui';
import type { FilterField } from '@eora/features/patterns';
import { MasterScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryOptions } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { formatQty } from '@/components/format';
import { REASONS } from './customer-returns';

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

const CUSTOMER: FilterField = {
  key: 'customerId',
  type: 'entity',
  entity: 'customer',
  label: 'Customer',
  loadOptions: (_deps, signal) => queryOptions('core.customers', (r) => `${String(r.code)} · ${String(r.name)}`, {}, signal),
};

const REPLACEMENT = [
  { value: 'OPEN', label: 'Still owed' },
  { value: 'DONE', label: 'Settled' },
];

export const CUSTOMER_FINDINGS: MasterResource<FindingRow> = {
  id: 'customer-findings',
  resource: 'delivery.customer_findings',
  permission: { view: 'delivery.customer_return.view', create: 'delivery.customer_return.post', label: 'customer findings' },
  noCreate: true,
  title: 'Customer Findings',
  itemLabel: 'findings',
  singular: 'finding',
  searchPlaceholder: 'Search part…',
  rowLabel: (r) => `${monthLabel(r.month)} ${r.customerCode} ${r.itemCode}`,
  drawerTitle: (r) => `${monthLabel(r.month)} · ${r.customerCode} · ${r.itemCode}`,
  defaultSort: [{ id: 'month', desc: true }],
  filters: [
    PLANT_FILTER,
    { key: 'month', type: 'select', source: 'static', label: 'Month', options: months() },
    CUSTOMER,
    { key: 'reasonCode', type: 'multiselect', source: 'static', label: 'Reason', options: REASONS },
    { key: 'replacement', type: 'multiselect', source: 'static', label: 'Replacement', options: REPLACEMENT },
  ],
  filterPermissions: { plantId: 'master.org.view', customerId: 'master.part.view' },
  columns: [
    { id: 'month', header: 'Month', lead: true, sortable: true, cell: (r) => monthLabel(r.month) },
    { id: 'customerCode', header: 'Customer', sortable: true, cell: (r) => r.customerCode, title: (r) => r.customerName },
    { id: 'itemName', header: 'Part name', textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'itemCode', header: 'Part no.', sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'reasonCode', header: 'Reason', cell: (r) => REASONS.find((x) => x.value === r.reasonCode)?.label ?? r.reasonCode },
    { id: 'returns', header: 'Returns', numeric: true, cell: (r) => r.returns },
    { id: 'returnedQty', header: 'Returned', numeric: true, critical: true, cell: (r) => formatQty(r.returnedQty, r.uomCode) },
    { id: 'replacedQty', header: 'Replaced', numeric: true, cell: (r) => formatQty(r.replacedQty, r.uomCode) },
    { id: 'owedQty', header: 'Still owed', numeric: true, cell: (r) => formatQty(r.owedQty, r.uomCode) },
    { id: 'waivedQty', header: 'Waived', numeric: true, cell: (r) => formatQty(r.waivedQty, r.uomCode) },
    {
      id: 'replacement',
      header: 'Replacement',
      cell: (r) => (r.replacement === 'OPEN' ? <Badge tone="warning">Still owed</Badge> : <Badge tone="success">Settled</Badge>),
    },
  ],
  facts: (r) => [
    { label: 'Month', value: monthLabel(r.month) },
    { label: 'Plant', value: r.plantCode },
    { label: 'Customer', value: `${r.customerCode} · ${r.customerName}` },
    { label: 'Part', value: `${r.itemCode} · ${r.itemName}` },
    { label: 'Reason', value: REASONS.find((x) => x.value === r.reasonCode)?.label ?? r.reasonCode },
    { label: 'Returned', value: `${formatQty(r.returnedQty, r.uomCode)} in ${r.returns} ${r.returns === 1 ? 'return' : 'returns'}` },
    { label: 'Replaced', value: formatQty(r.replacedQty, r.uomCode) },
    { label: 'Still owed', value: formatQty(r.owedQty, r.uomCode) },
    { label: 'Waived', value: formatQty(r.waivedQty, r.uomCode) },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Findings come from customer returns.')),
  update: () => Promise.reject(new Error('Findings come from customer returns.')),
  readOnly: () => 'Findings come from customer returns.',
};

/** Delivery → Customer Findings. */
export function CustomerFindingsScreen() {
  return <MasterScreen config={CUSTOMER_FINDINGS} />;
}
