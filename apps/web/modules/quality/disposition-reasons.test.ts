import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { dispositionReasons } from './disposition-reasons';

const source = readFileSync(join(__dirname, '../../../api/app/Modules/Quality/Queries/DispositionsQuery.php'), 'utf8');
const query = source.slice(source.indexOf('REASONS = '), source.indexOf('order by m.leg_no'));
const words = (from: string) => {
  const part = query.slice(query.indexOf(from));
  return [...part.slice(0, part.search(/\bend\b/)).matchAll(/(?:then|else) '([^']+)'/g)].map((m) => m[1]!);
};
const decisions = words('case m.movement_code');
const reasons = words('case m.reason_code');

describe('dispositionReasons (A14)', () => {
  it('knows every decision and reason of the API, and how it joins them', () => {
    expect(decisions).toEqual(['Release', 'Hold', 'Rework', 'Reject']);
    expect(reasons).toHaveLength(6);
    // Burr is the same word in both languages
    expect(reasons.filter((r) => r !== 'Burr' && dispositionReasons(`Hold: ${r}`, 'id') === `Hold: ${r}`)).toEqual([]);
    for (const separator of ["coalesce(': ' ||", "coalesce(' — ' ||", "'; ' "]) expect(query).toContain(separator);
  });
  it('translates each line and keeps the notes', () => {
    expect(dispositionReasons('Hold: Visual (scratch, dent) — Scratch on flange; Reject: Crack; Release — OK', 'id')).toBe(
      'Hold: Visual (goresan, penyok) — Scratch on flange; Reject: Retak; Lolos — OK',
    );
    expect(dispositionReasons('Reject: Crack', 'en')).toBe('Reject: Crack');
    expect(dispositionReasons('Hold: Something new', 'id')).toBe('Hold: Something new');
  });
});
