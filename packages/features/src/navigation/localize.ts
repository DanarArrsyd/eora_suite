import type { Locale } from '@eora/ui';
import { NAV_MODULES } from './config';
import { NAV_ID } from './labels.id';
import type { NavModule } from './types';

const indonesian = (label: string) => NAV_ID[label] ?? label;

const MODULES: Record<Locale, readonly NavModule[]> = {
  en: NAV_MODULES,
  id: NAV_MODULES.map((m) => ({
    ...m,
    label: indonesian(m.label),
    english: m.label,
    groups: m.groups.map((g) => ({ label: indonesian(g.label), items: g.items.map((i) => ({ ...i, label: indonesian(i.label), english: i.label })) })),
  })),
};

/** The whole navigation with its labels in a language (doc 56 §3.3); ids, routes and permissions are the same objects. */
export function localizedModules(locale: Locale): readonly NavModule[] {
  return MODULES[locale];
}

/** A breadcrumb of a page outside the navigation, in a language. */
export function localizedTrail<T extends { label: string }>(trail: readonly T[], locale: Locale): T[] {
  return locale === 'id' ? trail.map((c) => ({ ...c, label: indonesian(c.label) })) : [...trail];
}
