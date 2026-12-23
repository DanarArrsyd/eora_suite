import { api, call } from '@eora/features/auth';
import type { Option } from '@eora/features/data';
import { DomainStatusBadge, STATUS_CATALOGUE, statusEntry, type FilterField } from '@eora/features/patterns';
import { Badge, text } from '@eora/ui';
import { queryAll, queryOptions } from '@/modules/master/source';
import type { MasterResource, MasterRow } from '@/modules/master/types';
import { COMPANY_OWNER, ownerFilter, ownerFilters, ownerColumn, ownerFact } from '@/modules/inventory/owner';
import { Quantity } from '@/components/quantity';
import { formatQty, formatDay } from '@/components/format';
import { materialsText, type MaterialsTexts } from './text';

/*
 * M3 step 3 (doc 32 §1.3, D-062, D-097): Materials → Receiving on the live API. Both screens post through the inventory
 * posting service; quantities are in the item's base unit (M3-D5) and every posting carries the form's idempotency key.
 */

export type ReceiptRow = MasterRow & {
  status: 'POSTED' | 'REVERSED';
  plantCode: string;
  effectiveDate: string;
  postedAt: string;
  postedByName: string | null;
  supplierCode: string | null;
  ownership: 'OWN' | 'CUSTOMER';
  ownerCode: string | null;
  supplierName: string | null;
  itemCode: string;
  itemName: string;
  lotNo: string | null;
  supplierLotNo: string | null;
  locationCode: string;
  stockStatus: 'BLOCKED' | 'UNRESTRICTED';
  qty: string;
  uomCode: string;
  note: string | null;
};

export type StockRow = {
  id: string;
  code: string;
  version: number;
  plantId: string;
  plantCode: string;
  warehouseCode: string;
  locationId: string;
  locationCode: string;
  itemId: string;
  itemCode: string;
  itemName: string;
  lotId: string | null;
  lotNo: string | null;
  supplierLotNo: string | null;
  stockStatus: 'BLOCKED';
  qty: string;
  uomCode: string;
  uomDecimals: number;
};

type Posted = { data: { documentId: string; docNo: string; lotNo: string | null; replayed: boolean } };

const RECEIPT = { view: 'materials.receipt.view', create: 'materials.receipt.post' } as const;
const RELEASE_VIEW = { view: 'materials.incoming_release.view', create: 'materials.incoming_release.post' } as const;

const PLANT_FILTER: FilterField = {
  key: 'plantId',
  type: 'entity',
  entity: 'plant',
  label: 'Plant',
  loadOptions: (_deps, signal) => queryOptions('core.plants', (r) => `${String(r.code)} · ${String(r.name)}`, {}, signal),
};
const itemFilter = (tx: MaterialsTexts, only: Record<string, string | string[]> = { itemType: ['RAW', 'CONSUMABLE'] }): FilterField => ({
  key: 'itemId',
  type: 'entity',
  entity: 'material',
  label: tx.item,
  loadOptions: (_deps, signal) => queryOptions('core.items', (r) => `${String(r.code)} · ${String(r.name)}`, only, signal),
});

const idempotent = (key: string) => ({ header: { 'Idempotency-Key': key } });

/** The ledger keeps a quantity at its unit's decimals (BR-INV-10): PCS whole numbers, KG up to 3 … */
export function unitPrecisionError(qty: string, uom: string, decimals: number): string | undefined {
  const fraction = qty.split('.')[1]?.replace(/0+$/, '') ?? '';
  if (fraction.length <= decimals) return undefined;
  return decimals === 0 ? text(materialsText).unitWhole(uom) : text(materialsText).unitDecimals(uom, decimals);
}
const posted = (done: (doc: string, lot: string) => string, already: (doc: string) => string) => (result: unknown) => {
  const d = (result as Posted).data;
  return d.replayed ? already(d.docNo) : done(d.docNo, d.lotNo ? `, lot ${d.lotNo}` : '');
};

