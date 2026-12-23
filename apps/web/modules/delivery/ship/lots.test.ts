import { describe, expect, it } from 'vitest';
import { hand, leaving, plain, problemOf, scaled, totalOf, type DueLine, type Free } from './lots';

const line = (id: string, outstandingQty: string, over: Partial<DueLine> = {}): DueLine => ({
  scheduleLineId: id,
  soNo: 'SO-1',
  customerPoNo: 'PO-1',
  customerPartNo: 'A-1',
  itemId: 'i1',
  itemCode: 'DMO001',
  itemName: 'BRACKET',
  requirementDate: '2026-12-23',
  requiredQty: outstandingQty,
  deliveredQty: '0',
  outstandingQty,
  uomCode: 'PCS',
  uomDecimals: 0,
  held: [],
  ...over,
});
const rack = (stockLineId: string, freeQty: string, itemId = 'i1'): Free => ({
  stockLineId,
  itemId,
  locationCode: 'FG-01',
  lotNo: `L-${stockLineId}`,
  freeQty,
});
const taken = (lots: ReturnType<typeof hand>, id: string) => Object.fromEntries(lots[id]!.filter((t) => t.qty).map((t) => [t.stockLineId, t.qty]));

describe('lots for the kanban due', () => {
  it('counts without float drift', () => {
    expect(plain(scaled('0.1') + scaled('0.2'))).toBe('0.3');
    expect([plain(0n), plain(scaled('1000')), plain(scaled('12.5'))]).toEqual(['0', '1000', '12.5']);
  });

  it('takes the oldest lot first and hands shared stock out once, to the oldest line first', () => {
    const lots = hand([line('late', '80'), line('today', '50')], [rack('a', '90'), rack('b', '20'), rack('x', '99', 'i2')], {}, {});
    expect(taken(lots, 'late')).toEqual({ a: '80' });
    expect(taken(lots, 'today')).toEqual({ a: '10', b: '20' });
    expect(lots.today!.map((t) => [t.stockLineId, t.there])).toEqual([
      ['a', '90'],
      ['b', '20'],
    ]);
  });

  it('takes what is staged or allocated for the line before free stock, also in the same rack', () => {
    const held = [
      { stockLineId: 's', staged: true, locationCode: 'STG', lotNo: 'L-1', qty: '20' },
      { stockLineId: 'a', staged: false, locationCode: 'FG-01', lotNo: 'L-a', qty: '30' },
    ];
    const lines = [line('l', '100', { held })];
    expect(taken(hand(lines, [rack('a', '10'), rack('b', '99')], {}, {}), 'l')).toEqual({ s: '20', a: '40', b: '40' });
    expect(taken(hand(lines, [rack('a', '10')], { l: '35' }, {}), 'l')).toEqual({ s: '20', a: '15' });
    expect(hand(lines, [rack('a', '10')], {}, {}).l!.find((t) => t.stockLineId === 'a')!.there).toBe('40');
  });

  it('leaves lots chosen by hand alone and proposes the others from what remains', () => {
    const lines = [line('first', '50'), line('second', '50')];
    const lots = hand(lines, [rack('a', '60'), rack('b', '60')], {}, { second: { a: '40' } });
    expect(taken(lots, 'first')).toEqual({ a: '20', b: '30' });
    expect(taken(lots, 'second')).toEqual({ a: '40' });
    // more by hand than there is leaves nothing to propose there, never a negative quantity
    expect(taken(hand(lines, [rack('a', '60')], {}, { second: { a: '90' } }), 'first')).toEqual({});
  });

  it('counts a lot typed as zero as not leaving', () => {
    const l = line('l', '50');
    const takes = hand([l], [rack('a', '30')], {}, { l: { a: '0' } }).l!;
    expect([leaving(takes, 0), problemOf(l, takes, undefined, true)]).toEqual([[], null]);
  });

  it('keeps a chosen lot that is gone in view, and sees two lines overdraw one lot', () => {
    const [x, y] = [line('x', '50'), line('y', '50')];
    const gone = hand([x], [rack('b', '10')], {}, { x: { a: '40', b: '10' } }).x!;
    expect(gone.map((t) => [t.stockLineId, t.qty, !!t.gone])).toEqual([
      ['b', '10', false],
      ['a', '40', true],
    ]);
    expect(problemOf(x, gone, undefined, true)).toBe('notThere');
    const both = hand([x, y], [rack('a', '90')], {}, { x: { a: '50' }, y: { a: '50' } });
    expect([problemOf(x, both.x!, undefined, true), problemOf(y, both.y!, undefined, true)]).toEqual(['notThere', 'notThere']);
  });

  it('names a delivery spread over more lots than one shipment takes', () => {
    const l = line('l', '50');
    const stock = Array.from({ length: 25 }, (_, i) => rack(`r${i}`, '2'));
    expect(problemOf(l, hand([l], stock, {}, {}).l!, undefined, false)).toBe('tooManyLots');
    expect(problemOf(l, hand([l], stock, { l: '40' }, {}).l!, '40', false)).toBeNull();
  });

  it('ships nothing for an emptied line and names what is wrong', () => {
    const l = line('l', '50');
    const stock = [rack('a', '30')];
    const check = (want?: string, by?: Record<string, string>) => {
      const takes = hand([l], stock, want === undefined ? {} : { l: want }, by ? { l: by } : {}).l!;
      return [totalOf(takes, 0), problemOf(l, takes, want, !!by)];
    };
    expect(check()).toEqual(['30', null]);
    expect(check('')).toEqual(['0', null]);
    expect(check('30')).toEqual(['30', null]);
    expect(check('40')).toEqual(['30', 'notThere']);
    expect(check('51')).toEqual(['30', 'tooMuch']);
    expect(check('1.5')).toEqual(['0', 'notQty']);
    expect(check(undefined, { a: '31' })).toEqual(['31', 'notThere']);
    expect(check(undefined, { a: 'x' })).toEqual(['0', 'notQty']);
    expect(check(undefined, { a: '10' })).toEqual(['10', null]);
  });
});
