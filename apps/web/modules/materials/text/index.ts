import { dictionary } from '@eora/ui';
import { en } from './en';
import { id } from './id';

/** Texts of the materials screens (A14): receiving, release, lots, issue, return, inbound schedule. */
export const materialsText = dictionary(en, id);
export type MaterialsTexts = (typeof materialsText)['en'];