export const rmReceipts = (tx: MaterialsTexts): MasterResource<ReceiptRow> => ({
  id: 'rm-receipts',
  resource: 'inventory.receipts',
  permission: { ...RECEIPT, label: tx.receiptsNoun },
  appendOnly: tx.receiptAppendOnly,
  title: tx.rmReceipts,
  itemLabel: tx.receipts,
  singular: tx.receiptOne,
  searchPlaceholder: tx.searchReceipt,
  rowLabel: (r) => r.code,
  defaultSort: [{ id: 'postedAt', desc: true }],
  filters: [
    PLANT_FILTER,
    itemFilter(tx),
    {
      key: 'supplierId',
      type: 'select',
      source: 'api',
      label: tx.supplier,
      loadOptions: (_deps, signal) => queryOptions('core.suppliers', (r) => `${String(r.code)} · ${String(r.name)}`, {}, signal),
    },
    ownerFilter(tx),
  ],
  filterPermissions: { owner: 'master.part.view' },
  mapFilters: ownerFilters,
  defaultHidden: ['postedAt'],
  columns: [
    {
      id: 'code',
      header: tx.receipt,
      lead: true,
      sortable: true,
      cell: (r) => <span className="font-mono">{r.code}</span>,
      sub: (r) => formatDay(r.effectiveDate),
    },
    { id: 'supplierCode', header: tx.supplier, sortable: true, cell: (r) => r.supplierCode ?? '—' },
    { id: 'supplierName', header: tx.supplierName, cell: (r) => r.supplierName ?? '—' },
    { id: 'itemName', header: tx.itemName, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName ?? undefined },
    { id: 'itemCode', header: tx.itemCode, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    {
      id: 'lotNo',
      header: tx.lot,
      cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : tx.withoutLot),
    },
    { id: 'supplierLotNo', header: tx.supplierLot, cell: (r) => r.supplierLotNo ?? '—' },
    ownerColumn<ReceiptRow>(tx),
    { id: 'locationCode', header: tx.location, cell: (r) => r.locationCode },
    { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
    { id: 'qty', header: tx.quantity, numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    { id: 'stockStatus', header: tx.receivedAs, cell: (r) => <DomainStatusBadge domain="stock" status={r.stockStatus} /> },
    { id: 'postedAt', header: tx.postedBy, sortable: true, cell: (r) => r.postedByName ?? '—' },
  ],
  fields: [
    { key: 'plantId', label: tx.plant, kind: 'select', required: true, options: 'plants' },
    { key: 'supplierId', label: tx.supplier, kind: 'select', required: true, options: 'suppliers' },
    {
      key: 'ownerCustomerId',
      label: tx.materialOwner,
      kind: 'select',
      required: true,
      options: 'customers',
      leadOptions: [{ value: COMPANY_OWNER, label: tx.companyPurchased }],
      hint: tx.customerSupplied,
    },
    {
      key: 'itemId',
      label: tx.item,
      kind: 'select',
      required: true,
      options: 'receivedItems',
      search: true,
      hint: tx.rawOrConsumable,
    },
    { key: 'locationId', label: tx.putAwayAt, kind: 'select', required: true, options: 'rmLocations', hint: tx.rawMaterialLocation },
    {
      key: 'qty',
      label: tx.quantity,
      kind: 'number',
      required: true,
      decimals: 6,
      positive: true,
      hint: tx.baseUnitAfterItem,
    },
    {
      key: 'supplierLotNo',
      label: tx.supplierLotOrHeat,
      kind: 'text',
      maxLength: 60,
      hint: tx.asOnCertificate,
    },
    {
      key: 'inboundLineId',
      label: tx.againstInbound,
      kind: 'select',
      options: 'inboundLines',
      hint: tx.againstInboundHint,
    },
    { key: 'note', label: tx.note, kind: 'text', maxLength: 500 },
  ],
  blank: { ownerCustomerId: COMPANY_OWNER, plantId: '', supplierId: '', itemId: '', locationId: '', qty: '', supplierLotNo: '', inboundLineId: '', note: '' },
  toForm: () => ({}),
  facts: (r) => [
    { label: tx.received, value: `${formatDay(r.effectiveDate)} · ${r.plantCode}` },
    ownerFact(r, tx),
    { label: tx.supplier, value: r.supplierCode ? `${r.supplierCode} · ${r.supplierName ?? ''}` : '—' },
    { label: tx.item, value: `${r.itemCode} · ${r.itemName}` },
    { label: tx.lot, value: r.lotNo ? `${r.lotNo}${r.supplierLotNo ? ` (supplier ${r.supplierLotNo})` : ''}` : tx.withoutLot },
    { label: tx.quantity, value: tx.qtyAt(formatQty(r.qty, r.uomCode), r.locationCode) },
    { label: tx.receivedAs, value: <DomainStatusBadge domain="stock" status={r.stockStatus} /> },
    { label: tx.postedBy, value: r.postedByName ?? '—' },
    ...(r.note ? [{ label: tx.note, value: r.note }] : []),
  ],
  check: async (v): Promise<Record<string, string>> => {
    const [item] = await queryAll<{ baseUomCode: string; baseUomDecimals: number; lotControlled: boolean }>('core.items', { id: v.itemId! });
    if (!item) return {};
    const problems: Record<string, string> = {};
    const qty = v.qty ? unitPrecisionError(v.qty, item.baseUomCode, item.baseUomDecimals) : undefined;
    if (qty) problems.qty = qty;
    // a supplier lot is kept on the lot: an item without lots has nowhere to keep it
    if (!item.lotControlled && v.ownerCustomerId && v.ownerCustomerId !== COMPANY_OWNER) problems.ownerCustomerId = tx.needsLot;
    if (!item.lotControlled && v.supplierLotNo) problems.supplierLotNo = tx.noLotTracking;
    return problems;
  },
  confirm: (v) => ({
    title: v.qty ? tx.askReceive(v.qty) : tx.askPostReceipt,
    description: tx.receiptNote,
    confirmLabel: tx.postReceipt,
  }),
  savedMessage: posted(tx.wasPosted, tx.alreadyPosted),
  create: (v, ctx) =>
    call(() =>
      api.POST('/inventory/receipts', {
        params: idempotent(ctx.idempotencyKey),
        body: {
          plantId: v.plantId!,
          supplierId: v.supplierId!,
          ownerCustomerId: v.ownerCustomerId && v.ownerCustomerId !== COMPANY_OWNER ? v.ownerCustomerId : null,
          itemId: v.itemId!,
          locationId: v.locationId!,
          qty: v.qty!,
          supplierLotNo: v.supplierLotNo || null,
          inboundLineId: v.inboundLineId || null,
          note: v.note || null,
        },
      }),
    ),
  update: () => Promise.reject(new Error('Receipts are never edited.')),
});

export const incomingRelease = (tx: MaterialsTexts): MasterResource<StockRow> => ({
  id: 'incoming-release',
  resource: 'inventory.stock',
  permission: { ...RELEASE_VIEW, label: tx.releasesNoun },
  noCreate: true,
  rowAction: { label: tx.release, permission: 'materials.incoming_release.post', deniedReason: tx.noReleases },
  fixedFilters: { stockStatus: 'BLOCKED', locationType: 'RM_WAREHOUSE' },
  title: tx.incomingRelease,
  itemLabel: tx.blockedLines,
  singular: tx.blockedLine,
  searchPlaceholder: tx.searchItem,
  rowLabel: (r) => tx.itemLotAt(r.itemCode, r.lotNo ?? tx.noLot, r.locationCode),
  drawerTitle: (r) => tx.releaseItem(r.itemCode, r.lotNo ? ` lot ${r.lotNo}` : ''),
  defaultSort: [
    { id: 'itemCode', desc: false },
    { id: 'lotNo', desc: false },
  ],
  filters: [PLANT_FILTER, itemFilter(tx)],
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
    { id: 'locationCode', header: tx.location, sortable: true, cell: (r) => r.locationCode },
    { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
    { id: 'warehouseCode', header: tx.warehouse, cell: (r) => r.warehouseCode },
    { id: 'qty', header: tx.blocked, numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
  ],
  fields: [
    {
      key: 'qty',
      label: tx.qtyToRelease,
      kind: 'number',
      required: true,
      decimals: 6,
      positive: true,
      hint: tx.allOrPart,
    },
    { key: 'note', label: tx.note, kind: 'text', maxLength: 500, hint: tx.egInspectionReport },
  ],
  blank: { qty: '', note: '' },
  toForm: (r) => ({ qty: r.qty, note: '' }),
  facts: (r) => [
    { label: tx.item, value: `${r.itemCode} · ${r.itemName}` },
    { label: tx.lot, value: r.lotNo ? `${r.lotNo}${r.supplierLotNo ? ` (supplier ${r.supplierLotNo})` : ''}` : tx.withoutLot },
    { label: tx.blocked, value: tx.qtyAtPlace(formatQty(r.qty, r.uomCode), r.plantCode, r.locationCode) },
  ],
  check: async (v, r): Promise<Record<string, string>> => {
    const error = r && v.qty ? unitPrecisionError(v.qty, r.uomCode, r.uomDecimals) : undefined;
    return error ? { qty: error } : {};
  },
  confirm: (v, r) => ({
    title: tx.askRelease(v.qty ?? '', r ? r.uomCode : '', r?.locationCode ?? tx.itsLocation),
    description: tx.releaseNote,
    confirmLabel: tx.release,
  }),
  savedMessage: posted(tx.wasReleased, tx.alreadyReleased),
  create: () => Promise.reject(new Error('Releases start from a blocked line.')),
  update: (r, v, ctx) =>
    call(() =>
      api.POST('/inventory/incoming-releases', {
        params: idempotent(ctx.idempotencyKey),
        body: { plantId: r.plantId, itemId: r.itemId, lotId: r.lotId, lines: [{ locationId: r.locationId, qty: v.qty! }], note: v.note || null },
      }),
    ),
});

/*
 * M3 step 5 (doc 32 §1.5, doc 04 row 7, D-099): Materials → Lots → Material Lots. Lot-tracked stock per place and
 * status; Split takes part of a line into a child lot at the same place (`<lot>-01`, `-02` …) with its measured
 * quantity and optional dimensions. The API takes several children at once; the screen splits off one per posting.
 */

export type LotLineRow = {
  id: string;
  code: string;
  version: number;
  plantId: string;
  plantCode: string;
  warehouseCode: string | null;
  workCenterCode: string | null;
  locationId: string;
  locationCode: string;
  itemId: string;
  itemCode: string;
  itemName: string;
  lotId: string;
  lotNo: string;
  supplierLotNo: string | null;
  lotOrigin: 'RECEIPT' | 'OUTPUT' | 'SPLIT';
  ownerCode?: string | null;
  ownership?: 'OWN' | 'CUSTOMER';
  parentLotNo: string | null;
  stockStatus: keyof (typeof STATUS_CATALOGUE)['stock'];
  qty: string;
  availableQty: string;
  uomCode: string;
  uomDecimals: number;
};

type Split = { data: { docNo: string; replayed: boolean; children: { lotNo: string; qty: string }[] } };

const origins = (tx: MaterialsTexts): Option[] => [
  { value: 'RECEIPT', label: tx.received },
  { value: 'SPLIT', label: tx.splitNoun },
  { value: 'OUTPUT', label: tx.productionOutput },
];
const mm = (key: 'widthMm' | 'lengthMm' | 'thicknessMm', label: string, hint: string) =>
  ({ key, label, kind: 'number', decimals: 3, positive: true, hint }) as const;
const lotPlace = (r: LotLineRow) => `${r.plantCode} / ${r.warehouseCode ?? (r.workCenterCode ? `work center ${r.workCenterCode}` : '—')}`;
const STOCK_STATUSES = Object.keys(STATUS_CATALOGUE.stock) as LotLineRow['stockStatus'][];
// unrestricted stock splits only what is not allocated (BR-INV-08); other statuses split what is there
const splittable = (r: LotLineRow) => (r.stockStatus === 'UNRESTRICTED' ? r.availableQty : r.qty);

export const materialLots = (tx: MaterialsTexts): MasterResource<LotLineRow> => ({
  id: 'material-lots',
  resource: 'inventory.stock',
  permission: { view: 'production.lot_split.view', create: 'production.lot_split.post', label: tx.lotsNoun },
  noCreate: true,
  rowAction: { label: tx.splitNoun, permission: 'production.lot_split.post', deniedReason: tx.noSplits },
  fixedFilters: { lotTracked: 'true' },
  title: tx.materialLots,
  itemLabel: tx.lotLines,
  singular: tx.lotLine,
  searchPlaceholder: tx.searchItem,
  rowLabel: (r) => tx.itemLotAtStatus(r.itemCode, r.lotNo, r.locationCode, statusEntry('stock', r.stockStatus).label),
  drawerTitle: (r) => tx.splitLot(r.lotNo),
  defaultSort: [
    { id: 'itemCode', desc: false },
    { id: 'lotNo', desc: false },
    { id: 'locationCode', desc: false },
  ],
  filters: [
    PLANT_FILTER,
    itemFilter(tx, { lotControlled: 'true' }),
    {
      key: 'stockStatus',
      type: 'multiselect',
      source: 'static',
      label: tx.status,
      options: STOCK_STATUSES.map((value) => ({ value, label: statusEntry('stock', value).label })),
    },
    { key: 'lotOrigin', type: 'multiselect', source: 'static', label: tx.origin, options: origins(tx) },
    ownerFilter(tx),
  ],
  filterPermissions: { plantId: 'master.org.view', itemId: 'master.part.view', owner: 'master.part.view' },
  mapFilters: ownerFilters,
  columns: [
    { id: 'itemName', header: tx.itemName, lead: true, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName ?? undefined },
    { id: 'itemCode', header: tx.itemCode, sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    {
      id: 'lotNo',
      header: tx.lot,
      sortable: true,
      cell: (r) => <span className="font-mono">{r.lotNo}</span>,
    },
    { id: 'parentLotNo', header: tx.splitFrom, cell: (r) => r.parentLotNo ?? '—' },
    { id: 'supplierLotNo', header: tx.supplierLot, cell: (r) => r.supplierLotNo ?? '—' },
    ownerColumn<LotLineRow>(tx),
    { id: 'locationCode', header: tx.location, sortable: true, cell: (r) => r.locationCode },
    { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
    { id: 'store', header: tx.warehouseOrWorkCenter, cell: (r) => r.warehouseCode ?? r.workCenterCode ?? '—' },
    { id: 'stockStatus', header: tx.status, sortable: true, cell: (r) => <DomainStatusBadge domain="stock" status={r.stockStatus} /> },
    { id: 'qty', header: tx.onHand, numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
  ],
  fields: [
    {
      key: 'atProductionLineId',
      label: tx.workOrderAtWorkCenter,
      kind: 'select',
      options: 'materialAtProduction',
      optionFilter: (row) => ({ locationId: (row as LotLineRow).locationId, lotId: (row as LotLineRow).lotId }),
      hint: tx.whoseMaterialHint,
    },
    { key: 'qty', label: tx.childQty, kind: 'number', required: true, decimals: 6, positive: true, hint: tx.measuredParentKeeps },
    mm('widthMm', tx.width, tx.measuredMm),
    mm('lengthMm', tx.length, tx.measuredMm),
    mm('thicknessMm', tx.thickness, tx.measuredMm),
    { key: 'note', label: tx.note, kind: 'text', maxLength: 500 },
  ],
  blank: { atProductionLineId: '', qty: '', widthMm: '', lengthMm: '', thicknessMm: '', note: '' },
  toForm: () => ({ atProductionLineId: '', qty: '', widthMm: '', lengthMm: '', thicknessMm: '', note: '' }),
  facts: (r) => [
    { label: tx.item, value: `${r.itemCode} · ${r.itemName}` },
    { label: tx.lot, value: `${r.lotNo}${r.supplierLotNo ? ` (supplier ${r.supplierLotNo})` : ''}` },
    ...(r.parentLotNo ? [{ label: tx.splitFrom, value: r.parentLotNo }] : []),
    { label: tx.at, value: `${r.locationCode} · ${lotPlace(r)}` },
    { label: tx.status, value: <DomainStatusBadge domain="stock" status={r.stockStatus} /> },
    { label: tx.onHand, value: `${formatQty(r.qty, r.uomCode)}` },
  ],
  check: async (v, r): Promise<Record<string, string>> => {
    const error = r && v.qty ? unitPrecisionError(v.qty, r.uomCode, r.uomDecimals) : undefined;
    if (error) return { qty: error };
    // material at a work center belongs to a work order (M4-D3): split no more than that order has there
    if (r?.workCenterCode) {
      const line = v.atProductionLineId ? await workOrderLine(v.atProductionLineId) : undefined;
      if (!line) return { atProductionLineId: tx.chooseWhose };
      if (v.qty && Number(v.qty) > Number(line.qty)) return { qty: tx.orderHasOfLot(line.workOrderCode, formatQty(line.qty, r.uomCode)) };
      return {};
    }
    if (v.atProductionLineId) return { atProductionLineId: tx.onlyAtWorkCenter };
    if (r && v.qty && Number(v.qty) > Number(splittable(r))) {
      return {
        qty: r.stockStatus === 'UNRESTRICTED' ? tx.onlyAvailable(formatQty(r.availableQty, r.uomCode)) : tx.onlyHere(formatQty(r.qty, r.uomCode)),
      };
    }
    return {};
  },
  confirm: (v, r) => ({
    title: tx.askSplit(v.qty ?? '', r?.uomCode ?? '', r?.lotNo ?? ''),
    description: tx.splitNote,
    confirmLabel: tx.splitNoun,
  }),
  savedMessage: (result) => {
    const d = (result as Split).data;
    const children = d.children.map((c) => c.lotNo).join(', ');
    return d.replayed ? tx.alreadySplit(d.docNo) : tx.wasSplit(d.docNo, children);
  },
  create: () => Promise.reject(new Error('Splits start from a lot line.')),
  update: async (r, v, ctx) => {
    const workOrderId = r.workCenterCode && v.atProductionLineId ? ((await workOrderLine(v.atProductionLineId))?.workOrderId ?? null) : null;
    return call(() =>
      api.POST('/inventory/lot-splits', {
        params: idempotent(ctx.idempotencyKey),
        body: {
          workOrderId,
          plantId: r.plantId,
          itemId: r.itemId,
          lotId: r.lotId,
          stockStatus: r.stockStatus,
          locationId: r.locationId,
          children: [{ qty: v.qty!, widthMm: v.widthMm || null, lengthMm: v.lengthMm || null, thicknessMm: v.thicknessMm || null }],
          note: v.note || null,
        },
      }),
    );
  },
});

/** A Material at Production line (work order, work center, lot) by its id. */
async function workOrderLine(id: string): Promise<{ workOrderId: string; workOrderCode: string; qty: string } | undefined> {
  return (
    await queryAll<{ workOrderId: string; workOrderCode: string; qty: string }>('inventory.material_at_production', { id }, undefined, 'workOrderCode')
  )[0];
}

export type InboundRow = MasterRow & {
  status: 'OPEN' | 'PARTIALLY_RECEIVED' | 'RECEIVED' | 'CANCELLED';
  plantId: string;
  plantCode: string;
  supplierCode: string;
  supplierName: string;
  itemId: string;
  itemCode: string;
  itemName: string;
  ownerCustomerId: string | null;
  ownerCode: string | null;
  ownerName: string | null;
  qty: string;
  receivedQty: string;
  outstandingQty: string;
  receipts: number;
  uomCode: string;
  uomDecimals: number;
  expectedDate: string;
  note: string | null;
  cancelReason: string | null;
  cancelledByName: string | null;
  createdByName: string | null;
};

const inboundStatus = (tx: MaterialsTexts): Record<InboundRow['status'], { label: string; tone: 'info' | 'warning' | 'success' | 'neutral' }> => ({
  OPEN: { label: tx.open, tone: 'info' },
  PARTIALLY_RECEIVED: { label: tx.partiallyReceived, tone: 'warning' },
  RECEIVED: { label: tx.received, tone: 'success' },
  CANCELLED: { label: tx.cancelled, tone: 'neutral' },
});
const inboundBadge = (tx: MaterialsTexts, status: InboundRow['status']) => {
  const { tone, label } = inboundStatus(tx)[status];
  return <Badge tone={tone}>{label}</Badge>;
};
const ifMatch = (version: number) => ({ 'If-Match': `"${version}"` });

/** Materials → Inbound Schedule (D-087, D-121): what suppliers are expected to deliver; reference data for MPS and receipts. */
export const inboundSchedule = (tx: MaterialsTexts): MasterResource<InboundRow> => ({
  id: 'inbound-schedule',
  resource: 'materials.inbound_schedule',
  permission: { view: 'materials.inbound_schedule.view', create: 'materials.inbound_schedule.create', label: tx.scheduleNoun },
  title: tx.inboundSchedule,
  itemLabel: tx.inboundLines,
  singular: tx.inboundLineOne,
  searchPlaceholder: tx.searchInbound,
  rowLabel: (r) => `${r.code} ${r.itemCode}`,
  defaultSort: [{ id: 'expectedDate', desc: false }],
  filters: [
    PLANT_FILTER,
    itemFilter(tx),
    {
      key: 'status',
      type: 'multiselect',
      source: 'static',
      label: tx.status,
      options: Object.entries(inboundStatus(tx)).map(([value, { label }]) => ({ value, label })),
    },
  ],
  columns: [
    {
      id: 'expectedDate',
      header: tx.expected,
      lead: true,
      sortable: true,
      cell: (r) => formatDay(r.expectedDate),
    },
    { id: 'code', header: tx.inboundLine, cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'supplierCode', header: tx.supplier, sortable: true, cell: (r) => r.supplierCode },
    { id: 'supplierName', header: tx.supplierName, cell: (r) => r.supplierName },
    { id: 'itemName', header: tx.itemName, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName ?? undefined },
    { id: 'itemCode', header: tx.itemCode, sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'ownerCode', header: tx.owner, cell: (r) => r.ownerCode ?? tx.company, title: (r) => r.ownerName ?? undefined },
    { id: 'qty', header: tx.scheduled, numeric: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    {
      id: 'outstandingQty',
      header: tx.outstanding,
      numeric: true,
      critical: true,
      cell: (r) => <Quantity value={r.outstandingQty} uom={r.uomCode} />,
      sub: (r) => tx.receivedQty(r.receivedQty),
    },
    { id: 'status', header: tx.status, cell: (r) => inboundBadge(tx, r.status) },
  ],
  fields: [
    { key: 'plantId', label: tx.plant, kind: 'select', required: true, options: 'plants', createOnly: true },
    { key: 'supplierId', label: tx.supplier, kind: 'select', required: true, options: 'suppliers', createOnly: true },
    {
      key: 'itemId',
      label: tx.item,
      kind: 'select',
      required: true,
      options: 'receivedItems',
      search: true,
      createOnly: true,
      hint: tx.rawOrConsumable,
    },
    {
      key: 'ownerCustomerId',
      label: tx.materialOwner,
      kind: 'select',
      required: true,
      options: 'customers',
      leadOptions: [{ value: COMPANY_OWNER, label: tx.companyPurchased }],
      hint: tx.customerSupplies,
    },
    { key: 'qty', label: tx.quantity, kind: 'number', required: true, decimals: 6, positive: true, hint: tx.baseUnit },
    { key: 'expectedDate', label: tx.expectedOn, kind: 'date', required: true },
    { key: 'note', label: tx.note, kind: 'text', maxLength: 500 },
    {
      key: 'cancelReason',
      label: tx.cancelRestReason,
      kind: 'text',
      maxLength: 500,
      editOnly: true,
      hint: tx.cancelRestHint,
    },
  ],
  blank: { plantId: '', supplierId: '', itemId: '', ownerCustomerId: COMPANY_OWNER, qty: '', expectedDate: '', note: '' },
  toForm: (r) => ({
    ownerCustomerId: r.ownerCustomerId ?? COMPANY_OWNER,
    qty: r.qty,
    expectedDate: r.expectedDate,
    note: r.note ?? '',
    cancelReason: '',
  }),
  facts: (r) => [
    { label: tx.inbound, value: `${r.code} · ${r.plantCode}` },
    { label: tx.supplier, value: `${r.supplierCode} · ${r.supplierName}` },
    { label: tx.item, value: `${r.itemCode} · ${r.itemName}` },
    { label: tx.owner, value: r.ownerCode ? `${r.ownerCode} (customer)` : tx.company },
    { label: tx.received, value: tx.receivedOf(r.receivedQty, formatQty(r.qty, r.uomCode), r.receipts) },
    { label: tx.status, value: inboundBadge(tx, r.status) },
    ...(r.cancelReason ? [{ label: tx.cancelled, value: `${r.cancelReason}${r.cancelledByName ? ` — ${r.cancelledByName}` : ''}` }] : []),
  ],
  readOnly: (r) => (r.status === 'CANCELLED' ? tx.inboundHistory : undefined),
  check: async (v, row): Promise<Record<string, string>> => {
    const [item] = await queryAll<{ baseUomCode: string; baseUomDecimals: number; lotControlled: boolean }>('core.items', { id: row ? row.itemId : v.itemId! });
    if (!item || !v.qty) return {};
    const qty = unitPrecisionError(v.qty, item.baseUomCode, item.baseUomDecimals);
    const problems: Record<string, string> = qty ? { qty } : {};
    const owner = v.ownerCustomerId && v.ownerCustomerId !== COMPANY_OWNER ? v.ownerCustomerId : null;
    // customer material lives in lots (D-4): an item without lots cannot carry it
    if (!item.lotControlled && owner) problems.ownerCustomerId = tx.needsLot;
    if (row && row.receipts > 0 && owner !== row.ownerCustomerId) problems.ownerCustomerId = tx.ownerStays;
    if (row && row.receipts > 0 && (v.qty !== row.qty || v.expectedDate !== row.expectedDate)) problems.qty = tx.qtyStays;
    if (v.cancelReason && v.cancelReason.trim().length < 3) problems.cancelReason = tx.reasonAtLeast3;
    return problems;
  },
  confirm: (v, row) =>
    row && v.cancelReason
      ? {
          title: tx.askCancelRest(row.code),
          description: tx.cancelRestNote,
          confirmLabel: tx.cancelRest,
        }
      : {
          title: row ? tx.askSave(row.code) : tx.askAddLine,
          description: tx.projectedSupply,
          confirmLabel: row ? tx.save : tx.addLine,
        },
  create: (v) =>
    call(() =>
      api.POST('/inventory/inbound-lines', {
        body: {
          plantId: v.plantId!,
          supplierId: v.supplierId!,
          itemId: v.itemId!,
          ownerCustomerId: v.ownerCustomerId && v.ownerCustomerId !== COMPANY_OWNER ? v.ownerCustomerId : null,
          qty: v.qty!,
          expectedDate: v.expectedDate!,
          note: v.note || null,
        },
      }),
    ),
  update: (r, v) => {
    if (v.cancelReason)
      return call(() =>
        api.POST('/inventory/inbound-lines/{line}/actions/cancel', {
          params: { path: { line: r.id } },
          headers: ifMatch(r.version),
          body: { reason: v.cancelReason!.trim() },
        }),
      );
    const body: Record<string, unknown> = {};
    if (v.qty !== r.qty) body.qty = v.qty;
    if (v.expectedDate !== r.expectedDate) body.expectedDate = v.expectedDate;
    const owner = v.ownerCustomerId && v.ownerCustomerId !== COMPANY_OWNER ? v.ownerCustomerId : null;
    if (owner !== r.ownerCustomerId) body.ownerCustomerId = owner;
    if ((v.note || null) !== r.note) body.note = v.note || null;
    return call(() => api.PATCH('/inventory/inbound-lines/{line}', { params: { path: { line: r.id } }, headers: ifMatch(r.version), body: body as never }));
  },
});
