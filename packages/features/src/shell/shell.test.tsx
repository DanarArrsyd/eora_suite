import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { axeViolations } from '../../../ui/src/test/axe';

let pathname = '/ppic/control-tower';
vi.mock('next/navigation', () => ({ usePathname: () => pathname, useRouter: () => ({ push: vi.fn() }) }));

import { AppShell } from './app-shell';
import { Providers } from '../test/providers';
import type { ShellIdentity } from './session';

function renderShell(identity?: ShellIdentity) {
  return render(
    <Providers identity={identity}>
      <AppShell>
        <h1>Page content</h1>
      </AppShell>
    </Providers>,
  );
}

beforeEach(() => {
  pathname = '/ppic/control-tower';
  window.localStorage.clear();
});

describe('AppShell', () => {
  it('renders primary module navigation with actionable badge names (D-025)', () => {
    renderShell();
    const modules = screen.getByRole('navigation', { name: 'Modules' });
    expect(within(modules).getByRole('link', { name: 'PPIC / Planning, 1 to action' })).toHaveAttribute('aria-current', 'true');
    expect(within(modules).getByRole('link', { name: 'Dashboard, 3 to action' })).toBeInTheDocument();
    expect(within(modules).getByRole('link', { name: 'Demand' })).toBeInTheDocument();
  });

  it('marks the current page in the module menu and breadcrumb', () => {
    renderShell();
    const menu = screen.getByRole('navigation', { name: 'PPIC / Planning menu' });
    expect(within(menu).getByRole('link', { name: 'Control Tower' })).toHaveAttribute('aria-current', 'page');
    const crumbs = screen.getByRole('navigation', { name: 'Breadcrumb' });
    expect(within(crumbs).getByText('Control Tower')).toHaveAttribute('aria-current', 'page');
  });

  it('does not expose items that depend on OPEN decisions', () => {
    pathname = '/demand/customer-po';
    renderShell();
    expect(screen.queryByRole('link', { name: 'Demand Netting' })).not.toBeInTheDocument();
  });

  it('moves focus between modules with arrow keys', async () => {
    renderShell();
    const user = userEvent.setup();
    const first = screen.getByRole('link', { name: 'Dashboard, 3 to action' });
    first.focus();
    await user.keyboard('{ArrowDown}');
    expect(screen.getByRole('link', { name: 'Demand' })).toHaveFocus();
    await user.keyboard('{ArrowUp}{ArrowUp}');
    expect(screen.getByRole('link', { name: 'Analytics' })).toHaveFocus(); // wraps to last module allowed for the role
  });

  it('opens the search dialog with Ctrl+K and Cmd+K and closes with Escape', async () => {
    renderShell();
    const user = userEvent.setup();
    await user.keyboard('{Control>}k{/Control}');
    expect(screen.getByRole('dialog', { name: 'Search' })).toBeInTheDocument();
    await user.keyboard('{Escape}');
    expect(screen.queryByRole('dialog', { name: 'Search' })).not.toBeInTheDocument();
    await user.keyboard('{Meta>}k{/Meta}');
    expect(screen.getByRole('dialog', { name: 'Search' })).toBeInTheDocument();
  });

  it('collapses groups with an accessible toggle', async () => {
    renderShell();
    const user = userEvent.setup();
    const menu = screen.getByRole('navigation', { name: 'PPIC / Planning menu' });
    const toggle = within(menu).getByRole('button', { name: 'Reports' });
    expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await user.click(toggle);
    expect(toggle).toHaveAttribute('aria-expanded', 'false');
    expect(within(menu).queryByRole('link', { name: 'Daily Delivery' })).not.toBeInTheDocument();
  });

  it('mobile navigation sheet: focus on Close, drill-down, Escape returns focus to Menu', async () => {
    renderShell();
    const user = userEvent.setup();
    const trigger = screen.getByRole('button', { name: 'Menu' });
    await user.click(trigger);
    const sheet = screen.getByRole('dialog', { name: 'EORA Suite' });
    expect(within(sheet).getByRole('button', { name: 'Close navigation' })).toHaveFocus();
    expect(trigger).toHaveAttribute('aria-expanded', 'true');
    await user.click(within(sheet).getByRole('button', { name: 'All modules' }));
    expect(within(sheet).getByRole('button', { name: /Quality/ })).toBeInTheDocument();
    await user.keyboard('{Escape}');
    expect(screen.queryByRole('dialog', { name: 'EORA Suite' })).not.toBeInTheDocument();
    expect(trigger).toHaveFocus();
  });

  it('switching the prototype role filters modules and badges', async () => {
    renderShell();
    expect(screen.getByRole('note')).toHaveTextContent('Prototype review');
    const user = userEvent.setup();
    await user.click(screen.getByRole('button', { name: /Account menu/ }));
    await user.click(screen.getByRole('menuitemradio', { name: 'Quality Inspector' }));
    const modules = screen.getByRole('navigation', { name: 'Modules' });
    expect(within(modules).queryByRole('link', { name: /PPIC/ })).not.toBeInTheDocument();
    expect(within(modules).getByRole('link', { name: 'Quality, 4 to action' })).toBeInTheDocument();
  });

  it('signed in: no prototype note, no mock badge numbers and no prototype role switch', async () => {
    // the live inbox is not under test here: an empty answer keeps the bell quiet
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify({ data: [], meta: { actionRequired: 0, unread: 0 } }), { status: 200 })),
    );
    pathname = '/inventory/opening-balances';
    const selectLocale = vi.fn(async () => undefined);
    renderShell({
      user: { name: 'Plant Admin', email: 'admin@example.test' },
      tenant: { id: 't1', code: 'demo', name: 'Demo Stamping' },
      tenants: [{ id: 't1', code: 'demo', name: 'Demo Stamping' }],
      plants: [{ id: 'p1', code: 'P1', name: 'Plant 1' }],
      activePlantId: 'p1',
      permissions: ['inventory.opening.view', 'inventory.opening.approve', 'quality.inspection.view'],
      selectTenant: async () => undefined,
      selectPlant: async () => undefined,
      selectLocale,
      signOut: async () => undefined,
    });
    expect(screen.queryByRole('note')).not.toBeInTheDocument();
    const modules = screen.getByRole('navigation', { name: 'Modules' });
    for (const link of within(modules).getAllByRole('link')) expect(link).not.toHaveAccessibleName(/to action/);
    expect(screen.queryByText(/to action/)).not.toBeInTheDocument();
    const user = userEvent.setup();
    await user.click(screen.getByRole('button', { name: /Account menu/ }));
    // the only choice in the menu is the language, stored with the account (A14)
    expect(screen.getAllByRole('menuitemradio').map((r) => r.textContent)).toEqual(['English', 'Indonesia']);
    expect(screen.getByRole('menuitemradio', { name: 'English' })).toBeChecked();
    expect(screen.queryByText(/Prototype: mock modules/)).not.toBeInTheDocument();
    expect(screen.getByRole('menuitem', { name: 'Sign out' })).toBeInTheDocument();
    await user.click(screen.getByRole('menuitemradio', { name: 'Indonesia' }));
    expect(selectLocale).toHaveBeenCalledWith('id');
    vi.unstubAllGlobals();
  });

  it('signed in: Advanced groups start closed, except the one of the current page (D-171)', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify({ data: [], meta: { actionRequired: 0, unread: 0 } }), { status: 200 })),
    );
    pathname = '/inventory/reversals';
    renderShell({
      user: { name: 'Supervisor', email: 'sup@example.test' },
      tenant: { id: 't1', code: 'demo', name: 'Demo Stamping' },
      tenants: [{ id: 't1', code: 'demo', name: 'Demo Stamping' }],
      plants: [{ id: 'p1', code: 'P1', name: 'Plant 1' }],
      activePlantId: 'p1',
      permissions: [
        'inventory.reversal.view',
        'inventory.reversal.approve',
        'production.unplanned.view',
        'production.unplanned.review',
        'production.run.view',
        'production.run.create',
      ],
      selectTenant: async () => undefined,
      selectPlant: async () => undefined,
      selectLocale: async () => undefined,
      signOut: async () => undefined,
    });
    const user = userEvent.setup();
    const modules = screen.getByRole('navigation', { name: 'Modules' });
    expect(
      within(modules)
        .getAllByRole('link')
        .map((l) => l.getAttribute('aria-label')),
    ).toEqual(['Daily Work', 'Advanced']);
    expect(within(modules).getByRole('link', { name: 'Advanced' })).toHaveAttribute('aria-current', 'true');
    const advanced = screen.getByRole('navigation', { name: 'Advanced menu' });
    expect(within(advanced).getByRole('link', { name: 'Reversals' })).toHaveAttribute('aria-current', 'page');
    const production = within(advanced).getByRole('button', { name: 'Production' });
    expect(production).toHaveAttribute('aria-expanded', 'false');
    await user.click(production);
    expect(within(advanced).getByRole('link', { name: 'Unplanned Output' })).toHaveAttribute('href', '/production/unplanned-output');
    await user.click(production);
    // the daily menu with the same name is open and keeps its own state
    await user.click(within(modules).getByRole('link', { name: 'Daily Work' }));
    const daily = screen.getByRole('navigation', { name: 'Daily Work menu' });
    expect(within(daily).getByRole('button', { name: 'Production' })).toHaveAttribute('aria-expanded', 'true');
    expect(within(daily).getByRole('link', { name: 'Production Runs' })).toHaveAttribute('href', '/production/runs');
    vi.unstubAllGlobals();
  });

  it('signed in, on a phone: an old module address opens the menus of the user, never the whole module (D-126)', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify({ data: [], meta: { actionRequired: 0, unread: 0 } }), { status: 200 })),
    );
    pathname = '/inventory';
    renderShell({
      user: { name: 'Inventory', email: 'inv@example.test' },
      tenant: { id: 't1', code: 'demo', name: 'Demo Stamping' },
      tenants: [{ id: 't1', code: 'demo', name: 'Demo Stamping' }],
      plants: [{ id: 'p1', code: 'P1', name: 'Plant 1' }],
      activePlantId: 'p1',
      permissions: ['inventory.stock.view'],
      selectTenant: async () => undefined,
      selectPlant: async () => undefined,
      selectLocale: async () => undefined,
      signOut: async () => undefined,
    });
    const user = userEvent.setup();
    await user.click(screen.getByRole('button', { name: 'Menu' }));
    const sheet = screen.getByRole('dialog', { name: 'EORA Suite' });
    expect(
      within(sheet)
        .getAllByRole('link')
        .map((l) => l.getAttribute('href')),
    ).toEqual(['/daily', '/inventory/part-stock']);
    vi.unstubAllGlobals();
  });

  it('highlights no module on pages outside module navigation', () => {
    pathname = '/system/ui-kit';
    renderShell();
    const modules = screen.getByRole('navigation', { name: 'Modules' });
    expect(
      within(modules)
        .queryAllByRole('link')
        .filter((l) => l.getAttribute('aria-current') === 'true'),
    ).toHaveLength(0);
    expect(within(screen.getByRole('navigation', { name: 'Breadcrumb' })).getByText('UI kit')).toHaveAttribute('aria-current', 'page');
  });

  it('has no axe violations in the default shell', async () => {
    const { container } = renderShell();
    expect(await axeViolations(container)).toEqual([]);
  });
});
