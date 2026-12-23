import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { dispositionReasons } from './disposition-reasons';

const source = readFileSync(join(__dirname, '../../../api/app/Modules/Quality/Queries/DispositionsQuery.php'), 'utf8');
const query = source.slice(source.indexOf('REASONS = '), source.indexOf('order by m.leg_no'));
const reasons = [...query.matchAll(/when '[A-Z]+' then '([^']+)'/g)].map((m) => m[1]!);

describe('dispositionReasons (A14)', () => {
  it('knows every reason of the API', () => {
    expect(reasons).toHaveLength(6);
    // Burr is the same word in both languages
    expect(reasons.filter((r) => r !== 'Burr' && dispositionReasons(`Hold: ${r}`, 'id') === `Hold: ${r}`)).toEqual([]);
  });
  it('translates each line and keeps the notes', () => {
    expect(dispositionReasons('Hold: Visual (scratch, dent) — Scratch on flange; Reject: Crack; Release — OK', 'id')).toBe(
      'Hold: Visual (goresan, penyok) — Scratch on flange; Reject: Retak; Lolos — OK',
    );
    expect(dispositionReasons('Reject: Crack', 'en')).toBe('Reject: Crack');
    expect(dispositionReasons('Hold: Something new', 'id')).toBe('Hold: Something new');
  });
});
