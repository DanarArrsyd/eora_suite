import { describe, expect, it } from 'vitest';
import { consumptionsOf, entryProblem, lotKey, type LotEntry, type LotHere } from './result';

const coil: LotHere = { itemId: 'c', itemCode: 'COIL', itemName: 'Coil', lotId: 'l1', lotNo: 'L-1', qty: '335.5', uomCode: 'KG', uomDecimals: 3 };
const nut: LotHere = { itemId: 'n', itemCode: 'NUT', itemName: 'Nut', lotId: null, lotNo: null, qty: '2000', uomCode: 'PCS', uomDecimals: 0 };
const entry = (over: Partial<LotEntry>): LotEntry => ({ left: '', unmeasured: false, why: '', ...over });

describe('material left after production', () => {
  it('says what is wrong with an entry', () => {
    expect(entryProblem(coil, entry({}))).toBe('missing');
    expect(entryProblem(coil, entry({ left: '12,5' }))).toBe('notQty');
    expect(entryProblem(nut, entry({ left: '1.5' }))).toBe('notQty');
    expect(entryProblem(coil, entry({ left: '335.501' }))).toBe('tooMuch');
    expect(entryProblem(coil, entry({ unmeasured: true, why: ' x ' }))).toBe('why');
    for (const left of ['0', '15', '335.5', '335.500']) expect(entryProblem(coil, entry({ left }))).toBeNull();
  });

  it('weighs weight and counts pieces, and leaves out a lot that was not touched', () => {
    const entries = { [lotKey(coil)]: entry({ left: '15' }), [lotKey(nut)]: entry({ left: '0' }) };
    expect(consumptionsOf([coil, nut], entries, ' Scale S-01 ')).toEqual([
      { itemId: 'c', lotId: 'l1', method: 'WEIGHED_REMAINING', qty: '15', evidence: 'Scale S-01' },
      { itemId: 'n', lotId: null, method: 'COUNTED_REMAINING', qty: '0', evidence: 'Scale S-01' },
    ]);
    expect(consumptionsOf([coil], { [lotKey(coil)]: entry({ left: '335.500' }) }, 'S')).toEqual([]);
  });

  it('sends a lot that was not measured without a quantity, with its reason (D-144)', () => {
    expect(consumptionsOf([coil], { [lotKey(coil)]: entry({ left: '15', unmeasured: true, why: 'Scale broken' }) }, 'S')).toEqual([
      { itemId: 'c', lotId: 'l1', method: 'UNMEASURED_BY_DIFFERENCE', evidence: 'Scale broken' },
    ]);
  });
});
