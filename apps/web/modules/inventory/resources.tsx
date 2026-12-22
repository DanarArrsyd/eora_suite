import { api, call } from '@eora/features/auth';
import { DomainStatusBadge, STATUS_CATALOGUE, statusEntry, type FilterField } from '@eora/features/patterns';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryOptions } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { ownerFilter, ownerFilters, ownerColumn, ownerFact } from '@/modules/inventory/owner';
import { unitPrecisionError } from '@/modules/materials/resources';
import { Quantity } from '@/components/quantity';
import { formatQty } from '@/components/format';
import { labelOf, optionsOf } from '@/components/text/fields';
import type { InventoryTexts } from './text';

/*
 * M3 step 4 (doc 32 §1.4, D-048, D-098): Inventory → Stock Overview on the live API. Every balance above zero from the
 * ledger; Transfer moves part or all of a line to another location of the same kind in the plant, status unchanged.
 */

type StockStatus = keyof (typeof STATUS_CATALOGUE)['stock'];

export type StockLineRow = {
  id: string;
  code: string;
  version: number;
  plantId: string;
  plantCode: string;
  warehouseCode: string | null;
  workCenterCode: string | null;
  locationId: string;
  locationCode: string;
  locationType: string;
  itemId: string;
  itemCode: string;
  itemName: string;
  lotId: string | null;
  lotNo: string | null;
  ownership: 'OWN' | 'CUSTOMER';
  ownerCode: string | null;
  supplierLotNo: string | null;
  stockStatus: StockStatus;
  qty: string;
  availableQty: string;
  uomCode: string;
  uomDecimals: number;
};

const STOCK_STATUSES = Object.keys(STATUS_CATALOGUE.stock) as StockStatus[];
const place = (r: StockLineRow) => `${r.plantCode} / ${r.warehouseCode ?? (r.workCenterCode ? `work center ${r.workCenterCode}` : '—')}`;

const filters = (tx: InventoryTexts): FilterField[] => [
  PLANT_FILTER,
  {
    key: 'itemId',
    type: 'entity',
    entity: 'material',
    label: tx.item,
    loadOptions: (_deps, signal) => queryOptions('core.items', (r) => `${String(r.code)} · ${String(r.name)}`, {}, signal),
  },
  { key: 'itemType', type: 'multiselect', source: 'static', label: tx.itemType, options: optionsOf(tx.itemTypes) },
  {
    key: 'stockStatus',
    type: 'multiselect',
    source: 'static',
    label: tx.status,
    options: STOCK_STATUSES.map((value) => ({ value, label: statusEntry('stock', value).label })),
  },
  { key: 'locationType', type: 'multiselect', source: 'static', label: tx.locationKind, options: optionsOf(tx.locationTypes) },
  ownerFilter(tx),
];

type Posted = { data: { docNo: string; replayed: boolean } };

