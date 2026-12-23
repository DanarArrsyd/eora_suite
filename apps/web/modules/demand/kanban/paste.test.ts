import { describe, expect, it } from 'vitest';
import { headingDate, matchPaste, parseKanban, parseTsv, pastedQty, type PastePart, type PasteTarget } from './paste';

const MONTH = '2026-12';
const tsv = (...rows: (string | number)[][]) => rows.map((r) => r.join('\t')).join('\r\n');
const PARTS: PastePart[] = [
  { id: 'p1', code: '11111-22J00', itemCode: 'DMO001', itemName: 'BRACKET FRONT' },
  { id: 'p2', code: '11111-33J00', itemCode: 'DMO002', itemName: 'BRACKET REAR' },
  { id: 'p3', code: 'SAME-1', itemCode: 'DMO003', itemName: 'PLATE A' },
  { id: 'p4', code: 'SAME-1', itemCode: 'DMO004', itemName: 'PLATE B' },
];
const TABLE: PasteTarget[] = [{ key: 'line-1', customerItemId: 'p1', po: 'PO-1', days: { '2026-12-22': '50', '2026-12-23': '500', '2026-12-28': '70' } }];

describe('kanban pasted from Excel', () => {
  it('reads quoted cells and line breaks inside them', () => {
    expect(parseTsv('"PART\nNO"\t1\n"5"" pipe"\t2\n')).toEqual([
      ['PART NO', '1'],
      ['5" pipe', '2'],
    ]);
  });

  it('reads quantities as Excel shows them', () => {
    expect(['1,000', '1.000', '1000', ' 12 000 ', '500.00', '2.5', '', '-', '0'].map(pastedQty)).toEqual([
      '1000',
      '1000',
      '1000',
      '12000',
      '500',
      '2.5',
      '',
      '',
      '0',
    ]);
    expect(['0.125', '0,500', '1.500'].map(pastedQty)).toEqual(['0.125', '0.5', '1500']);
    expect(['x', '-5', '1,00,0', '#REF!'].map(pastedQty)).toEqual([null, null, null, null]);
  });

  it('reads a day, a short date and a whole date, never a day the month does not have', () => {
    expect(['1', '31', '5-Dec', '2026-12-07', '8/12/2026'].map((h) => headingDate(h, MONTH))).toEqual([
      '2026-12-01',
      '2026-12-31',
      '2026-12-05',
      '2026-12-07',
      '2026-12-08',
    ]);
    // a named month is that month, in either language, never a day of the table's month
    expect(['5-Nov', '5-Des', '31 Oct', '1-Mei-26', '7-Dec-2026', '5-Xyz'].map((h) => headingDate(h, MONTH))).toEqual([
      '2026-11-05',
      '2026-12-05',
      '2026-10-31',
      '2026-05-01',
      '2026-12-07',
      null,
    ]);
    expect(headingDate('31', '2026-11')).toBeNull();
    expect(headingDate('0', MONTH)).toBeNull();
  });

  it('understands the plant sheet: days in a second heading row, totals before them, empty rows skipped', () => {
    const days = Array.from({ length: 31 }, (_, i) => i + 1);
    const sheet = tsv(
      ['CUST', 'ID PART', 'NO', 'PART NAME', 'PART NO', 'QTY PO', 'TOTAL KANBAN', 'Kanban Harian'],
      ['', '', '', '', '', '', '', ...days],
      ['OEM', 'DMO001', 1, 'BRACKET FRONT', '11111-22J00', '', '1,500', ...days.map((d) => (d === 23 ? '1,000' : d === 24 ? '500' : ''))],
      ['', '', '', 'TOTAL', '', '', '1,500', ...days.map((d) => (d === 23 ? '1,000' : ''))],
      ['', '', '', '', '', '', '', ...days.map(() => '')],
    );
    const read = parseKanban(sheet, MONTH);
    expect(read.problem).toBeUndefined();
    expect(read.dates).toHaveLength(31);
    expect(read.rows).toEqual([{ line: 3, partNo: '11111-22J00', code: 'DMO001', po: '', cells: { '2026-12-23': '1000', '2026-12-24': '500' }, bad: [] }]);
  });

  it('understands one heading row with a PO column, and does not take the first part for days', () => {
    const read = parseKanban(tsv(['Part No.', 'No. PO', 23, 24], ['11111-22J00', 'PO-7', 24, 25]), MONTH);
    expect(read.rows).toMatchObject([{ line: 2, po: 'PO-7', cells: { '2026-12-23': '24', '2026-12-24': '25' } }]);
  });

  it('refuses a sheet of another month, also when only some of its days are', () => {
    expect(parseKanban(tsv(['Part no', '1-Nov', '2-Nov'], ['A', 5, 5]), MONTH).problem).toBe('otherMonth');
    expect(parseKanban(tsv(['Part no', '30-Nov', '1-Dec', '2-Dec'], ['A', 5, 5, 5]), MONTH).problem).toBe('otherMonth');
    // over the turn of the year without years in the headings
    expect(parseKanban(tsv(['Part no', '30-Dec', '31-Dec', '1-Jan'], ['A', 5, 5, 5]), MONTH).problem).toBe('otherMonth');
    expect(parseKanban(tsv(['Part no', '31-Dec', '1-Jan', '2-Jan'], ['A', 5, 5, 5]), '2027-01').problem).toBe('otherMonth');
  });

  it('says what is missing', () => {
    expect(parseKanban(' \n', MONTH).problem).toBe('empty');
    expect(parseKanban(tsv(['Part name', 1, 2]), MONTH).problem).toBe('noPart');
    expect(parseKanban(tsv(['Part no', 'Total'], ['A', '5']), MONTH).problem).toBe('noDays');
    expect(parseKanban(tsv(['Part no', '01/11/2026', '02/11/2026'], ['A', 5, 5]), MONTH).problem).toBe('otherMonth');
  });
});

