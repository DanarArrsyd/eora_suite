'use client';

import * as React from 'react';
import Link from 'next/link';
import { useMe } from '@eora/features/auth';
import type { EoraColumn } from '@eora/features/patterns';
import { LoadingState, useText } from '@eora/ui';
import { Quantity } from '@/components/quantity';
import { MasterScreen } from '@/modules/master/master-screen';
import { partColumns, type PartIdentity } from '@/modules/master/part-identity';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryOptions } from '@/modules/master/source';
import type { MasterResource, MasterRow } from '@/modules/master/types';
import { inventoryText, type InventoryTexts } from './text';

/*
 * Part Stock (D-171, doc 57 §3): one row per part, from raw material to FG, read from the ledger. Readers of demand also see
 * the kanban of the day; the server refuses those columns to everyone else, so they are not shown as zero.
 */

export type PartStockRow = MasterRow &
  PartIdentity & {
    itemId: string;
    name: string;
    plantCode: string;
    uomCode: string;
    materialCount: number;
    materialShared: boolean;
    materialUom: string | null;
    rmQty: number | null;
    estimatedPcs: number | null;
    atProductionQty: number | null;
    pendingQc: number;
    qcReleased: number;
    onHold: number;
    inRepair: number;
    fg: number;
    kanbanToday?: number;
    deliveredToday?: number;
    remainingToday?: number;
    overdue?: number;
  };

const DEMAND = 'demand.sales_order.view';

export const partStock = (tx: InventoryTexts, demand: boolean): MasterResource<PartStockRow> => {
  // finished parts are counted in pieces: the unit is written only when it is another one, so the row fits the screen
  const pcs = (id: keyof PartStockRow & string, header: string, sortable = false): EoraColumn<PartStockRow> => ({
    id,
    header,
    numeric: true,
    sortable,
    cell: (r) => <Quantity value={r[id] as number | null} uom={r.uomCode === 'PCS' ? '' : r.uomCode} decimals={r.uomCode === 'PCS' ? 0 : undefined} />,
  });
  /** A quantity of the part's one material; with several, each has its own row in Stock Overview. */
  const material = (r: PartStockRow, qty: number | null) =>
    r.materialCount > 1 ? tx.materialsCount(r.materialCount) : <Quantity value={qty} uom={r.materialUom ?? ''} />;
  return {
    id: 'part-stock',
    resource: demand ? 'inventory.part_stock_demand' : 'inventory.part_stock',
    permission: { view: 'inventory.stock.view', create: 'inventory.stock.view', label: tx.stockNoun },
    noCreate: true,
    title: tx.partStock,
    itemLabel: tx.parts,
    singular: tx.partNoun,
    searchPlaceholder: tx.searchPart,
    rowLabel: (r) => `${r.code} ${r.name}`,
    openHref: (r) => `/inventory/stock-overview?q=${encodeURIComponent(r.code)}`,
    defaultSort: [{ id: 'code', desc: false }],
    filters: [
      PLANT_FILTER,
      {
        key: 'customerId',
        type: 'select',
        source: 'api',
        label: tx.customer,
        loadOptions: (_deps, signal) => queryOptions('core.customers', (r) => `${String(r.code)} · ${String(r.name)}`, {}, signal),
      },
      ...(demand
        ? [
            {
              key: 'shortForKanban',
              type: 'select' as const,
              source: 'static' as const,
              label: tx.kanban,
              options: [
                { value: 'true', label: tx.shortForKanban },
                { value: 'false', label: tx.enoughForKanban },
              ],
            },
          ]
        : []),
    ],
    filterPermissions: { plantId: 'master.org.view', customerId: 'master.part.view' },
    defaultHidden: ['plantCode', 'onHold'],
    columns: [
      { id: 'name', header: tx.partName, lead: true, textCol: true, sortable: true, cell: (r) => r.name, title: (r) => r.name },
      ...partColumns<PartStockRow>({ partNo: tx.partNo, spec: tx.materialSpec }),
      { id: 'code', header: tx.partId, sortable: true, cell: (r) => <span className="font-mono">{r.code}</span> },
      { id: 'customerCodes', header: tx.customer, cell: (r) => r.customerCodes ?? '—' },
      { id: 'plantCode', header: tx.plant, sortable: true, cell: (r) => r.plantCode },
      {
        id: 'rmQty',
        header: tx.rawMaterial,
        numeric: true,
        cell: (r) => material(r, r.rmQty),
        // the same stock stands on the row of every part that uses it: never add the column up
        sub: (r) => (r.materialShared ? tx.sharedMaterial : undefined),
      },
      pcs('estimatedPcs', tx.enoughForPcs),
      { id: 'atProductionQty', header: tx.atProduction, numeric: true, cell: (r) => material(r, r.atProductionQty) },
      pcs('pendingQc', tx.waitingQc),
      pcs('qcReleased', tx.qcReleased),
      pcs('onHold', tx.onHold),
      pcs('inRepair', tx.inRepair),
      { ...pcs('fg', tx.fg, true), critical: true },
      ...(demand
        ? [
            pcs('overdue', tx.overdue),
            {
              ...pcs('kanbanToday', tx.kanbanToday),
              // the days of the part are in the Kanban table
              cell: (r: PartStockRow) => (
                <Link className="text-link hover:underline" href={`/demand/kanban?q=${encodeURIComponent(r.code)}`}>
                  <Quantity value={r.kanbanToday} uom={r.uomCode === 'PCS' ? '' : r.uomCode} decimals={r.uomCode === 'PCS' ? 0 : undefined} />
                </Link>
              ),
            },
            pcs('deliveredToday', tx.delivered),
            pcs('remainingToday', tx.stillToDeliver, true),
          ]
        : []),
    ],
    fields: [],
    blank: {},
    toForm: () => ({}),
    create: () => Promise.reject(new Error('Part stock is read from the ledger.')),
    update: () => Promise.reject(new Error('Part stock is read from the ledger.')),
  };
};

export function PartStockScreen() {
  const tx = useText(inventoryText);
  const me = useMe();
  const demand = me.data?.permissions.includes(DEMAND) ?? false;
  const config = React.useMemo(() => partStock(tx, demand), [tx, demand]);
  // the permission decides which list is read, so nothing is asked before it is known
  if (me.isPending) return <LoadingState title={tx.loading} />;
  return <MasterScreen key={config.resource} config={config} />;
}
