import { describe, expect, it } from 'vitest';
import { NAV_MODULES } from './config';
import { NAV_ID } from './labels.id';
import { localizedModules } from './localize';
import { NAV_SECTIONS } from './sections';
import { buildPageIndex, searchPages } from './search';
import { matchRoute } from './selectors';

const labels = [...NAV_MODULES, ...NAV_SECTIONS].flatMap((m) => [m.label, ...m.groups.flatMap((g) => [g.label, ...g.items.map((i) => i.label)])]);

describe('navigation in Indonesian (A14, doc 56)', () => {
  it('names every module, group and menu, and nothing that is gone', () => {
    expect([...new Set(labels)].filter((l) => !NAV_ID[l])).toEqual([]);
    // the breadcrumb of the notifications page is outside the modules
    expect(Object.keys(NAV_ID).filter((l) => !labels.includes(l) && l !== 'Notifications')).toEqual([]);
  });

  it('changes labels only: routes, permissions and badges stay', () => {
    const strip = (modules: readonly object[]) =>
      JSON.stringify(modules, (key, value: unknown) => (['label', 'english', 'icon'].includes(key) ? undefined : value));
    expect(strip(localizedModules('id'))).toBe(strip(localizedModules('en')));
    expect(matchRoute(localizedModules('id'), '/materials/rm-receipts')?.item?.label).toBe('Penerimaan Bahan Baku');
  });

  it('finds a page by its Indonesian name, its English name and its initials', () => {
    const index = buildPageIndex(localizedModules('id'));
    const first = (query: string) => searchPages(index, query)[0]?.href;
    expect(first('pengeluaran bahan')).toBe('/materials/material-issue');
    expect(first('material issue')).toBe('/materials/material-issue');
    expect(first('mps')).toBe('/ppic/mps');
  });
});
