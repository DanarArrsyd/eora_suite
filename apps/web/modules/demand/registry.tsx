'use client';

import { ForecastScreen } from './forecasts';
import { KanbanScreen } from './kanban/screen';
import { SalesOrdersScreen } from './sales-orders';

/** Demand → Customer Orders on the live API (doc 33 §1.1). */
export function DemandScreen({ item }: { item: string }) {
  if (item === 'kanban') return <KanbanScreen />;
  if (item === 'sales-orders') return <SalesOrdersScreen base="/demand/sales-orders" />;
  if (item === 'forecast') return <ForecastScreen />;
  return null;
}
