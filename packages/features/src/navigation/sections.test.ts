import { describe, expect, it } from 'vitest';
import { NAV_MODULES } from './config';
import { localizedSections } from './localize';
import { buildPageIndex, searchPages } from './search';
import { matchMenu, NAV_SECTIONS } from './sections';
import { breadcrumbFor, hrefIn, itemHref, menusOf } from './selectors';
import type { NavModule } from './types';

const live = NAV_MODULES.flatMap((m) => m.groups.flatMap((g) => g.items.filter((i) => i.live).map((item) => ({ href: itemHref(m.id, item.id), item }))));
const everything = [...new Set(live.flatMap(({ item }) => [item.permission ?? [], item.menu ?? []].flat()))];
const hrefs = (modules: readonly NavModule[]) => modules.flatMap((m) => m.groups.flatMap((g) => g.items.map((i) => hrefIn(m, i))));
const section = (modules: readonly NavModule[], id: string) => modules.find((m) => m.id === id)!;

describe('menu sections (D-171, doc 57)', () => {
  const supervisor = menusOf(NAV_SECTIONS, everything);

  it('shows the Supervisor the eight daily menus first, then Advanced, Master Data and Administration', () => {
    expect(supervisor.map((s) => s.id)).toEqual(['daily', 'advanced', 'master', 'admin']);
    expect(section(supervisor, 'daily').groups.map((g) => g.label)).toEqual([
      'Part Stock',
      'Kanban',
      'SPK',
      'Incoming Material',
      'Production',
      'QC',
      'Repair',
      'Ship',
    ]);
    expect(section(localizedSections('id'), 'daily').groups.map((g) => g.label)).toEqual([
      'Stok Part',
      'Kanban',
      'SPK',
      'Material Masuk',
      'Produksi',
      'QC',
      'Repair',
      'Kirim',
    ]);
  });

  it('loses no page: every live page is in one place, at its own address', () => {
    expect(hrefs(supervisor).sort()).toEqual(live.map((l) => l.href).sort());
    expect(new Set(hrefs(supervisor)).size).toBe(live.length);
  });

  it('keeps a page in its daily menu until its replacement exists (doc 57 §9)', () => {
    const daily = Object.fromEntries(section(NAV_SECTIONS, 'daily').groups.map((g) => [g.label, g.items.map((i) => i.href)]));
    expect(daily).toEqual({
      'Part Stock': ['/inventory/part-stock'],
      Kanban: ['/demand/kanban'],
      SPK: ['/ppic/spk-line'],
      'Incoming Material': ['/materials/incoming'],
      Production: ['/production/floor'],
      QC: ['/quality/pending-qc', '/quality/inspection-lots'],
      Repair: ['/production/rework-orders'],
      Ship: ['/delivery/ship'],
    });
    const advanced = hrefs([section(NAV_SECTIONS, 'advanced')]);
    for (const replaced of [
      '/demand/sales-orders',
      '/delivery/allocation-pick',
      '/delivery/shipments',
      '/inventory/stock-overview',
      '/inventory/material-at-production',
      '/ppic/daily-recovery',
      '/ppic/work-orders',
      '/materials/inbound-schedule',
      '/materials/rm-receipts',
      '/materials/incoming-release',
      '/materials/material-issue',
      '/production/spk-line',
      '/production/runs',
      '/production/postings',
      '/warehouse/fg-receipt',
    ]) {
      expect(advanced).toContain(replaced);
    }
  });

  it('shows a menu by permission as before (D-126): no section without a page of the user', () => {
    const operator = menusOf(NAV_SECTIONS, ['production.run.view', 'production.run.create']);
    expect(operator.map((s) => s.id)).toEqual(['daily', 'advanced']);
    expect(hrefs(operator)).toEqual(['/production/floor', '/production/runs']);
    expect(menusOf(NAV_SECTIONS, ['core.users_roles.view', 'core.users_roles.post']).map((s) => s.id)).toEqual(['admin']);
    expect(menusOf(NAV_SECTIONS, [])).toEqual([]);
  });

  it('places an address in the menu of the user, and only there', () => {
    const crumbs = (path: string) => breadcrumbFor(matchMenu(supervisor, path)).map((c) => c.label);
    expect(crumbs('/ppic/spk-line')).toEqual(['Daily Work', 'SPK', 'SPK Line']);
    expect(crumbs('/production/spk-line')).toEqual(['Advanced', 'Production', 'SPK Line']);
    expect(crumbs('/inventory/reversals')).toEqual(['Advanced', 'Inventory', 'Reversals']);
    expect(crumbs('/master/items')).toEqual(['Master Data', 'Parts', 'Items']);
    expect(crumbs('/advanced')).toEqual(['Advanced']);
    for (const none of ['/inventory', '/daily/part-stock', '/ppic/control-tower', '/']) expect(matchMenu(supervisor, none)).toBeUndefined();
  });

  it('finds every menu in the search, SPK Line at both of its addresses', () => {
    const index = buildPageIndex(supervisor);
    expect(new Set(index.map((e) => e.id)).size).toBe(index.length);
    expect(
      searchPages(index, 'spk line')
        .map((h) => h.href)
        .sort(),
    ).toEqual(['/ppic/spk-line', '/production/spk-line']);
    expect(searchPages(index, 'reversals')[0]?.path).toBe('Advanced › Inventory');
    expect(searchPages(buildPageIndex(localizedSections('id')), 'lanjutan')[0]?.href).toBe('/advanced');
  });
});