export const stockOverview = (tx: InventoryTexts): MasterResource<StockLineRow> => ({
  id: 'stock-overview',
  resource: 'inventory.stock',
  permission: { view: 'inventory.stock.view', create: 'materials.transfer.post', label: tx.stockNoun },
  noCreate: true,
  rowAction: {
    label: tx.transfer,
    permission: 'materials.transfer.post',
    deniedReason: tx.noTransfers,
    // the destination comes from the locations list (organisation master data)
    needs: [{ permission: 'master.org.view', reason: tx.transferNeedsLocations }],
  },
  title: tx.stockOverview,
  itemLabel: tx.stockLines,
  singular: tx.stockLine,
  searchPlaceholder: tx.searchItem,
  rowLabel: (r) => tx.itemLotAtStatus(r.itemCode, r.lotNo ?? tx.noLot, r.locationCode, statusEntry('stock', r.stockStatus).label),
  drawerTitle: (r) => tx.transferItem(r.itemCode, r.lotNo ? ` lot ${r.lotNo}` : ''),
  defaultSort: [
    { id: 'itemCode', desc: false },
    { id: 'lotNo', desc: false },
    { id: 'locationCode', desc: false },
  ],
  filters: filters(tx),
  // stock is for every role; plant and item options come from master data, which some roles (operators) do not read
  filterPermissions: { plantId: 'master.org.view', itemId: 'master.part.view', owner: 'master.part.view' },
  mapFilters: ownerFilters,
  columns: [
    { id: 'itemName', header: tx.itemName, lead: true, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName ?? undefined },
    { id: 'itemCode', header: tx.itemCode, sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    {
      id: 'lotNo',
      header: tx.lot,
      sortable: true,
      cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : tx.withoutLot),
    },
    { id: 'supplierLotNo', header: tx.supplierLot, cell: (r) => r.supplierLotNo ?? '—' },
    {
      id: 'locationCode',
      header: tx.location,
      sortable: true,
      textCol: true,
      cell: (r) => r.locationCode,
      sub: (r) => labelOf(tx.locationTypes, r.locationType),
      title: (r) => `${r.locationCode} · ${labelOf(tx.locationTypes, r.locationType)}`,
    },
    { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
    { id: 'store', header: tx.warehouseOrWorkCenter, cell: (r) => r.warehouseCode ?? r.workCenterCode ?? '—' },
    ownerColumn<StockLineRow>(tx),
    { id: 'stockStatus', header: tx.status, sortable: true, cell: (r) => <DomainStatusBadge domain="stock" status={r.stockStatus} /> },
    { id: 'qty', header: tx.onHand, numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    { id: 'availableQty', header: tx.available, numeric: true, cell: (r) => <Quantity value={r.availableQty} uom={r.uomCode} /> },
  ],
  fields: [
    {
      key: 'toLocationId',
      label: tx.toLocation,
      kind: 'select',
      required: true,
      options: 'locations',
      // D-098: another location of the same kind in the plant
      optionFilter: (row) => {
        const r = row as StockLineRow;
        return { plantId: r.plantId, locationType: [r.locationType] };
      },
      hint: tx.toLocationHint,
    },
    {
      key: 'qty',
      label: tx.quantity,
      kind: 'number',
      required: true,
      decimals: 6,
      positive: true,
      hint: tx.upToAvailable,
    },
    { key: 'note', label: tx.note, kind: 'text', maxLength: 500 },
  ],
  blank: { toLocationId: '', qty: '', note: '' },
  // unrestricted stock moves only what is not allocated (BR-INV-08)
  toForm: (r) => ({ toLocationId: '', qty: r.stockStatus === 'UNRESTRICTED' ? r.availableQty : r.qty, note: '' }),
  facts: (r) => [
    { label: tx.item, value: `${r.itemCode} · ${r.itemName}` },
    ownerFact(r, tx),
    { label: tx.lot, value: r.lotNo ? `${r.lotNo}${r.supplierLotNo ? ` (supplier ${r.supplierLotNo})` : ''}` : tx.withoutLot },
    { label: tx.from, value: `${r.locationCode} · ${place(r)}` },
    { label: tx.status, value: <DomainStatusBadge domain="stock" status={r.stockStatus} /> },
    { label: tx.onHand, value: `${formatQty(r.qty, r.uomCode)}` },
    { label: tx.available, value: `${formatQty(r.availableQty, r.uomCode)}` },
  ],
  check: async (v, r): Promise<Record<string, string>> => {
    const problems: Record<string, string> = {};
    if (r && v.toLocationId === r.locationId) problems.toLocationId = tx.otherLocation;
    const qty = r && v.qty ? unitPrecisionError(v.qty, r.uomCode, r.uomDecimals) : undefined;
    if (qty) problems.qty = qty;
    else if (r?.stockStatus === 'UNRESTRICTED' && v.qty && Number(v.qty) > Number(r.availableQty)) {
      problems.qty = tx.onlyAvailable(formatQty(r.availableQty, r.uomCode));
    }
    return problems;
  },
  confirm: (v, r) => ({
    title: tx.askTransfer(v.qty ?? '', r?.uomCode ?? '', r?.locationCode ?? tx.itsLocation),
    description: tx.transferNote,
    confirmLabel: tx.transfer,
  }),
  savedMessage: (result) => {
    const d = (result as Posted).data;
    return d.replayed ? tx.alreadyMoved(d.docNo) : tx.wasTransferred(d.docNo);
  },
  create: () => Promise.reject(new Error('Transfers start from a stock line.')),
  update: (r, v, ctx) =>
    call(() =>
      api.POST('/inventory/transfers', {
        params: { header: { 'Idempotency-Key': ctx.idempotencyKey } },
        body: {
          plantId: r.plantId,
          itemId: r.itemId,
          lotId: r.lotId,
          stockStatus: r.stockStatus,
          fromLocationId: r.locationId,
          toLocationId: v.toLocationId!,
          qty: v.qty!,
          note: v.note || null,
        },
      }),
    ),
});
