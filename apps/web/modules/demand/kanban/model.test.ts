import { describe, expect, it } from 'vitest';
import { daysIn, matchesSearch, planSave, serverErrors, shiftMonth, toRow, totals, withCell, type Row } from './model';

const row = (over: Partial<Row> = {}): Row => ({
  ...toRow({
    lineId: 'l1',
    orderId: 'o1',
    orderCode: 'SO-1',
    customerId: 'c1',
    customerCode: 'OEM',
    customerItemId: 'p1',
    customerPartNo: '11111-22J00',
    itemId: 'i1',
    itemCode: 'DMO001',
    itemName: 'BRACKET FRONT',
    spec: 'SPCC270C 1.4 x 250 x 1219',
    uomCode: 'PCS',
    uomDecimals: 0,
    customerPoNo: 'PO-1',
    customerPoLine: '10',
    days: [
      { date: '2026-12-23', qty: '500', deliveredQty: '200' },
      { date: '2026-12-24', qty: '40', deliveredQty: '40' },
    ],
  }),
  ...over,
});

describe('kanban table', () => {
  it('knows the days of a month and the months around it', () => {
    expect(daysIn('2028-02')).toHaveLength(29);
    expect([shiftMonth('2026-12', 1), shiftMonth('2026-01', -1)]).toEqual(['2027-01', '2025-12']);
  });

  it('keeps an edit only while it differs from what is stored', () => {
    let edits = withCell({}, row(), '2026-12-23', '400');
    expect(edits).toEqual({ l1: { '2026-12-23': '400' } });
    expect(totals(row(), edits.l1, daysIn('2026-12'))).toEqual({ total: 440, delivered: 240, left: 200 });
    edits = withCell(edits, row(), '2026-12-23', '500');
    expect(edits).toEqual({});
    expect(withCell({}, row(), '2026-12-23', '')).toEqual({ l1: { '2026-12-23': '' } });
    expect(withCell({}, row(), '2026-12-30', '')).toEqual({});
  });

  it('sends what each cell had, asks a reason only when open demand changes, and refuses a broken quantity', () => {
    const plan = planSave([row()], { l1: { '2026-12-25': '10', '2026-12-24': '60' } }, 'wrong');
    expect(plan).toMatchObject({ count: 2, needsReason: false, invalid: {}, keys: ['l1'] });
    expect(plan.body).toEqual([
      {
        lineId: 'l1',
        cells: [
          { date: '2026-12-24', was: '40', qty: '60' },
          { date: '2026-12-25', was: '0', qty: '10' },
        ],
      },
    ]);
    expect(planSave([row()], { l1: { '2026-12-23': '' } }, 'wrong')).toMatchObject({ needsReason: true, body: [{ cells: [{ was: '500', qty: '0' }] }] });
    expect(planSave([row()], { l1: { '2026-12-25': '1.5' } }, 'wrong').invalid).toEqual({ l1: { '2026-12-25': 'wrong' } });
    const fresh = row({ key: 'new', lineId: null, customerPoLine: '', byDate: {} });
    expect(planSave([fresh], { new: { '2026-12-25': '5' } }, 'wrong').body[0]).toEqual({
      customerItemId: 'p1',
      customerPoNo: 'PO-1',
      cells: [{ date: '2026-12-25', was: '0', qty: '5' }],
    });
  });

  it('brings the messages of the server back to their cells', () => {
    const plan = planSave([row()], { l1: { '2026-12-23': '100', '2026-12-25': '5' } }, 'wrong');
    expect(serverErrors(plan, { 'rows.0.cells.0.qty': '200 is already delivered.', 'rows.0.customerPoLine': 'Enter the PO line.' })).toEqual({
      cells: { l1: { '2026-12-23': '200 is already delivered.' } },
      other: ['Enter the PO line.'],
    });
  });

  it('finds a part by name, number, ID, material and PO', () => {
    for (const q of ['bracket', '22j00', 'dmo001', 'spcc270c 1.4x250', 'po-1', '']) expect(matchesSearch(row(), q)).toBe(true);
    expect(matchesSearch(row(), 'zzz')).toBe(false);
  });
});
