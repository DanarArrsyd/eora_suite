import { plain, scaled } from '../../delivery/ship/lots';

/* What the user enters about the material of a run, as the posting takes it (D-171, doc 57 §6; ADR-0003; BR-CON-05). */

/** A lot of the work order's material at the work center. */
export type LotHere = {
  itemId: string;
  itemCode: string;
  itemName: string;
  lotId: string | null;
  lotNo: string | null;
  qty: string;
  uomCode: string;
  uomDecimals: number;
  /** Pieces of the process before (D-173): counted, and used one for one. */
  fromBefore?: boolean;
};
/** What is left of it, or why it was not measured. */
export type LotEntry = { left: string; unmeasured: boolean; why: string };
export type EntryProblem = 'missing' | 'notQty' | 'tooMuch' | 'why';
export type Consumption =
  | { itemId: string; lotId: string | null; method: 'WEIGHED_REMAINING' | 'COUNTED_REMAINING'; qty: string; evidence: string }
  | { itemId: string; lotId: string | null; method: 'UNMEASURED_BY_DIFFERENCE'; evidence: string };

export const EMPTY_ENTRY: LotEntry = { left: '', unmeasured: false, why: '' };
export const lotKey = (m: Pick<LotHere, 'itemId' | 'lotId'>) => `${m.itemId}|${m.lotId ?? ''}`;

/** Weight is weighed; sheets and pieces are counted. */
export const isWeight = (uom: string) => ['KG', 'G', 'TON', 'T'].includes(uom.toUpperCase());

export function entryProblem(m: LotHere, e: LotEntry): EntryProblem | null {
  if (e.unmeasured) return e.why.trim().length < 3 ? 'why' : null;
  if (!e.left) return 'missing';
  if (!/^\d{1,12}(\.\d{1,6})?$/.test(e.left)) return 'notQty';
  if ((e.left.split('.')[1] ?? '').replace(/0+$/, '').length > m.uomDecimals) return 'notQty';
  return scaled(e.left) > scaled(m.qty) ? 'tooMuch' : null;
}

/** The lots that were used: one left whole was not, and is not posted. Call it once no entry has a problem. */
export function consumptionsOf(lots: readonly LotHere[], entries: Readonly<Record<string, LotEntry>>, evidence: string, counted = 'Counted'): Consumption[] {
  return lots.flatMap((m): Consumption[] => {
    const e = entries[lotKey(m)] ?? EMPTY_ENTRY;
    const lot = { itemId: m.itemId, lotId: m.lotId };
    if (e.unmeasured) return [{ ...lot, method: 'UNMEASURED_BY_DIFFERENCE', evidence: e.why.trim() }];
    if (scaled(e.left) === scaled(m.qty)) return [];
    return [
      {
        ...lot,
        method: isWeight(m.uomCode) ? 'WEIGHED_REMAINING' : 'COUNTED_REMAINING',
        qty: e.left,
        evidence: evidence.trim() || (m.fromBefore ? counted : ''),
      },
    ];
  });
}

/** Good, NG to repair and NG rejected, as typed. */
export type Made = readonly string[];
const isQty = (v: string) => /^\d{1,12}(\.\d{1,6})?$/.test(v);

/**
 * What was used of the process before and what was made of it (D-173 (7), doc 58 §4.5). Null while a number is still missing
 * or wrong, or when the run works on no such pieces. `missing` is above zero for pieces nobody accounted for, below zero when
 * more was made than was used, which the server refuses.
 */
export function balanceOf(
  lots: readonly LotHere[],
  entries: Readonly<Record<string, LotEntry>>,
  made: Made,
  /** Only scrap was made (a trial or a setup): no pieces typed then means none. */
  scrapOnly = false,
): { used: string; made: string; missing: bigint; difference: string } | null {
  const pieces = lots.filter((m) => m.fromBefore);
  if (pieces.length === 0 || made.some((v) => v !== '' && !isQty(v)) || (!scrapOnly && made.every((v) => v === ''))) return null;
  let used = 0n;
  for (const m of pieces) {
    const e = entries[lotKey(m)] ?? EMPTY_ENTRY;
    if (entryProblem(m, e)) return null;
    used += scaled(m.qty) - scaled(e.left);
  }
  const total = made.reduce((n, v) => n + scaled(v || '0'), 0n);
  const missing = used - total;
  return { used: plain(used), made: plain(total), missing, difference: plain(missing < 0n ? -missing : missing) };
}
