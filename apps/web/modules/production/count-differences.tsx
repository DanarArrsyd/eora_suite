'use client';

import * as React from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { useQuery } from '@tanstack/react-query';
import { api, call } from '@eora/features/auth';
import { Badge, InlineAlert, useText } from '@eora/ui';
import { formatDay } from '@/components/format';
import { Quantity } from '@/components/quantity';
import { TextScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryOptions, querySource } from '@/modules/master/source';
import type { MasterResource, MasterRow } from '@/modules/master/types';
import { causeOptions, type Cause } from './floor/difference';
import { productionText, type ProductionTexts } from './text';

/*
 * Count differences (D-173 (7), doc 58 P-16): pieces of a process that a count did not find, by the date it found them. The
 * quantity comes from its document and never changes here; the reason may be filled in at any time and holds nothing up.
 */

type DifferenceRow = MasterRow & {
  date: string;
  plantCode: string;
  itemCode: string;
  itemName: string;
  processName: string;
  workCenterCode: string;
  workOrderId: string;
  workOrderCode: string;
  documentCode: string;
  lotNo: string | null;
  qty: string;
  uomCode: string;
  cause: Cause | null;
  causeMissing: boolean;
  note: string | null;
  countedByName: string | null;
  causeByName: string | null;
};

const BASE = '/production/count-differences';

export const countDifferences = (tx: ProductionTexts): MasterResource<DifferenceRow> => ({
  id: 'count-differences',
  resource: 'production.count_differences',
  permission: { view: 'production.run.view', create: 'production.posting.post', label: tx.differences.noun },
  noCreate: true,
  title: tx.differences.title,
  itemLabel: tx.differences.many,
  singular: tx.differences.one,
  searchPlaceholder: tx.differences.search,
  rowLabel: (r) => `${r.itemName} ${r.processName} ${r.workOrderCode} ${formatDay(r.date)}`,
  defaultSort: [{ id: 'date', desc: true }],
  filters: [
    {
      key: 'causeMissing',
      type: 'select',
      source: 'static',
      label: tx.differences.reason,
      options: [
        { value: 'true', label: tx.floor.reasonLater },
        { value: 'false', label: tx.differences.filledIn },
      ],
    },
    PLANT_FILTER,
    { key: 'date', type: 'daterange', label: tx.differences.date },
    {
      key: 'workCenterId',
      type: 'select',
      source: 'api',
      label: tx.workCenter,
      loadOptions: (_deps, signal) => queryOptions('core.work_centers', (r) => `${String(r.code)} · ${String(r.name)}`, {}, signal),
    },
  ],
  filterPermissions: { plantId: 'master.org.view', workCenterId: 'master.org.view' },
  defaultHidden: ['plantCode', 'documentCode', 'lotNo', 'countedByName'],
  columns: [
    { id: 'itemName', header: tx.partName, lead: true, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName },
    { id: 'date', header: tx.differences.date, sortable: true, critical: true, cell: (r) => formatDay(r.date) },
    { id: 'processName', header: tx.process, sortable: true, cell: (r) => r.processName },
    { id: 'qty', header: tx.differences.quantity, numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    {
      id: 'cause',
      header: tx.differences.reason,
      critical: true,
      cell: (r) => (r.cause ? tx.floor.causes[r.cause] : <Badge tone="warning">{tx.floor.reasonLater}</Badge>),
      sub: (r) => r.note ?? undefined,
    },
    { id: 'workOrderCode', header: tx.workOrder, sortable: true, cell: (r) => <span className="font-mono">{r.workOrderCode}</span> },
    { id: 'workCenterCode', header: tx.workCenter, sortable: true, cell: (r) => r.workCenterCode },
    { id: 'plantCode', header: tx.plant, sortable: true, cell: (r) => r.plantCode },
    { id: 'documentCode', header: tx.differences.document, cell: (r) => <span className="font-mono">{r.documentCode}</span> },
    { id: 'lotNo', header: tx.lot, cell: (r) => r.lotNo ?? '—' },
    { id: 'countedByName', header: tx.differences.countedBy, cell: (r) => r.countedByName ?? '—' },
  ],
  fields: [
    { key: 'cause', label: tx.differences.reason, kind: 'select', required: true, options: causeOptions(tx) },
    { key: 'note', label: tx.note, kind: 'text', maxLength: 500 },
  ],
  blank: { cause: '', note: '' },
  toForm: (r) => ({ cause: r.cause ?? '', note: r.note ?? '' }),
  rowAction: { label: tx.differences.fillIn, permission: 'production.posting.post', deniedReason: tx.differences.onlyLeader },
  drawerTitle: (r) => tx.differences.of(r.itemName, formatDay(r.date)),
  facts: (r) => [
    { label: tx.differences.quantity, value: <Quantity value={r.qty} uom={r.uomCode} /> },
    { label: tx.differences.date, value: formatDay(r.date) },
    { label: tx.process, value: `${r.processName} · ${r.workCenterCode}` },
    { label: tx.workOrder, value: <span className="font-mono">{r.workOrderCode}</span> },
    { label: tx.differences.document, value: <span className="font-mono">{r.documentCode}</span> },
    { label: tx.differences.countedBy, value: r.countedByName ?? '—' },
    ...(r.causeByName ? [{ label: tx.differences.filledInBy, value: r.causeByName }] : []),
  ],
  savedMessage: () => tx.differences.saved,
  savedNote: tx.differences.savedNote,
  create: () => Promise.reject(new Error('A difference is recorded with the posting that found it.')),
  update: (r, v) =>
    call(() =>
      api.PATCH('/production/count-differences/{difference}', {
        params: { path: { difference: r.id } },
        headers: { 'If-Match': `"${r.version}"` },
        body: { cause: v.cause as Cause, note: v.note?.trim() || null },
      }),
    ),
});

/** Opened from the menu it starts with what still needs a reason; clearing the filter then shows them all. */
export function CountDifferencesScreen() {
  const router = useRouter();
  const params = useSearchParams();
  const fresh = React.useRef(!params?.toString());
  React.useEffect(() => {
    if (fresh.current) router.replace(`${BASE}?f.causeMissing=true`);
    fresh.current = false;
  }, [router]);
  return <TextScreen texts={productionText} config={countDifferences} />;
}

/** On the Production page: how many still have no reason, only while there are any. */
export function OpenDifferences({ plant }: { plant: string }) {
  const tx = useText(productionText);
  const open = useQuery({
    queryKey: ['master', 'production.count_differences', 'open', plant],
    queryFn: ({ signal }) =>
      querySource<DifferenceRow>('production.count_differences').list(
        { filters: { plantId: plant, causeMissing: 'true' }, search: '', sort: [], page: 1, pageSize: 1, view: '' },
        signal,
      ),
    enabled: !!plant,
  });
  const n = open.data?.meta.total ?? 0;
  if (!n) return null;
  return (
    <InlineAlert
      tone="warning"
      title={tx.differences.openCount(n)}
      className="mb-4"
      action={
        <Link
          className="text-[13px] font-medium text-link hover:underline max-md:inline-flex max-md:min-h-11 max-md:items-center"
          href={`${BASE}?f.causeMissing=true&f.plantId=${plant}`}
        >
          {tx.differences.see}
        </Link>
      }
    />
  );
}
