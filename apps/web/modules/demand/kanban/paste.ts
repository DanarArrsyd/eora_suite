/*
 * Kanban pasted from Excel (D-171, doc 57 §4). The block holds a heading `PART NO` and a row of days, either in one row or in
 * two (days under a merged "Kanban Harian" heading, as in the plant's sheet), then one row per part. Pure: it reads text and
 * says what it found; matching parts to the master data and the table is done by `matchPaste`.
 */

export type PastedRow = { line: number; partNo: string; code: string; po: string; cells: Record<string, string>; bad: string[] };
export type Pasted = { rows: PastedRow[]; dates: string[]; problem?: 'empty' | 'noPart' | 'noDays' | 'otherMonth' };

/** Excel's clipboard: tab-separated, a cell with a line break or a quote is quoted. */
export function parseTsv(text: string): string[][] {
  const rows: string[][] = [];
  let row: string[] = [];
  let cell = '';
  let quoted = false;
  const input = text.replace(/\r\n?/g, '\n');
  for (let i = 0; i < input.length; i++) {
    const c = input[i]!;
    if (quoted) {
      if (c === '"' && input[i + 1] === '"') {
        cell += '"';
        i++;
      } else if (c === '"') quoted = false;
      else cell += c;
    } else if (c === '"' && cell === '') quoted = true;
    else if (c === '\t') {
      row.push(cell);
      cell = '';
    } else if (c === '\n') {
      rows.push([...row, cell]);
      row = [];
      cell = '';
    } else cell += c;
  }
  if (cell !== '' || row.length) rows.push([...row, cell]);
  return rows.map((r) => r.map((v) => v.replace(/\s+/g, ' ').trim()));
}

const two = (n: number) => String(n).padStart(2, '0');

/** The first three letters of the months, English and Indonesian. */
const MONTHS = [['jan'], ['feb'], ['mar'], ['apr'], ['may', 'mei'], ['jun'], ['jul'], ['aug', 'agu', 'ags'], ['sep'], ['oct', 'okt'], ['nov'], ['dec', 'des']];

/** The date a heading names: a day of `month`, or a whole date (day first, as written in Indonesia). */
export function headingDate(text: string, month: string): string | null {
  const day = /^(\d{1,2})(?:[-\s/]([A-Za-z]{3,})\.?(?:[-\s/](\d{4}|\d{2}))?)?$/.exec(text);
  if (day) {
    // a month that is named is kept, so a sheet of another month is refused and never read as this one
    const at = day[2] ? MONTHS.findIndex((names) => names.includes(day[2]!.slice(0, 3).toLowerCase())) + 1 : Number(month.slice(5, 7));
    if (!at) return null;
    const year = day[3] ? (day[3].length === 2 ? `20${day[3]}` : day[3]) : month.slice(0, 4);
    const n = Number(day[1]);
    const last = new Date(Date.UTC(Number(year), at, 0)).getUTCDate();
    return n >= 1 && n <= last ? `${year}-${two(at)}-${two(n)}` : null;
  }
  const iso = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text);
  if (iso) return text;
  const dmy = /^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$/.exec(text);
  return dmy ? `${dmy[3]}-${two(Number(dmy[2]))}-${two(Number(dmy[1]))}` : null;
}

/** A quantity as Excel shows it: `1,000`, `1.000` and `1000` are one thousand pieces; blank or `-` is no entry; null is no number. */
export function pastedQty(text: string): string | null {
  const t = text.replace(/\s/g, '');
  if (t === '' || /^[-–—]$/.test(t)) return '';
  if (/^[1-9]\d{0,2}([.,]\d{3})+$/.test(t)) return String(Number(t.replace(/[.,]/g, '')));
  const plain = /^(\d+)(?:[.,](\d{1,6}))?$/.exec(t);
  if (!plain) return null;
  const fraction = (plain[2] ?? '').replace(/0+$/, '');
  return String(BigInt(plain[1]!)) + (fraction ? `.${fraction}` : '');
}

const is = (pattern: RegExp) => (cell: string) => pattern.test(cell);
const PART = is(/^((customer )?part ?(no|number|nomor)\.?|(no|nomor)\.? ?part)$/i);
const CODE = is(/^(id ?part|part ?id|item code|kode item)$/i);
const PO = is(/^(((customer )?po ?(no|number|nomor)\.?)|((no|nomor)\.? ?po))$/i);

