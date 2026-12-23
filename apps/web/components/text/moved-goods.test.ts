import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { movedGoods } from './moved-goods';

const query = (path: string) => readFileSync(join(__dirname, '../../../api/app/Modules', path), 'utf8');

describe('movedGoods (A14)', () => {
  it('knows the words the API joins', () => {
    for (const path of ['Delivery/Queries/ShipmentsQuery.php', 'Warehouse/Queries/FgReceiptsQuery.php']) {
      expect(query(path)).toContain("string_agg(i.code || ' ' || coalesce(lt.lot_no, 'no lot') || ' ' ||");
    }
    expect(query('Delivery/Queries/ShipmentsQuery.php')).toContain("'replaces ' || rd.doc_no) || ')', '; ' order by");
  });
  it('translates them and keeps codes, lots and quantities', () => {
    const shipped = 'BRK-A100 L2611-0001 5 PCS (SO-1 1/1); NUT-M8 no lot 20 PCS (replaces CRT-P1-2026-0001)';
    expect(movedGoods(shipped, 'id')).toBe('BRK-A100 L2611-0001 5 PCS (SO-1 1/1); NUT-M8 tanpa lot 20 PCS (mengganti CRT-P1-2026-0001)');
    expect(movedGoods(shipped, 'en')).toBe(shipped);
  });
});
