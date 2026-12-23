import { dictionary } from '@eora/ui';
import { en } from './en';
import { id } from './id';

/** Texts of the stock screens (A14): stock overview, transfer and reversals. */
export const inventoryText = dictionary(en, id);
export type InventoryTexts = (typeof inventoryText)['en'];
