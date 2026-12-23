import { dictionary } from '@eora/ui';
import { en } from './en';
import { id } from './id';

/** Texts of the FG warehouse screen (A14): FG receipt. */
export const warehouseText = dictionary(en, id);
export type WarehouseTexts = (typeof warehouseText)['en'];
