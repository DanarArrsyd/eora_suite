import { act, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { dictionary, getLocale, setLocale, text, useText } from './index';

const sample = dictionary({ hello: 'Hello', left: (qty: string) => `${qty} left` }, { hello: 'Halo', left: (qty: string) => `sisa ${qty}` });

function Sample() {
  const tx = useText(sample);
  return (
    <p>
      {tx.hello}, {tx.left('5 PCS')}
    </p>
  );
}

afterEach(() => act(() => setLocale('en')));

describe('the language in use (A14)', () => {
  it('starts in the language of the browser and changes every text at once', () => {
    render(<Sample />);
    expect(screen.getByText('Hello, 5 PCS left')).toBeInTheDocument();
    act(() => setLocale('id'));
    expect(screen.getByText('Halo, sisa 5 PCS')).toBeInTheDocument();
    expect(text(sample).hello).toBe('Halo');
  });

  it('is remembered on the device', () => {
    act(() => setLocale('id'));
    expect(window.localStorage.getItem('eora.locale')).toBe('id');
    expect(getLocale()).toBe('id');
  });
});
