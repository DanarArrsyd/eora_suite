/**
 * Which lots leave for which kanban (D-171, doc 57 §5). Pure: the server is told exact lots, this only proposes them in its
 * order — what is staged for or allocated to the line first, then free FG, oldest lot first. Free FG is shared by all lines of
 * a part, so it is handed out once, in the order of the lines (the oldest due date first).
 */

export type Held = { stockLineId: string; staged: boolean; locationCode: string; lotNo: string | null; qty: string };
export type Free = { stockLineId: string; itemId: string; locationCode: string; lotNo: string | null; freeQty: string };
export type DueLine = {
  scheduleLineId: string;
  soNo: string;
  customerPoNo: string;
  customerPartNo: string;
  itemId: string;
  itemCode: string;
  itemName: string;
  requirementDate: string;
  requiredQty: string;
  deliveredQty: string;
  outstandingQty: string;
  uomCode: string;
  uomDecimals: number;
  held: Held[];
};
export type Due = {
  plantToday: string;
  customers: { id: string; code: string; name: string; lines: number; lateLines: number }[];
  truncated: boolean;
  lines: DueLine[];
  stock: Free[];
};

/** A lot a line may take from, with what is there for it, and what it takes. */
export type Take = { stockLineId: string; staged: boolean; locationCode: string; lotNo: string | null; there: string; qty: string; gone?: true; over?: true };

/** Lots one delivery may take from in a shipment (the server's limit). */
export const MAX_LOTS = 20;

/** Quantities as integers at the ledger's scale (numeric 20,6), so sums have no float drift. */
export const scaled = (qty: string): bigint => {
  const [whole = '0', fraction = ''] = qty.split('.');
  return BigInt((whole || '0') + fraction.padEnd(6, '0').slice(0, 6));
};
export const plain = (n: bigint): string => {
  const text = n.toString().padStart(7, '0');
  const fraction = text.slice(-6).replace(/0+$/, '');
  return text.slice(0, -6) + (fraction ? `.${fraction}` : '');
};
const least = (a: bigint, b: bigint) => (a < b ? a : b);

export const isQty = (text: string, decimals: number) => (decimals === 0 ? /^\d{1,14}$/ : new RegExp(`^\\d{1,14}(\\.\\d{1,${decimals}})?$`)).test(text);
const amount = (text: string | undefined, decimals: number) => (text !== undefined && isQty(text, decimals) ? scaled(text) : 0n);

/** Quantity wanted per line as typed; a line not in it is proposed in full. */
export type Wanted = Record<string, string>;
/** Lots chosen by hand per line: these lines are not proposed any more. */
export type ByHand = Record<string, Record<string, string>>;

/** The lots of every line, with what each takes. */
export function hand(lines: readonly DueLine[], stock: readonly Free[], wanted: Wanted, byHand: ByHand): Record<string, Take[]> {
  const free = new Map(stock.map((s) => [s.stockLineId, scaled(s.freeQty)]));
  const own = (line: DueLine, id: string) => line.held.filter((h) => h.stockLineId === id).reduce((n, h) => n + scaled(h.qty), 0n);
  // what was chosen by hand is taken out of the free stock before anything is proposed
  for (const line of lines) {
    for (const [id, text] of Object.entries(byHand[line.scheduleLineId] ?? {})) {
      const beyond = amount(text, line.uomDecimals) - own(line, id);
      if (beyond > 0n && free.has(id)) free.set(id, free.get(id)! - beyond);
    }
  }
  // lines filled by hand that together take more of a lot than there is
  const over = new Set([...free].filter(([, n]) => n < 0n).map(([id]) => id));
  const out: Record<string, Take[]> = {};
  for (const line of lines) {
    const chosen = byHand[line.scheduleLineId];
    let left = chosen ? 0n : least(amount(wanted[line.scheduleLineId] ?? line.outstandingQty, line.uomDecimals), scaled(line.outstandingQty));
    const lots = new Map<string, Take & { held: bigint; take: bigint }>();
    for (const h of line.held) {
      const take = least(left, scaled(h.qty));
      left -= take;
      lots.set(h.stockLineId, { ...h, there: '', qty: '', held: scaled(h.qty), take });
    }
    for (const s of stock) {
      if (s.itemId !== line.itemId) continue;
      const there = free.get(s.stockLineId)!;
      const take = there > 0n ? least(left, there) : 0n;
      left -= take;
      free.set(s.stockLineId, there - take);
      const known = lots.get(s.stockLineId);
      if (known) known.take += take;
      else
        lots.set(s.stockLineId, {
          stockLineId: s.stockLineId,
          staged: false,
          locationCode: s.locationCode,
          lotNo: s.lotNo,
          there: '',
          qty: '',
          held: 0n,
          take,
        });
    }
    out[line.scheduleLineId] = [...lots.values()].map(({ held, take, ...lot }) => ({
      ...lot,
      there: plain(held + scaled(stock.find((s) => s.stockLineId === lot.stockLineId)?.freeQty ?? '0')),
      qty: chosen ? (chosen[lot.stockLineId] ?? '') : take > 0n ? plain(take) : '',
      ...(chosen && over.has(lot.stockLineId) && amount(chosen[lot.stockLineId], line.uomDecimals) > held ? { over: true as const } : {}),
    }));
    // a lot chosen by hand that someone else took meanwhile stays visible, never dropped in silence
    for (const [id, text] of Object.entries(chosen ?? {})) {
      if (!lots.has(id) && amount(text, line.uomDecimals) > 0n) {
        out[line.scheduleLineId]!.push({ stockLineId: id, staged: false, locationCode: '', lotNo: null, there: '0', qty: text, gone: true });
      }
    }
  }
  return out;
}

export const totalOf = (takes: readonly Take[], decimals: number) => plain(takes.reduce((n, t) => n + amount(t.qty, decimals), 0n));

/** The lots that really leave: an empty or zero quantity is no lot. */
export const leaving = (takes: readonly Take[], decimals: number) => takes.filter((t) => amount(t.qty, decimals) > 0n);

export type LineProblem = 'tooManyLots' | 'notQty' | 'tooMuch' | 'notThere';

/** What keeps a line from being shipped as entered; the server checks it all again. */
export function problemOf(line: DueLine, takes: readonly Take[], wanted: string | undefined, chosen: boolean): LineProblem | null {
  if (chosen ? takes.some((t) => t.qty !== '' && !isQty(t.qty, line.uomDecimals)) : !!wanted && !isQty(wanted, line.uomDecimals)) return 'notQty';
  const total = scaled(totalOf(takes, line.uomDecimals));
  const asked = chosen ? total : wanted ? scaled(wanted) : total;
  if (asked > scaled(line.outstandingQty)) return 'tooMuch';
  if (chosen ? takes.some((t) => t.over || amount(t.qty, line.uomDecimals) > scaled(t.there)) : asked > total) return 'notThere';
  if (leaving(takes, line.uomDecimals).length > MAX_LOTS) return 'tooManyLots';
  return null;
}
