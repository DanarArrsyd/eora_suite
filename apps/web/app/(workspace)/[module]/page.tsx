import type { Metadata } from 'next';
import { notFound } from 'next/navigation';
import { NAV_MODULES, NAV_SECTIONS } from '@eora/features/navigation';
import { ModuleOverview } from '@/components/module-overview';

type Params = { module: string };

/** The menu sections and the modules in the addresses; Master Data and Administration are both (D-171). */
const OVERVIEWS = new Map([...NAV_MODULES, ...NAV_SECTIONS].map((m) => [m.id, m.label]));

export const dynamicParams = false;
export function generateStaticParams(): Params[] {
  return [...OVERVIEWS.keys()].map((module) => ({ module }));
}

export async function generateMetadata({ params }: { params: Promise<Params> }): Promise<Metadata> {
  const { module } = await params;
  return { title: OVERVIEWS.get(module) ?? 'Not found' };
}

/** Module overview: the module's menus the user can open (D-126). */
export default async function ModulePage({ params }: { params: Promise<Params> }) {
  const { module: moduleId } = await params;
  if (!OVERVIEWS.has(moduleId)) notFound();
  return <ModuleOverview moduleId={moduleId} />;
}
