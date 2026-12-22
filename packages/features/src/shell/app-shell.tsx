'use client';

import * as React from 'react';
import { FlaskConical } from 'lucide-react';
import { cn, useLocale, useText } from '@eora/ui';
import { localizedTrail, trailForPath } from '../navigation';
import { GlobalSearchDialog, MobileNavSheet, SecondaryOverlay } from './overlays';
import { OfflineNote } from './offline-note';
import { PrimarySidebar, SecondarySidebar } from './sidebars';
import { useShellSession } from './session';
import { Topbar } from './topbar';
import { useShellNavigation } from './use-navigation';
import { shellText } from './text';

/**
 * EoraAppShell — primary sidebar (modules) + secondary sidebar (grouped features) + topbar + workspace.
 * Docked secondary ≥ 1280 px; overlay 768–1279 px; mobile sheet < 768 px (navigation doc §2, §8–9).
 */
export function AppShell({ children }: { children: React.ReactNode }) {
  const tx = useText(shellText);
  const nav = useShellNavigation();
  const { identity } = useShellSession();
  const locale = useLocale();
  const [collapsed, setCollapsed] = React.useState(false);
  const [overlayOpen, setOverlayOpen] = React.useState(false);
  const [searchOpen, setSearchOpenState] = React.useState(false);
  const returnFocus = React.useRef<HTMLElement | null>(null);
  /** Remember the focused element so controlled dialogs can restore focus on close. */
  const rememberFocus = () => {
    returnFocus.current = document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : null;
  };
  const setSearchOpen = React.useCallback((open: boolean) => {
    if (open) rememberFocus();
    setSearchOpenState(open);
  }, []);

  React.useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        setSearchOpen(true);
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [setSearchOpen]);

  const isOverlayWidth = () => window.matchMedia('(max-width: 1279px)').matches;
  const toggleSecondary = () => {
    if (!isOverlayWidth()) return setCollapsed((c) => !c);
    rememberFocus();
    setOverlayOpen((o) => !o);
  };
  const previewModule = (id: string) => {
    nav.setMenuModuleId(id);
    if (isOverlayWidth()) {
      rememberFocus();
      setOverlayOpen(true);
    } else setCollapsed(false);
  };

  return (
    <>
      <a
        href="#main"
        className="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-90 focus:rounded-md focus:bg-surface focus:px-4 focus:py-2 focus:font-semibold focus:shadow-[var(--shadow-popover)]"
      >
        {tx.skip}
      </a>
      <div
        className={cn(
          // one row for the workspace; the prototype note (no session) adds an auto row above it
          'grid h-dvh overflow-x-clip',
          identity ? 'grid-rows-[minmax(0,1fr)]' : 'grid-rows-[auto_minmax(0,1fr)]',
          'grid-cols-[minmax(0,1fr)] md:grid-cols-[var(--shell-primary-w)_minmax(0,1fr)]',
          collapsed ? 'xl:grid-cols-[var(--shell-primary-w)_minmax(0,1fr)]' : 'xl:grid-cols-[var(--shell-primary-w)_var(--shell-secondary-w)_minmax(0,1fr)]',
        )}
      >
        {/* signed in, every menu page runs on the live API: the prototype note shows only on review pages without a session */}
        {identity ? null : (
          <div role="note" className="col-span-full flex items-center gap-2 border-b border-line bg-stat-warn-bg px-4 py-1.5 text-xs text-stat-warn-fg">
            <FlaskConical aria-hidden="true" className="size-4 shrink-0" />
            <span>
              <b className="font-semibold">EORA Suite · Prototype review.</b> No session: modules, Mock data and navigation badges come from mock adapters.
            </span>
          </div>
        )}
        {/* min-h-0: a grid item never grows past its row; the sidebars scroll inside, the page itself never scrolls */}
        <div className="hidden min-h-0 md:block">
          <PrimarySidebar modules={nav.modules} activeModuleId={nav.activeModuleId} badgeFor={nav.badgeFor} onPreview={previewModule} />
        </div>
        {!collapsed ? (
          <div className="hidden min-h-0 xl:block">
            <SecondarySidebar module={nav.menuModule} counts={nav.counts} pathname={nav.pathname} onClose={() => setCollapsed(true)} />
          </div>
        ) : null}
        <div className="flex min-h-0 min-w-0 flex-col">
          <Topbar
            trail={nav.match ? trailForPath(nav.match, nav.pathname) : localizedTrail(trailForPath(undefined, nav.pathname), locale)}
            context={nav.match?.item?.topbarContext}
            actionCount={nav.counts.bell ?? 0}
            onOpenSearch={() => setSearchOpen(true)}
            onToggleSecondary={toggleSecondary}
            mobileMenuTrigger={
              <MobileNavSheet modules={nav.modules} activeModule={nav.match?.module} counts={nav.counts} badgeFor={nav.badgeFor} pathname={nav.pathname} />
            }
          />
          <OfflineNote />
          {/* relative: absolutely positioned descendants (sr-only labels) stay inside this scroll area, never stretch the page */}
          <main id="main" tabIndex={-1} className="relative min-h-0 flex-1 overflow-auto focus:outline-none">
            {children}
          </main>
        </div>
      </div>
      <SecondaryOverlay
        open={overlayOpen}
        onOpenChange={setOverlayOpen}
        module={nav.menuModule}
        counts={nav.counts}
        pathname={nav.pathname}
        returnFocusTo={returnFocus}
      />
      <GlobalSearchDialog open={searchOpen} onOpenChange={setSearchOpen} modules={nav.modules} returnFocusTo={returnFocus} />
    </>
  );
}
