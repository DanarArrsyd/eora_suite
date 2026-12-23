/** The kanban table's data and its unsaved edits (D-171, doc 57 §4). Pure, shared by the table, the phone view and the paste. */

export type KanbanDay = { date: string; qty: string; deliveredQty: string };
export type KanbanRow = {
  lineId: string;
  orderId: string;
  orderCode: string;
  customerId: string;
  customerCode: string;
  customerItemId: string;
  customerPartNo: string;
  itemId: string;
  itemCode: string;
  itemName: string;
  spec: string | null;
  uomCode: string;
  uomDecimals: number;
  customerPoNo: string;
  customerPoLine: string;
  days: KanbanDay[];
};
export type Kanban = { month: string; plantToday: string; truncated: boolean; rows: KanbanRow[] };

/** A row of the table: an order line, or a part with a PO that is not saved yet. */
export type Row = Omit<KanbanRow, 'lineId' | 'orderId' | 'orderCode' | 'days'> & { key: string; lineId: string | null; byDate: Record<string, KanbanDay> };
/**
 * A typed quantity and the one it replaces (`was`, as stored when it was typed). `was` is what the save sends, so a change
 * someone else makes meanwhile is noticed also after the table was loaded again.
 */
export type Edit = { text: string; was: string };
/** Edits per row and day; a day typed back to what it was is no edit. */
export type Edits = Record<string, Record<string, Edit>>;
export type CellErrors = Record<string, Record<string, string>>;

export const toRow = (r: KanbanRow): Row => ({ ...r, key: r.lineId, byDate: Object.fromEntries(r.days.map((d) => [d.date, d])) });

export const samePo = (a: string, b: string) => a.replace(/\s/g, '').toUpperCase() === b.replace(/\s/g, '').toUpperCase();

export function daysIn(month: string): string[] {
  const last = new Date(Date.UTC(Number(month.slice(0, 4)), Number(month.slice(5, 7)), 0)).getUTCDate();
  return Array.from({ length: last }, (_, i) => `${month}-${String(i + 1).padStart(2, '0')}`);
}

export function shiftMonth(month: string, by: number): string {
  return new Date(Date.UTC(Number(month.slice(0, 4)), Number(month.slice(5, 7)) - 1 + by, 1)).toISOString().slice(0, 7);
}

export const qtyOf = (row: Row, date: string) => row.byDate[date]?.qty ?? '0';

/** Whole pieces, or the decimals the part's unit takes; an empty cell is 0. */
export function validQty(text: string, decimals: number): boolean {
  return text === '' || (decimals === 0 ? /^\d{1,14}$/ : new RegExp(`^\\d{1,14}(\\.\\d{1,${decimals}})?$`)).test(text);
}

/** The edits with one cell set; typing the stored quantity again takes the edit away. */
export function withCell(edits: Edits, row: Row, date: string, text: string): Edits {
  const stored = qtyOf(row, date);
  const cells = { ...edits[row.key] };
  if (text === (Number(stored) === 0 ? '' : stored) || (validQty(text, 6) && Number(text) === Number(stored))) delete cells[date];
  else cells[date] = { text, was: stored };
  const next = { ...edits };
  if (Object.keys(cells).length) next[row.key] = cells;
  else delete next[row.key];
  return next;
}

/** Total, delivered and left of the days on screen, with the unsaved quantities. */
export function totals(row: Row, cells: Record<string, Edit> | undefined, dates: readonly string[]) {
  let total = 0;
  let delivered = 0;
  for (const date of dates) {
    const typed = cells?.[date]?.text;
    total += Number(typed !== undefined && validQty(typed, 6) ? typed : qtyOf(row, date));
    delivered += Number(row.byDate[date]?.deliveredQty ?? 0);
  }
  const tidy = (n: number) => Math.round(n * 1e6) / 1e6;
  return { total: tidy(total), delivered: tidy(delivered), left: tidy(total - delivered) };
}

