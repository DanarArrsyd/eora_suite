'use client';

import * as React from 'react';
import { usePathname } from 'next/navigation';
import {
  localizedModules,
  localizedSections,
  matchMenu,
  matchRoute,
  menusOf,
  moduleBadge,
  visibleModules,
  type BadgeCounts,
  type NavModule,
  type RouteMatch,
} from '../navigation';
import { useLocale } from '@eora/ui';
import { useShellSession } from './session';

export type ShellNavigation = {
  modules: NavModule[];
  /** The user's menus by the module in their address: an old module link still lists its pages (D-171). */
  byAddress: NavModule[];
  counts: BadgeCounts;
  match: RouteMatch | undefined;
  /** Module whose menu is shown in the secondary sidebar (route module, or a module previewed from the primary sidebar). */
  menuModule: NavModule | undefined;
  /** Module highlighted in the primary sidebar: route module or previewed module; none on non-module pages. */
  activeModuleId: string | undefined;
  setMenuModuleId: (id: string | undefined) => void;
  badgeFor: (m: NavModule) => number;
  pathname: string;
};

/** Navigation state derived from the single config + session role + current route. */
export function useShellNavigation(): ShellNavigation {
  const pathname = usePathname() ?? '/';
  const { role, source, identity } = useShellSession();
  const permissions = identity?.permissions;
  const locale = useLocale();
  const all = localizedModules(locale);
  const modules = React.useMemo(() => {
    // a signed-in user: the daily menus first, the rest under Advanced (D-171); only pages on the live API whose permission
    // the user holds (D-126). Pages not built yet and mock screens stay out of the menu (the server still decides every call)
    if (permissions) return menusOf(localizedSections(locale), permissions);
    // the prototype without a session (design review): the prototype role's modules
    return visibleModules(all, { allowedModules: source.allowedModules(role), showPendingDecisions: false });
  }, [all, locale, role, source, permissions]);
  const byAddress = React.useMemo(() => (permissions ? menusOf(all, permissions) : modules), [all, permissions, modules]);
  // badge numbers come from the mock source only for the prototype; signed in there is no live count yet, so none shows
  // (D-025: a number must be real work to act on). The bell reads the live inbox itself.
  const signedIn = !!permissions;
  const counts = React.useMemo<BadgeCounts>(() => (signedIn ? {} : source.badgeCounts(role)), [signedIn, role, source]);
  // the route's place in the user's menus, else in the whole navigation: a page may be open without being a menu of theirs
  const match = React.useMemo(() => matchMenu(modules, pathname) ?? matchRoute(all, pathname), [modules, all, pathname]);
  // A module previewed from the primary sidebar applies only to the route it was chosen on.
  const [preview, setPreview] = React.useState<{ pathname: string; moduleId: string } | undefined>(undefined);
  const menuModuleId = preview?.pathname === pathname ? preview.moduleId : undefined;
  const setMenuModuleId = React.useCallback((id: string | undefined) => setPreview(id ? { pathname, moduleId: id } : undefined), [pathname]);

  // the secondary menu comes from the user's own modules only: a deep link into another module never shows its full menu
  const menuModule = modules.find((m) => m.id === (menuModuleId ?? match?.module.id)) ?? modules[0];
  const badgeFor = React.useCallback((m: NavModule) => moduleBadge(m, counts), [counts]);
  const activeModuleId = menuModuleId ?? match?.module.id;
  return { modules, byAddress, counts, match, menuModule, activeModuleId, setMenuModuleId, badgeFor, pathname };
}