describe('matching the paste to the table', () => {
  const match = (rows: (string | number)[][], po = '') => matchPaste(parseKanban(tsv(...rows), MONTH), PARTS, TABLE, po, '2026-12-23');

  it('uses the one PO the part has, takes only what differs from today on, and names what it leaves', () => {
    expect(
      match([
        ['Part no', 22, 23, 24, 28],
        ['11111-22j00', 60, 500, 200, ''],
      ])[0],
    ).toMatchObject({
      target: 'line-1',
      po: 'PO-1',
      changes: { '2026-12-24': '200' },
      past: ['2026-12-22'],
      untouched: ['2026-12-28'],
    });
    expect(
      match([
        ['Part no', 23],
        ['11111-22J00', 0],
      ])[0]!.changes,
    ).toEqual({ '2026-12-23': '0' });
  });

  it('starts a new PO only when one is named', () => {
    expect(
      match([
        ['Part no', 23],
        ['11111-33J00', 5],
      ])[0]!.issue,
    ).toBe('noPo');
    expect(
      match(
        [
          ['Part no', 23],
          ['11111-33J00', 5],
        ],
        'PO-9',
      )[0],
    ).toMatchObject({ po: 'PO-9', target: undefined, changes: { '2026-12-23': '5' } });
    // a PO typed for the whole paste starts a new row beside the old PO
    expect(
      match(
        [
          ['Part no', 23],
          ['11111-22J00', 5],
        ],
        'PO-9',
      )[0],
    ).toMatchObject({ po: 'PO-9', target: undefined });
  });

  it('passes over parts without any kanban, so the whole sheet can be pasted', () => {
    expect(
      match([
        ['Part no', 23],
        ['11111-33J00', ''],
        ['NOPE', 0],
        ['11111-22J00', 500],
      ]).map((m) => m.row.partNo),
    ).toEqual(['11111-22J00']);
  });

  it('passes over a row of weekdays under the days', () => {
    expect(
      match([
        ['Part no', 23, 24],
        ['', 'Rab', 'Kam'],
        ['11111-22J00', 5, 6],
      ]).map((m) => m.issue),
    ).toEqual([undefined]);
  });

  it('shows quantities that stand without a part number', () => {
    // a part number merged over two rows leaves the second one without it
    expect(
      match([
        ['Part no', 23],
        ['11111-22J00', 5],
        ['', 7],
      ]).map((m) => m.issue),
    ).toEqual([undefined, 'noPartNo']);
  });

  it('names a row it cannot place', () => {
    const issues = (rows: (string | number)[][]) => match(rows, 'PO-9').map((m) => m.issue);
    expect(
      issues([
        ['Part no', 23],
        ['NOPE', 5],
      ]),
    ).toEqual(['unknownPart']);
    expect(
      issues([
        ['Part no', 23],
        ['11111-33J00', 5],
        ['11111-33J00', 6],
      ]),
    ).toEqual([undefined, 'twice']);
    expect(
      issues([
        ['Part no', 23],
        ['11111-33J00', 'abc'],
      ]),
    ).toEqual(['notNumber']);
    expect(
      issues([
        ['ID Part', 'Part no', 23],
        ['', 'SAME-1', 5],
        ['DMO004', 'SAME-1', 5],
      ]),
    ).toEqual(['severalParts', undefined]);
  });
});
