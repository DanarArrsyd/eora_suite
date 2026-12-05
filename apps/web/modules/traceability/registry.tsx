'use client';

import { LotTraceScreen } from './lot-trace';
import { ReconCasesScreen } from './recon-cases';

/** Traceability → Lot Trace (doc 33 §1.9, D-118) and Reconciliation Cases (M5 step 9b, D-145) on the live API. */
export function TraceabilityScreen({ item }: { item: string }) {
  if (item === 'backward-trace') return <LotTraceScreen direction="backward" />;
  if (item === 'forward-trace') return <LotTraceScreen direction="forward" />;
  if (item === 'reconciliation-cases') return <ReconCasesScreen />;
  return null;
}
