'use client';

import { TextScreen } from '@/modules/master/master-screen';
import { UnplannedOutputScreen } from './unplanned-output';
import { CountDifferencesScreen } from './count-differences';
import { ProductionFloorScreen } from './floor/screen';
import { ReworkOrdersScreen } from './rework-orders';
import { productionPostings, ProductionRunsScreen } from './runs';
import { productionText } from './text';
import { SpkLineScreen } from './spk';

/** Production → Execution and Output on the live API (doc 33 §1.4): runs and production postings. */
export function ProductionScreen({ item }: { item: string }) {
  if (item === 'floor') return <ProductionFloorScreen />;
  if (item === 'spk-line') return <SpkLineScreen mode="production" />;
  if (item === 'runs') return <ProductionRunsScreen />;
  if (item === 'postings') return <TextScreen texts={productionText} config={productionPostings} />;
  if (item === 'rework-orders') return <ReworkOrdersScreen />;
  if (item === 'unplanned-output') return <UnplannedOutputScreen />;
  if (item === 'count-differences') return <CountDifferencesScreen />;
  return null;
}
