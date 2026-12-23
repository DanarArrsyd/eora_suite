'use client';

import { AllocationPickScreen } from './allocation-pick';
import { CustomerFindingsScreen } from './customer-findings';
import { CustomerReturnsScreen } from './customer-returns';
import { ShipScreen } from './ship/screen';
import { ShipmentsScreen } from './shipments';

/** Delivery → Shipping on the live API (doc 33 §1.7): allocation and pick, shipments, customer returns (A10). */
export function DeliveryScreen({ item }: { item: string }) {
  if (item === 'ship') return <ShipScreen />;
  if (item === 'allocation-pick') return <AllocationPickScreen />;
  if (item === 'shipments') return <ShipmentsScreen />;
  if (item === 'customer-returns') return <CustomerReturnsScreen />;
  if (item === 'customer-findings') return <CustomerFindingsScreen />;
  return null;
}
