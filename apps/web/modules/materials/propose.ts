import { plain, scaled } from '../delivery/ship/lots';

/** What the issue form knows of one material of a work order and of one lot of it in a rack. */
export type Needed = { itemId: string; uomCode: string; baseUomCode: string; requiredQty: string; issuedQty: string };
export type Rack = { id: string; ownership?: 'OWN' | 'CUSTOMER'; availableQty: string; uomDecimals: number };
/** Whose material may be proposed; null: not settled yet. */
export type ProposedOwner = 'OWN' | 'CUSTOMER' | 'NONE' | null;
export type Taken = { stockId: string; qty: string };

/**
 * The lots proposed for a work order (D-171, doc 57 §6): of each material what is still to be issued, from the lots in the
 * order given (oldest first). Material of the customer and of the company never go into one run (D-135), so once the
 * customer's own material is there only that is proposed. `owner` settles it: whose material is already at the line, or the
 * customer when company material may not top up its part (D-141 D-3); `NONE` when company material is at the line of such a
 * customer, so that neither may be added (D-172). Without a common unit nothing can be compared: nothing is proposed.
 */
export function proposeIssue(materials: readonly Needed[], lotsOf: (itemId: string) => readonly Rack[], owner: ProposedOwner = null): Record<string, Taken[]> {
  if (owner === 'NONE') return {};
  const from = owner ?? (materials.some((m) => lotsOf(m.itemId).some((s) => s.ownership === 'CUSTOMER')) ? 'CUSTOMER' : 'OWN');
  const out: Record<string, Taken[]> = {};
  for (const m of materials) {
    if (m.uomCode !== m.baseUomCode) continue;
    let left = scaled(m.requiredQty) - scaled(m.issuedQty);
    const lines: Taken[] = [];
    for (const s of lotsOf(m.itemId)) {
      if (left <= 0n) break;
      const there = scaled(s.availableQty);
      if (there <= 0n || (s.ownership ?? 'OWN') !== from) continue;
      // a whole sheet for part of one: the unit's own steps, rounded up
      const step = 10n ** BigInt(6 - Math.min(6, s.uomDecimals));
      const asked = ((left + step - 1n) / step) * step;
      const take = there < asked ? there : asked;
      lines.push({ stockId: s.id, qty: plain(take) });
      left -= take;
    }
    if (lines.length) out[m.itemId] = lines;
  }
  return out;
}
