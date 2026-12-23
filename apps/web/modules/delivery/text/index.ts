import { dictionary } from '@eora/ui';
import { en } from './en';
import { id } from './id';

/** Texts of the delivery screens (A14): allocation and pick, shipments, customer returns and findings. */
export const deliveryText = dictionary(en, id);
export type DeliveryTexts = (typeof deliveryText)['en'];
