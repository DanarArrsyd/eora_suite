'use client';

import { MasterScreen } from '@/modules/master/master-screen';
import { UnplannedOutputScreen } from './unplanned-output';
import { ReworkOrdersScreen } from './rework-orders';
import { PRODUCTION_POSTINGS, ProductionRunsScreen } from './runs';
import { SpkLineScreen } from './spk';

/** Production → Execution and Output on the live API (doc 33 §1.4): runs and production postings. */
export function ProductionScreen({ item }: { item: string }) {
  if (item === 'spk-line') return <SpkLineScreen mode="production" />;
  if (item === 'runs') return <ProductionRunsScreen />;
  if (item === 'postings') return <MasterScreen config={PRODUCTION_POSTINGS} />;
  if (item === 'rework-orders') return <ReworkOrdersScreen />;
  if (item === 'unplanned-output') return <UnplannedOutputScreen />;
  return null;
}
