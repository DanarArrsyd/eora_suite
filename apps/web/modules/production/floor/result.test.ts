import { describe, expect, it } from 'vitest';
import { balanceOf, consumptionsOf, entryProblem, lotKey, type LotEntry, type LotHere } from './result';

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

describe('pieces of the process before (doc 58 §4.5)', () => {
  const blank: LotHere = {
    itemId: 'b',
    itemCode: 'DMO001-BLANK',
    itemName: 'Blank',
    lotId: 'l9',
    lotNo: 'L-9',
    qty: '1000',
    uomCode: 'PCS',
    uomDecimals: 0,
    fromBefore: true,
  };
  const balance = (left: string, made: string[], lots = [blank]) => {
    const b = balanceOf(lots, { [lotKey(blank)]: entry({ left }), [lotKey(nut)]: entry({ left: '0' }) }, made);
    return b && [b.used, b.made, b.missing > 0n ? b.difference : b.missing < 0n ? `-${b.difference}` : '0'];
  };

  it('finds the 50 that are neither good nor NG', () => {
    expect(balance('150', ['790', '', '10'])).toEqual(['850', '800', '50']);
    expect(balance('150', ['790', '', '60'])).toEqual(['850', '850', '0']);
    expect(balance('200', ['800', '', ''])).toEqual(['800', '800', '0']);
    // other material beside them is not counted in
    expect(balance('150', ['800', '', ''], [blank, nut])).toEqual(['850', '800', '50']);
  });
  it('says when more was made than was used', () => {
    expect(balance('200', ['850', '', ''])).toEqual(['800', '850', '-50']);
  });
  it('says nothing before the numbers are there, or for coil', () => {
    expect(balance('', ['800', '', ''])).toBeNull();
    expect(balance('150', ['', '', ''])).toBeNull();
    // a trial that made only scrap made no pieces
    expect(balanceOf([blank], { [lotKey(blank)]: entry({ left: '150' }) }, ['', '', ''], true)?.difference).toBe('850');
    expect(balance('150', ['8x', '', ''])).toBeNull();
    expect(balance('1200', ['800', '', ''])).toBeNull();
    expect(balanceOf([coil], { [lotKey(coil)]: entry({ left: '10' }) }, ['800'])).toBeNull();
  });
  it('is counted without a scale, and other material still needs one', () => {
    const used = consumptionsOf([blank, coil], { [lotKey(blank)]: entry({ left: '150' }), [lotKey(coil)]: entry({ left: '10' }) }, '', 'Counted');
    expect(used.map((c) => c.evidence)).toEqual(['Counted', '']);
  });
});
