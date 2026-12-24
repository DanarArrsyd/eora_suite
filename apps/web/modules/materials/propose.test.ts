import { describe, expect, it } from 'vitest';
import { proposeIssue, type Needed, type Rack } from './propose';

const need = (over: Partial<Needed> = {}): Needed => ({ itemId: 'coil', uomCode: 'KG', baseUomCode: 'KG', requiredQty: '384', issuedQty: '0', ...over });
const rack = (id: string, availableQty: string, over: Partial<Rack> = {}): Rack => ({ id, availableQty, uomDecimals: 3, ...over });
const of = (stock: Record<string, Rack[]>) => (item: string) => stock[item] ?? [];

describe('lots proposed for a work order', () => {
  it('takes the oldest lots first, only as much as is still to be issued', () => {
    expect(proposeIssue([need({ issuedQty: '100.5' })], of({ coil: [rack('old', '200'), rack('new', '500')] }))).toEqual({
      coil: [
        { stockId: 'old', qty: '200' },
        { stockId: 'new', qty: '83.5' },
      ],
    });
  });

  it('proposes what is there when it is not enough, and skips an empty rack', () => {
    expect(proposeIssue([need()], of({ coil: [rack('empty', '0'), rack('some', '50')] }))).toEqual({ coil: [{ stockId: 'some', qty: '50' }] });
  });

  it('proposes nothing when all was issued, or when the BOM counts in another unit', () => {
    const stock = of({ coil: [rack('a', '500')] });
    expect(proposeIssue([need({ issuedQty: '384' })], stock)).toEqual({});
    expect(proposeIssue([need({ issuedQty: '400' })], stock)).toEqual({});
    expect(proposeIssue([need({ uomCode: 'SHEET' })], stock)).toEqual({});
  });

  it('rounds up to whole sheets, never above what is there', () => {
    const sheet = need({ uomCode: 'SHEET', baseUomCode: 'SHEET', requiredQty: '12.25' });
    expect(proposeIssue([sheet], of({ coil: [rack('a', '40', { uomDecimals: 0 })] }))).toEqual({ coil: [{ stockId: 'a', qty: '13' }] });
    expect(proposeIssue([sheet], of({ coil: [rack('a', '12', { uomDecimals: 0 })] }))).toEqual({ coil: [{ stockId: 'a', qty: '12' }] });
  });

  it('never mixes material of the customer and of the company in one proposal (D-135)', () => {
    const nut = need({ itemId: 'nut', uomCode: 'PCS', baseUomCode: 'PCS', requiredQty: '10' });
    const stock = of({ coil: [rack('company', '500'), rack('theirs', '100', { ownership: 'CUSTOMER' })], nut: [rack('nuts', '99', { uomDecimals: 0 })] });
    expect(proposeIssue([need(), nut], stock)).toEqual({ coil: [{ stockId: 'theirs', qty: '100' }] });
  });

  it('keeps to the owner it is told: of the material at the line, or the customer that company material may not top up', () => {
    const stock = of({ coil: [rack('company', '500'), rack('theirs', '100', { ownership: 'CUSTOMER' })] });
    expect(proposeIssue([need()], stock, 'OWN')).toEqual({ coil: [{ stockId: 'company', qty: '384' }] });
    expect(proposeIssue([need()], stock, 'NONE')).toEqual({});
    expect(proposeIssue([need()], of({ coil: [rack('company', '500')] }), 'CUSTOMER')).toEqual({});
  });
});
