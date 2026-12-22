import type { Option } from '@eora/features/data';
import { dictionary } from '@eora/ui';
import { fieldsEn } from './fields.en';
import { fieldsId } from './fields.id';

export const fieldText = dictionary(fieldsEn, fieldsId);
export type FieldTexts = (typeof fieldText)['en'];

/** The options of a select or filter, from the labels of its codes. */
export const optionsOf = (labels: Readonly<Record<string, string>>): Option[] => Object.entries(labels).map(([value, label]) => ({ value, label }));
/** The label of a code, or the code itself when this build does not know it. */
export const labelOf = (labels: Readonly<Record<string, string>>, code: string): string => labels[code] ?? code;
