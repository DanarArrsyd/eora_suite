import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { filterOptions, Select, SEARCH_THRESHOLD, type SelectOption } from './select';

const WOS: SelectOption[] = Array.from({ length: 12 }, (_, i) => ({
  value: `wo-${i + 1}`,
  label: `WO-P1-2026-${String(i + 1).padStart(4, '0')} · ${i % 2 ? 'REINF G LH' : 'BRACKET FRONT'} · 320 PCS`,
  keywords: i % 2 ? '4000A403-9' : '55112-17000',
}));

describe('filterOptions', () => {
  it('matches every typed word in any order and case, label first', () => {
    expect(filterOptions(WOS, '').length).toBe(12);
    expect(filterOptions(WOS, 'reinf lh').map((o) => o.value)).toEqual(['wo-2', 'wo-4', 'wo-6', 'wo-8', 'wo-10', 'wo-12']);
    expect(filterOptions(WOS, 'lh 0004').map((o) => o.value)).toEqual(['wo-4']);
    // the part number is searchable although only the part name is shown
    expect(filterOptions(WOS, '4000A403').length).toBe(6);
    expect(filterOptions(WOS, 'nothing here')).toEqual([]);
  });
});

function Picker({ options }: { options: SelectOption[] }) {
  const [value, setValue] = React.useState('');
  return (
    <>
      <Select aria-label="Work order" value={value} onValueChange={setValue} options={options} placeholder="Choose a work order" />
      <output>{value}</output>
    </>
  );
}

describe('Select', () => {
  it('opens a long list with a search box: type, then Enter chooses the first match', async () => {
    expect(WOS.length).toBeGreaterThan(SEARCH_THRESHOLD);
    const user = userEvent.setup();
    render(<Picker options={WOS} />);
    await user.click(screen.getByRole('combobox', { name: 'Work order' }));
    await user.type(screen.getByRole('combobox', { name: 'Search Work order' }), '0007');
    expect(screen.getAllByRole('option')).toHaveLength(1);
    await user.keyboard('{Enter}');
    expect(screen.getByText('wo-7')).toBeTruthy();
    expect(screen.getByRole('combobox', { name: 'Work order' }).textContent).toContain('WO-P1-2026-0007 · BRACKET FRONT');
  });

  it('marks the field touched when a search result is chosen (onBlur, forms validate on touch)', async () => {
    const user = userEvent.setup();
    let blurs = 0;
    render(<Select aria-label="Work order" value="" onValueChange={() => undefined} onBlur={() => (blurs += 1)} options={WOS} />);
    await user.click(screen.getByRole('combobox', { name: 'Work order' }));
    await user.type(screen.getByRole('combobox', { name: 'Search Work order' }), '0003');
    await user.keyboard('{Enter}');
    expect(blurs).toBe(1);
  });

  it('keeps a short list as a plain list without a search box', async () => {
    const user = userEvent.setup();
    render(<Picker options={WOS.slice(0, 3)} />);
    await user.click(screen.getByRole('combobox', { name: 'Work order' }));
    expect(screen.queryByRole('combobox', { name: 'Search Work order' })).toBeNull();
    expect(screen.getAllByRole('option')).toHaveLength(3);
  });
});
