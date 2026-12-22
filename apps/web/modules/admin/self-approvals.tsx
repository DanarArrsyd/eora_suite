'use client';

import { MasterScreen } from '@/modules/master/master-screen';
import type { MasterResource } from '@/modules/master/types';
import { when } from '@/modules/master/version-ui';

/*
 * A19 (doc 55 S-3/S-6, D-167): Administration → Self-Approvals. Everything the Supervisor decided on their own work while
 * single-operator mode was on, to review later: the record, its status now, who and when. A rejection of one's own
 * request is listed too (doc 55 §7). Read with the audit permission.
 */

type SelfApprovalRow = {
  id: string;
  code: string;
  version: number;
  subjectType: string;
  subjectId: string;
  subjectLabel: string | null;
  subjectDetail: string | null;
  subjectStatus: string | null;
  link: string | null;
  actorName: string | null;
  at: string;
};

const KINDS: Record<string, string> = {
  bom_version: 'BOM version',
  routing_version: 'Routing version',
  bom_routing_map: 'BOM–routing map',
  conversion_profile_version: 'Conversion profile',
  item_weight: 'Net weight',
  inventory_document: 'Inventory document',
  inventory_period: 'Inventory period',
  mps_version: 'MPS',
  work_order: 'Work order',
  recon_case: 'Reconciliation case',
  replacement_obligation: 'Replacement obligation',
  unplanned_output_report: 'Output without a work order',
};

/** Document types an inventory document can be, in words. */
const DOC_TYPES: Record<string, string> = {
  STOCK_ADJUSTMENT: 'Stock adjustment',
  REVERSAL: 'Reversal',
  OPENING_BALANCE: 'Opening balance',
  RETURN_TO_SENDER: 'Return to sender',
  FG_RECALL: 'FG back to repair',
  QC_DISPOSITION: 'Quality decision',
  WO_CLOSE_EXCEPTION: 'WO close exception',
  MAT_RETURN: 'Material return',
};

const words = (s: string) => s.charAt(0) + s.slice(1).toLowerCase().replaceAll('_', ' ');

export const SELF_APPROVALS: MasterResource<SelfApprovalRow> = {
  id: 'self-approvals',
  resource: 'core.self_approvals',
  permission: { view: 'core.audit.view', create: 'core.audit.view', label: 'self-approvals' },
  noCreate: true,
  title: 'Self-Approvals',
  itemLabel: 'self-approvals',
  singular: 'self-approval',
  searchPlaceholder: 'Search…',
  rowLabel: (r) => `${KINDS[r.subjectType] ?? r.subjectType} ${r.subjectLabel ?? ''}`,
  // the record's own page; one without a page of its own stays on this list
  openHref: (r) => r.link ?? '/admin/self-approvals',
  defaultSort: [{ id: 'at', desc: true }],
  filters: [
    {
      key: 'subjectType',
      type: 'multiselect',
      source: 'static',
      label: 'Record',
      options: Object.entries(KINDS).map(([value, label]) => ({ value, label })),
    },
  ],
  columns: [
    { id: 'at', header: 'When', lead: true, sortable: true, cell: (r) => when(r.at) },
    {
      id: 'subjectType',
      header: 'Record',
      cell: (r) =>
        r.subjectType === 'inventory_document' && r.subjectDetail
          ? (DOC_TYPES[r.subjectDetail] ?? words(r.subjectDetail))
          : (KINDS[r.subjectType] ?? r.subjectType),
    },
    { id: 'subjectLabel', header: 'Number', cell: (r) => (r.subjectLabel ? <span className="font-mono">{r.subjectLabel}</span> : '—') },
    { id: 'subjectStatus', header: 'Status now', cell: (r) => (r.subjectStatus ? words(r.subjectStatus) : '—') },
    { id: 'actorName', header: 'Decided by', cell: (r) => r.actorName ?? '—' },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Self-approvals are recorded by the system.')),
  update: () => Promise.reject(new Error('Self-approvals are recorded by the system.')),
  readOnly: () => 'Self-approvals are recorded by the system and never change.',
};

export function SelfApprovalsScreen() {
  return <MasterScreen config={SELF_APPROVALS} />;
}