export type SavePlan = {
  body: { lineId?: string; customerItemId?: string; customerPoNo?: string; customerPoLine?: string; cells: { date: string; was: string; qty: string }[] }[];
  /** Row key of each entry of `body`, to bring the server's messages back to their cells. */
  keys: string[];
  count: number;
  /** Firm demand still to deliver is changed, not only added: a reason is asked. */
  needsReason: boolean;
  invalid: CellErrors;
};

/**
 * Unsaved rows whose part and PO someone else saved meanwhile: their cells move to the stored row, still as additions to
 * nothing (`was` 0), so what is stored there now is shown before it is replaced.
 */
export function adopt(added: readonly Row[], stored: readonly Row[], edits: Edits): { added: Row[]; edits: Edits } {
  const next = { ...edits };
  const left = added.filter((row) => {
    const mine = stored.filter(
      (s) =>
        s.customerItemId === row.customerItemId &&
        samePo(s.customerPoNo, row.customerPoNo) &&
        (!row.customerPoLine || samePo(s.customerPoLine, row.customerPoLine)),
    );
    if (mine.length !== 1) return true;
    next[mine[0]!.key] = { ...next[row.key], ...next[mine[0]!.key] };
    delete next[row.key];
    return false;
  });
  return { added: left, edits: next };
}

/** Edited days whose stored quantity is no longer the one that was replaced: someone else changed them meanwhile. */
export function overtaken(rows: readonly Row[], edits: Edits): { row: Row; date: string; now: string }[] {
  return rows.flatMap((row) =>
    Object.entries(edits[row.key] ?? {})
      .filter(([date, e]) => Number(e.was) !== Number(qtyOf(row, date)) && Number(e.text) !== Number(qtyOf(row, date)))
      .map(([date]) => ({ row, date, now: qtyOf(row, date) })),
  );
}

/** The user keeps the typed quantities after seeing what is stored now. */
export function keepMine(rows: readonly Row[], edits: Edits): Edits {
  return rows.reduce((next, row) => Object.entries(edits[row.key] ?? {}).reduce((n, [date, e]) => withCell(n, row, date, e.text), next), edits);
}

export function planSave(rows: readonly Row[], edits: Edits, wrong: string): SavePlan {
  const plan: SavePlan = { body: [], keys: [], count: 0, needsReason: false, invalid: {} };
  for (const row of rows) {
    const cells = Object.entries(edits[row.key] ?? {}).sort(([a], [b]) => (a < b ? -1 : 1));
    if (!cells.length) continue;
    for (const [date, { text }] of cells) {
      if (!validQty(text, row.uomDecimals)) (plan.invalid[row.key] ??= {})[date] = wrong;
      const stored = row.byDate[date];
      if (stored && Number(stored.qty) > Number(stored.deliveredQty)) plan.needsReason = true;
    }
    plan.count += cells.length;
    plan.keys.push(row.key);
    plan.body.push({
      ...(row.lineId
        ? { lineId: row.lineId }
        : { customerItemId: row.customerItemId, customerPoNo: row.customerPoNo, ...(row.customerPoLine ? { customerPoLine: row.customerPoLine } : {}) }),
      cells: cells.map(([date, { text, was }]) => ({ date, was, qty: text || '0' })),
    });
  }
  return plan;
}

/** The server's messages by cell; `other` are those of a whole row or of the save. */
export function serverErrors(plan: SavePlan, fields: Record<string, string>): { cells: CellErrors; other: string[] } {
  const cells: CellErrors = {};
  const other = new Set<string>();
  for (const [field, message] of Object.entries(fields)) {
    const at = /^rows\.(\d+)\.cells\.(\d+)\./.exec(field);
    const key = at && plan.keys[Number(at[1])];
    const date = at && plan.body[Number(at[1])]?.cells[Number(at[2])]?.date;
    if (key && date) (cells[key] ??= {})[date] = message;
    else other.add(message);
  }
  return { cells, other: [...other] };
}

const plain = (s: string) => s.toUpperCase().replace(/\s+/g, ' ').replace(/ X /g, 'X').trim();

export function matchesSearch(row: Row, search: string): boolean {
  const q = plain(search);
  return !q || [row.itemName, row.itemCode, row.customerPartNo, row.spec ?? '', row.customerPoNo, row.customerCode].some((v) => plain(v).includes(q));
}
