import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { NAV_ID } from '../../../packages/features/src/navigation/labels.id';

const DIR = join(__dirname, '../../../docs/guide');
/** `- **Menu** (Nama Indonesia) — what it is for`, as every role guide lists its menus. */
const ITEM = /^- \*\*([^*]+)\*\*(?: \((.+?)\))? — /;

describe('role guides (A14, doc 56)', () => {
  const guides = readdirSync(DIR).filter((f) => f !== 'README.md');

  it.each(guides)('%s names each menu as the app does, in both languages', (file) => {
    const guide = readFileSync(join(DIR, file), 'utf8');
    const menus = guide.slice(guide.indexOf('## Menu Anda')).split('\n## ')[0]!;
    const bullets = menus.split('\n').filter((line) => line.startsWith('- **'));
    expect(bullets.filter((line) => !ITEM.test(line))).toEqual([]);
    const items = bullets.map((line) => line.match(ITEM)!);
    expect(items.length).toBeGreaterThan(0);
    for (const [, english, indonesian] of items) {
      expect(NAV_ID, english).toHaveProperty([english!]);
      expect(indonesian ?? english, english).toBe(NAV_ID[english!]);
    }
  });
});
