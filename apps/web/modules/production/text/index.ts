import { dictionary } from '@eora/ui';
import { en } from './en';
import { id } from './id';

/** Texts of the production screens (A14): runs and postings, rework orders, unplanned output. */
export const productionText = dictionary(en, id);
export type ProductionTexts = (typeof productionText)['en'];
