import { dictionary } from '@eora/ui';
import { en } from './en';
import { id } from './id';

/** Texts of the planning screens (A14): work orders, their reconciliation, and MRP results. */
export const planningText = dictionary(en, id);
export type PlanningTexts = (typeof planningText)['en'];
