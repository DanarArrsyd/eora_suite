'use client';

import { MasterScreen, TextScreen } from '@/modules/master/master-screen';
import { AdjustmentsScreen } from './adjustments';
import { materialAtProduction } from '@/modules/materials/flow';
import { materialsText } from '@/modules/materials/text';
import { MOVEMENT_LEDGER } from './ledger';
import { OpeningBalancesScreen } from './opening-balances';
import { PartStockScreen } from './part-stock';
import { PeriodsScreen } from './periods';
import { stockOverview } from './resources';
import { ReversalsScreen } from './reversals';
import { inventoryText } from './text';

/** Inventory → Stock and Control (doc 32 §1.4, §1.6): stock on hand from the ledger, transfers, adjustments, reversals, period close, movement ledger. */
export function InventoryScreen({ item }: { item: string }) {
  if (item === 'part-stock') return <PartStockScreen />;
  if (item === 'stock-overview') return <TextScreen texts={inventoryText} config={stockOverview} />;
  if (item === 'material-at-production') return <TextScreen texts={materialsText} config={materialAtProduction} />;
  if (item === 'adjustments') return <AdjustmentsScreen />;
  if (item === 'opening-balances') return <OpeningBalancesScreen />;
  if (item === 'reversals') return <ReversalsScreen />;
  if (item === 'period-close') return <PeriodsScreen />;
  if (item === 'movements') return <MasterScreen config={MOVEMENT_LEDGER} />;
  return null;
}
