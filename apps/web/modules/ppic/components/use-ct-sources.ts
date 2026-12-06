'use client';

import * as React from 'react';
import { useSearchParams } from 'next/navigation';
import { createControlTowerSources, SIMULATE_MODES, type SimulateMode } from '../mock/sources';
import { liveSources } from '../live';

/**
 * Control Tower sources: the M5-D8 screens are live (D-146 D-2: overview, weekly demand, delivery risk, WO progress,
 * FG availability); every other screen keeps its typed mock source with the "Mock data" label. Review pages may still
 * simulate the mock adapters' responses with `?simulate=` (doc 22 §2); that never touches a live source.
 */
export function useCtSources() {
  const params = useSearchParams();
  const raw = params.get('simulate') ?? 'none';
  const mode = (SIMULATE_MODES as string[]).includes(raw) ? (raw as SimulateMode) : 'none';
  const sources = React.useMemo(() => ({ ...createControlTowerSources(mode), ...liveSources }), [mode]);
  return { sources, mode };
}
