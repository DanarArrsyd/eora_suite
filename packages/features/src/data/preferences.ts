'use client';

import * as React from 'react';

/**
 * Per-user UI preferences (density, page size, column visibility). Production: stored server-side per user
 * (doc 22 §5); this localStorage adapter is a cached convenience only and never holds business data.
 */
export interface PreferenceSource {
  read(key: string): string | null;
  write(key: string, value: string): void;
  subscribe(listener: () => void): () => void;
}

const listeners = new Set<() => void>();
export const localPreferenceSource: PreferenceSource = {
  read(key) {
    try {
      return window.localStorage.getItem(key);
    } catch {
      return null;
    }
  },
  write(key, value) {
    try {
      window.localStorage.setItem(key, value);
    } catch {
      /* storage blocked: preference lasts for this page only */
    }
    listeners.forEach((l) => l());
  },
  subscribe(listener) {
    listeners.add(listener);
    const onStorage = () => listener();
    window.addEventListener('storage', onStorage);
    return () => {
      listeners.delete(listener);
      window.removeEventListener('storage', onStorage);
    };
  },
};

/** Typed preference with a server-safe fallback. `parse` rejects unknown stored values. */
export function usePreference<T extends string>(
  key: string,
  fallback: T,
  parse: (raw: string) => T | undefined,
  source: PreferenceSource = localPreferenceSource,
) {
  const raw = React.useSyncExternalStore(
    source.subscribe,
    () => source.read(key),
    () => null,
  );
  const value = (raw !== null ? parse(raw) : undefined) ?? fallback;
  const set = React.useCallback((v: T) => source.write(key, v), [key, source]);
  return [value, set] as const;
}

export type Density = 'comfortable' | 'compact';
/** D-154 (doc 46 U-2): Compact is the default for new users; a stored choice is kept. */
export function useDensityPreference() {
  return usePreference<Density>('eora.pref.table-density', 'compact', (r) => (r === 'compact' || r === 'comfortable' ? r : undefined));
}

/** Column widths the user dragged, per table (content width in px); a missing column keeps its natural width. */
export type ColumnWidths = Record<string, number>;
export const COLUMN_WIDTH_MIN = 48;
export const COLUMN_WIDTH_MAX = 800;

function parseWidths(raw: string | null): ColumnWidths {
  if (!raw) return {};
  try {
    const v: unknown = JSON.parse(raw);
    if (!v || typeof v !== 'object' || Array.isArray(v)) return {};
    const out: ColumnWidths = {};
    for (const [k, w] of Object.entries(v as Record<string, unknown>)) {
      if (typeof w === 'number' && Number.isFinite(w)) out[k] = Math.min(COLUMN_WIDTH_MAX, Math.max(COLUMN_WIDTH_MIN, Math.round(w)));
    }
    return out;
  } catch {
    return {};
  }
}

/**
 * Excel-like column widths (owner 2026-12-09, D-155): kept per user and table. `set(id, null)` returns a column to its
 * natural width; `reset()` returns every column.
 */
export function useColumnWidths(table: string, source: PreferenceSource = localPreferenceSource) {
  const key = `eora.pref.column-widths.${table}`;
  const raw = React.useSyncExternalStore(
    source.subscribe,
    () => source.read(key),
    () => null,
  );
  const widths = React.useMemo(() => parseWidths(raw), [raw]);
  const set = React.useCallback(
    (id: string, width: number | null) => {
      const next = { ...parseWidths(source.read(key)) };
      if (width === null) delete next[id];
      else next[id] = Math.min(COLUMN_WIDTH_MAX, Math.max(COLUMN_WIDTH_MIN, Math.round(width)));
      source.write(key, JSON.stringify(next));
    },
    [key, source],
  );
  const reset = React.useCallback(() => source.write(key, '{}'), [key, source]);
  return { widths, set, reset };
}

export const PAGE_SIZES = [20, 50, 100] as const;
export function usePageSizePreference() {
  return usePreference<string>('eora.pref.page-size', '20', (r) => (PAGE_SIZES.map(String).includes(r) ? r : undefined));
}

/** `(max-width: 767px)` etc. False during SSR; components must render a usable desktop/mobile-neutral fallback. */
export function useMediaQuery(query: string): boolean {
  return React.useSyncExternalStore(
    (cb) => {
      const m = window.matchMedia(query);
      m.addEventListener('change', cb);
      return () => m.removeEventListener('change', cb);
    },
    () => window.matchMedia(query).matches,
    () => false,
  );
}