export function parseKanban(text: string, month: string): Pasted {
  const grid = parseTsv(text);
  if (!grid.some((r) => r.some(Boolean))) return { rows: [], dates: [], problem: 'empty' };
  const head = grid.findIndex((r) => r.some(PART));
  if (head < 0) return { rows: [], dates: [], problem: 'noPart' };
  const column = (match: (cell: string) => boolean) => grid[head]!.findIndex(match);
  const [partAt, codeAt, poAt] = [column(PART), column(CODE), column(PO)];

  /** The longest run of rising dates in a row: single numbers elsewhere in the heading are no days. */
  const daysOf = (r: string[] | undefined): [number, string][] => {
    let best: [number, string][] = [];
    let run: [number, string][] = [];
    (r ?? []).forEach((cell, i) => {
      const date = i === partAt || i === codeAt || i === poAt ? null : headingDate(cell, month);
      if (!date) return;
      run = run.length && run[run.length - 1]![1] < date ? [...run, [i, date]] : [[i, date]];
      if (run.length > best.length) best = run;
    });
    return best;
  };
  const same = daysOf(grid[head]);
  // a data row under a one-row heading may hold numbers too, so the second row counts only without a part number
  const under = grid[head + 1]?.[partAt] ? [] : daysOf(grid[head + 1]);
  const [days, first] = under.length > same.length ? [under, head + 2] : [same, head + 1];
  if (!days.length) return { rows: [], dates: [], problem: 'noDays' };
  // any heading of another month refuses the sheet, also `1-Jan` after `31-Dec` without a year: no column is dropped in silence
  const headings = (days === under ? grid[head + 1]! : grid[head]!).flatMap((cell, i) =>
    i === partAt || i === codeAt || i === poAt ? [] : (headingDate(cell, month) ?? []),
  );
  if (headings.some((d) => !d.startsWith(month))) return { rows: [], dates: days.map(([, d]) => d), problem: 'otherMonth' };

  const rows: PastedRow[] = [];
  grid.slice(first).forEach((r, i) => {
    const partNo = r[partAt] ?? '';
    const code = codeAt < 0 ? '' : (r[codeAt] ?? '');
    const cells: Record<string, string> = {};
    const bad: string[] = [];
    for (const [at, date] of days) {
      const qty = pastedQty(r[at] ?? '');
      if (qty === null) bad.push(date);
      else if (qty !== '') cells[date] = qty;
    }
    // spacing, a row of weekdays or notes, and a row that says it is a total; any other quantities without a part are shown as a mistake
    if (!partNo && !code && (!Object.keys(cells).length || r.some((c) => /\b(total|jumlah|sum)\b/i.test(c)))) return;
    rows.push({ line: first + i + 1, partNo, code, po: poAt < 0 ? '' : (r[poAt] ?? ''), cells, bad });
  });
  return { rows, dates: days.map(([, d]) => d) };
}

/* ===================== Matching ===================== */

export type PastePart = { id: string; code: string; itemCode: string; itemName: string; uomDecimals?: number };
/** A row of the table a pasted row may belong to. */
export type PasteTarget = { key: string; customerItemId: string; po: string; days: Record<string, string> };
export type Issue = 'noPartNo' | 'unknownPart' | 'severalParts' | 'noPo' | 'severalPo' | 'twice' | 'notNumber';
export type Match = {
  row: PastedRow;
  part?: PastePart;
  po: string;
  /** Row of the table, absent for a part that starts a new PO. */
  target?: string;
  /** What differs from the table, from today on. */
  changes: Record<string, string>;
  /** Days with a kanban in the table and nothing in the paste: they stay. */
  untouched: string[];
  /** Days already past whose quantity differs: they are left as they are. */
  past: string[];
  issue?: Issue;
};

const plain = (s: string) => s.replace(/\s/g, '').toUpperCase();

/**
 * Finds each pasted row's part of the customer and its row of the table. A PO in the paste wins, then `po` typed for the
 * whole paste, then the PO the part has in the table when there is exactly one: a PO is never guessed.
 */
export function matchPaste(pasted: Pasted, parts: readonly PastePart[], targets: readonly PasteTarget[], po: string, today: string): Match[] {
  const seen = new Set<string>();
  // the whole sheet may be pasted: a part without any kanban that has no place in the table is no mistake
  const nothing = (row: PastedRow) => !row.bad.length && Object.values(row.cells).every((q) => Number(q) === 0);
  const matches = pasted.rows.map((row): Match => {
    const result: Match = { row, po: '', changes: {}, untouched: [], past: [] };
    if (!row.partNo && !row.code) return { ...result, issue: 'noPartNo' };
    const byNo = row.partNo ? parts.filter((p) => plain(p.code) === plain(row.partNo)) : [];
    const found = byNo.length ? byNo : row.code ? parts.filter((p) => plain(p.itemCode) === plain(row.code)) : [];
    if (!found.length) return { ...result, issue: 'unknownPart' };
    // two items share a part number: the plant's own code decides
    const exact = found.length > 1 ? found.filter((p) => row.code && plain(p.itemCode) === plain(row.code)) : found;
    if (exact.length !== 1) return { ...result, issue: 'severalParts' };
    const part = exact[0]!;
    result.part = part;
    if (row.bad.length) return { ...result, issue: 'notNumber' };
    const mine = targets.filter((t) => t.customerItemId === part.id);
    const wanted = (row.po || po).trim();
    const candidates = wanted ? mine.filter((t) => plain(t.po) === plain(wanted)) : mine;
    if (candidates.length > 1) return { ...result, po: wanted, issue: 'severalPo' };
    if (!candidates.length && !wanted) return { ...result, issue: 'noPo' };
    const target = candidates[0];
    result.target = target?.key;
    result.po = target?.po ?? wanted;
    const id = target?.key ?? `${part.id}|${plain(wanted)}`;
    if (seen.has(id)) return { ...result, issue: 'twice' };
    seen.add(id);
    for (const date of pasted.dates) {
      const has = target?.days[date] ?? '0';
      const qty = row.cells[date];
      if (qty === undefined) {
        if (date >= today && Number(has) > 0) result.untouched.push(date);
      } else if (Number(qty) !== Number(has)) {
        if (date < today) result.past.push(date);
        else result.changes[date] = qty;
      }
    }
    return result;
  });
  return matches.filter(
    (m) => !(nothing(m.row) && !m.target && (m.issue === undefined || m.issue === 'noPo' || m.issue === 'unknownPart' || m.issue === 'severalParts')),
  );
}
