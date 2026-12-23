import { ListTodo, Layers2 } from 'lucide-react';
import { NAV_MODULES } from './config';
import { itemHref, matchRoute, type RouteMatch } from './selectors';
import { DAILY_MENUS, type NavGroup, type NavItem, type NavModule } from './types';

/** Modules that keep their own place in the sidebar (doc 57 §2). */
const OWN_SECTION = ['master', 'admin'];

const listed = (moduleId: string, item: NavItem): NavItem => ({ ...item, href: itemHref(moduleId, item.id) });

/**
 * The sidebar of a signed-in user (D-171, doc 57): the daily menus first, then every other live page under Advanced,
 * grouped by its module, then Master Data and Administration. Only the place of a menu is decided here; the pages, their
 * addresses and permissions stay those of `NAV_MODULES`.
 */
export function menuSections(modules: readonly NavModule[]): NavModule[] {
  const own = modules.filter((m) => OWN_SECTION.includes(m.id));
  const work = modules
    .filter((m) => !OWN_SECTION.includes(m.id))
    .map((m) => ({ label: m.label, items: m.groups.flatMap((g) => g.items.filter((i) => i.live).map((i) => listed(m.id, i))) }));
  const all = work.flatMap((g) => g.items);
  const daily: NavGroup[] = DAILY_MENUS.map((label) => ({ label, items: all.filter((i) => i.daily === label) }));
  const advanced: NavGroup[] = work.map((g) => ({ ...g, items: g.items.filter((i) => !i.daily) })).filter((g) => g.items.length > 0);
  return [
    { id: 'daily', label: 'Daily Work', icon: ListTodo, groups: daily },
    { id: 'advanced', label: 'Advanced', icon: Layers2, groupsClosed: true, groups: advanced },
    ...own,
  ];
}

export const NAV_SECTIONS: readonly NavModule[] = menuSections(NAV_MODULES);

/** The place of a pathname in the user's menus: the section, and the item whose address it is. */
export function matchMenu(sections: readonly NavModule[], pathname: string): RouteMatch | undefined {
  const address = `/${pathname.split('/').filter(Boolean).slice(0, 2).join('/')}`;
  for (const section of sections) {
    for (const group of section.groups) {
      const item = group.items.find((i) => i.href === address);
      if (item) return { module: section, item, group: group.label };
    }
  }
  // the section itself, or a page of a module that keeps its place; `/daily/…` is no address
  const own = matchRoute(sections, pathname);
  return own?.item?.href ? undefined : own;
}
