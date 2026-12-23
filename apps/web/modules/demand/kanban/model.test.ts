import { describe, expect, it } from 'vitest';
import { adopt, daysIn, keepMine, matchesSearch, overtaken, planSave, serverErrors, shiftMonth, toRow, totals, withCell, type Row } from './model';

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

const e = (text: string, was: string) => ({ text, was });

describe('kanban table', () => {
  it('knows the days of a month and the months around it', () => {
    expect(daysIn('2028-02')).toHaveLength(29);
    expect([shiftMonth('2026-12', 1), shiftMonth('2026-01', -1)]).toEqual(['2027-01', '2025-12']);
  });

  it('keeps an edit only while it differs from what is stored', () => {
    let edits = withCell({}, row(), '2026-12-23', '400');
    expect(edits).toEqual({ l1: { '2026-12-23': { text: '400', was: '500' } } });
    expect(totals(row(), edits.l1, daysIn('2026-12'))).toEqual({ total: 440, delivered: 240, left: 200 });
    edits = withCell(edits, row(), '2026-12-23', '500');
    expect(edits).toEqual({});
    expect(withCell({}, row(), '2026-12-23', '')).toEqual({ l1: { '2026-12-23': { text: '', was: '500' } } });
    expect(withCell({}, row(), '2026-12-30', '')).toEqual({});
  });

  it('keeps what a cell replaced, and names it when someone else changed it meanwhile', () => {
    const edits = withCell({}, row(), '2026-12-23', '400');
    const reloaded = row({ byDate: { '2026-12-23': { date: '2026-12-23', qty: '700', deliveredQty: '200' } } });
    expect(planSave([reloaded], edits, 'wrong').body[0]!.cells).toEqual([{ date: '2026-12-23', was: '500', qty: '400' }]);
    expect(overtaken([row()], edits)).toEqual([]);
    expect(overtaken([reloaded], edits)).toEqual([{ row: reloaded, date: '2026-12-23', now: '700' }]);
    const kept = keepMine([reloaded], edits);
    expect(kept).toEqual({ l1: { '2026-12-23': { text: '400', was: '700' } } });
    expect(overtaken([reloaded], kept)).toEqual([]);
    // the other person wrote the same quantity: nothing is left to save
    expect(keepMine([row({ byDate: { '2026-12-23': { date: '2026-12-23', qty: '400', deliveredQty: '0' } } })], edits)).toEqual({});
  });

  it('moves an unsaved row onto the same part and PO someone else saved', () => {
    const mine = row({ key: 'new', lineId: null, customerPoNo: 'po-1', customerPoLine: '', byDate: {} });
    const typed = { new: { '2026-12-23': e('300', '0') } };
    const moved = adopt([mine], [row()], typed);
    expect(moved).toEqual({ added: [], edits: { l1: { '2026-12-23': e('300', '0') } } });
    expect(overtaken([row()], moved.edits)).toMatchObject([{ date: '2026-12-23', now: '500' }]);
    expect(adopt([row({ ...mine, customerPoNo: 'PO-2' })], [row()], typed).added).toHaveLength(1);
  });

  it('sends what each cell had, asks a reason only when open demand changes, and refuses a broken quantity', () => {
    const plan = planSave([row()], { l1: { '2026-12-25': e('10', '0'), '2026-12-24': e('60', '40') } }, 'wrong');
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
    expect(planSave([row()], { l1: { '2026-12-23': e('', '500') } }, 'wrong')).toMatchObject({
      needsReason: true,
      body: [{ cells: [{ was: '500', qty: '0' }] }],
    });
    expect(planSave([row()], { l1: { '2026-12-25': e('1.5', '0') } }, 'wrong').invalid).toEqual({ l1: { '2026-12-25': 'wrong' } });
    const fresh = row({ key: 'new', lineId: null, customerPoLine: '', byDate: {} });
    expect(planSave([fresh], { new: { '2026-12-25': e('5', '0') } }, 'wrong').body[0]).toEqual({
      customerItemId: 'p1',
      customerPoNo: 'PO-1',
      cells: [{ date: '2026-12-25', was: '0', qty: '5' }],
    });
  });

  it('brings the messages of the server back to their cells', () => {
    const plan = planSave([row()], { l1: { '2026-12-23': e('100', '500'), '2026-12-25': e('5', '0') } }, 'wrong');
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
