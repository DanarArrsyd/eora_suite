import { scaled } from '../../delivery/ship/lots';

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
export function consumptionsOf(lots: readonly LotHere[], entries: Readonly<Record<string, LotEntry>>, evidence: string): Consumption[] {
  return lots.flatMap((m): Consumption[] => {
    const e = entries[lotKey(m)] ?? EMPTY_ENTRY;
    const lot = { itemId: m.itemId, lotId: m.lotId };
    if (e.unmeasured) return [{ ...lot, method: 'UNMEASURED_BY_DIFFERENCE', evidence: e.why.trim() }];
    if (scaled(e.left) === scaled(m.qty)) return [];
    return [{ ...lot, method: isWeight(m.uomCode) ? 'WEIGHED_REMAINING' : 'COUNTED_REMAINING', qty: e.left, evidence: evidence.trim() }];
  });
}
