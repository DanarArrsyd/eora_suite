'use client';

import * as React from 'react';
import Link from 'next/link';
import { ChevronDown, Menu, PanelLeftClose } from 'lucide-react';
import { cn, EoraMark, IconButton, NumericBadge, Tooltip, useText } from '@eora/ui';
import { hrefIn, itemBadge, moduleHref, type BadgeCounts, type NavModule } from '../navigation';
import { shellText } from './text';

/* ===================== EoraPrimarySidebar — modules only ===================== */
type PrimaryProps = {
  modules: NavModule[];
  activeModuleId: string | undefined;
  badgeFor: (m: NavModule) => number;
  onPreview: (moduleId: string) => void;
};

/** Slim icon rail. Roving focus with ↑/↓, → moves into the module menu. Tooltip on hover and focus. */
export function PrimarySidebar({ modules, activeModuleId, badgeFor, onPreview }: PrimaryProps) {
  const tx = useText(shellText);
  const refs = React.useRef<(HTMLAnchorElement | null)[]>([]);
  const ordered = [...modules.filter((m) => !m.pinBottom), ...modules.filter((m) => m.pinBottom)];

  const onKeyDown = (e: React.KeyboardEvent, index: number) => {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      const next = (index + (e.key === 'ArrowDown' ? 1 : -1) + ordered.length) % ordered.length;
      refs.current[next]?.focus();
    }
    if (e.key === 'ArrowRight') {
      e.preventDefault();
      document.querySelector<HTMLElement>('[data-module-menu] a, [data-module-menu] button')?.focus();
    }
  };

  const renderItem = (m: NavModule) => {
    const index = ordered.indexOf(m);
    const n = badgeFor(m);
    const Icon = m.icon;
    const active = m.id === activeModuleId;
    return (
      <li key={m.id}>
        <Tooltip side="right" content={n ? tx.moduleTip(m.label, n) : m.label}>
          <Link
            ref={(el) => {
              refs.current[index] = el;
            }}
            href={moduleHref(m.id)}
            onClick={() => onPreview(m.id)}
            onKeyDown={(e) => onKeyDown(e, index)}
            aria-label={n ? tx.moduleActions(m.label, n) : m.label}
            aria-current={active ? 'true' : undefined}
            className={cn(
              'relative grid size-11 place-items-center rounded-lg text-sidebar-ink transition-colors duration-[var(--dur-fast)] hover:bg-white/10 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white',
              active && 'bg-accent text-white',
            )}
          >
            <Icon aria-hidden="true" className="size-5" />
            {n ? <NumericBadge count={n} label={tx.toAction} className="absolute top-0.5 right-0 shadow-[0_0_0_2px_var(--color-bg-sidebar-primary)]" /> : null}
          </Link>
        </Tooltip>
      </li>
    );
  };

  return (
    <nav
      aria-label={tx.modules}
      className="relative flex h-full flex-col items-center gap-0.5 overflow-x-hidden overflow-y-auto bg-sidebar py-3 [scrollbar-width:none]"
    >
      <EoraMark tone="inverse" label="EORA Suite" className="mb-3 size-9" />
      <ul className="flex w-full flex-col items-center gap-0.5">{modules.filter((m) => !m.pinBottom).map(renderItem)}</ul>
      <div className="flex-1" />
      <ul className="flex w-full flex-col items-center gap-0.5">{modules.filter((m) => m.pinBottom).map(renderItem)}</ul>
    </nav>
  );
}

/* ===================== Module menu (secondary sidebar body, overlay and mobile sheet) ===================== */
type MenuProps = { module: NavModule; counts: BadgeCounts; pathname: string; size?: 'desktop' | 'touch'; onNavigate?: () => void };

/**
 * Grouped feature menu; groups collapsible; aria-current from the route. In a section whose groups start closed (Advanced,
 * D-171) the group of the current page is open.
 */
export function ModuleMenu({ module, counts, pathname, size = 'desktop', onNavigate }: MenuProps) {
  const tx = useText(shellText);
  const [collapsed, setCollapsed] = React.useState<Record<string, boolean>>({});
  const baseId = React.useId();
  return (
    <div data-module-menu className="flex flex-col gap-2">
      {module.groups.map((g, gi) => {
        const listId = `${baseId}-g${gi}`;
        // two sections may name a group alike (Production): each keeps its own state
        const key = `${module.id}/${g.label}`;
        const open = !(collapsed[key] ?? (module.groupsClosed === true && !g.items.some((i) => hrefIn(module, i) === pathname)));
        return (
          <div key={key}>
            <button
              type="button"
              aria-expanded={open}
              aria-controls={listId}
              onClick={() => setCollapsed((c) => ({ ...c, [key]: open }))}
              className="flex min-h-8 w-full items-center justify-between gap-2 rounded-md px-2 py-1.5 text-left text-xs font-semibold text-ink-2 hover:bg-hover hover:text-ink focus-visible:outline-2 focus-visible:outline-ring max-md:min-h-10"
            >
              <span>{g.label}</span>
              <ChevronDown aria-hidden="true" className={cn('size-4 transition-transform duration-[var(--dur-fast)]', !open && '-rotate-90')} />
            </button>
            <ul id={listId} hidden={!open} className="mt-0.5">
              {g.items.map((i) => {
                const href = hrefIn(module, i);
                const current = pathname === href;
                const n = itemBadge(i, counts);
                const Icon = i.icon;
                return (
                  <li key={i.id}>
                    <Link
                      href={href}
                      onClick={onNavigate}
                      aria-current={current ? 'page' : undefined}
                      className={cn(
                        'flex items-center gap-2 rounded-md px-3 py-1.5 font-medium text-ink hover:bg-hover focus-visible:outline-2 focus-visible:outline-ring',
                        size === 'touch' ? 'min-h-12 text-[15px]' : 'min-h-9 text-[13.5px]',
                        current && 'bg-selected font-semibold text-accent',
                      )}
                    >
                      <Icon aria-hidden="true" className={cn('size-4 shrink-0', current ? 'text-accent' : 'text-ink-2')} />
                      <span className="min-w-0 flex-1">{i.label}</span>
                      {n ? <NumericBadge count={n} label={tx.toAction} /> : null}
                    </Link>
                  </li>
                );
              })}
            </ul>
          </div>
        );
      })}
    </div>
  );
}

/* ===================== EoraSecondarySidebar (docked ≥ 1280 px) ===================== */
type SecondaryProps = { module: NavModule | undefined; counts: BadgeCounts; pathname: string; onClose: () => void; closeLabel?: string };

export function SecondarySidebar({ module, counts, pathname, onClose, closeLabel }: SecondaryProps) {
  const tx = useText(shellText);
  if (!module) return null;
  return (
    <nav aria-label={tx.moduleMenu(module.label)} className="flex h-full min-w-0 flex-col overflow-hidden border-r border-line bg-surface">
      <div className="flex h-[var(--shell-topbar-h)] shrink-0 items-center justify-between border-b border-line pr-3 pl-4">
        <span className="flex min-w-0 items-center gap-2 truncate text-[13px] font-semibold tracking-[0.06em] uppercase">
          <Menu aria-hidden="true" className="size-4" />
          {module.label}
        </span>
        <IconButton aria-label={closeLabel ?? tx.collapseMenu} onClick={onClose} className="text-ink-2">
          <PanelLeftClose aria-hidden="true" />
        </IconButton>
      </div>
      <div className="relative min-h-0 flex-1 overflow-y-auto px-2 pt-2 pb-6">
        <ModuleMenu module={module} counts={counts} pathname={pathname} />
      </div>
    </nav>
  );
}
