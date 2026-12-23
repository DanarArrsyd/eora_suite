import { dictionary } from '@eora/ui';
import { en } from './en';
import { id } from './id';

/** Texts of the quality screens (A14): the QC queue, dispositions, FG back to repair, and the parts shared with repair. */
export const qualityText = dictionary(en, id);
export type QualityTexts = (typeof qualityText)['en'];
