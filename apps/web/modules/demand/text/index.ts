import { dictionary } from '@eora/ui';
import { en } from './en';
import { id } from './id';

/** Texts of the demand screens (A14): sales orders and their revisions, forecast. */
export const demandText = dictionary(en, id);
export type DemandTexts = (typeof demandText)['en'];
