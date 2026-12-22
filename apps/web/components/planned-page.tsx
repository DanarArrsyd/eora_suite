'use client';

import Link from 'next/link';
import { Construction } from 'lucide-react';
import { Badge, buttonVariants, Card, EmptyState, useLocale, useText } from '@eora/ui';
import { PageHeader } from '@eora/features/shell';
import { localizedModules, matchRoute, moduleHref } from '@eora/features/navigation';
import { commonText } from '@/components/text';

/** Honest placeholder for routes that exist in navigation but are not built yet (no dead navigation, no fake data). */
export function PlannedPage({ moduleId, itemId }: { moduleId: string; itemId: string }) {
  const tx = useText(commonText);
  const { module, item, group } = matchRoute(localizedModules(useLocale()), `/${moduleId}/${itemId}`) ?? {};
  if (!module || !item) return null;
  return (
    <div className="mx-auto max-w-[1680px] p-6 max-md:p-4">
      <PageHeader
        title={
          <>
            {item.label}
            <Badge tone="neutral">{tx.release(item.release)}</Badge>
          </>
        }
        description={`${module.label} › ${group}`}
      />
      <Card>
        <EmptyState
          icon={<Construction />}
          title={tx.notBuilt}
          description={tx.notBuiltNote(item.label)}
          action={
            <Link href={moduleHref(module.id)} className={buttonVariants({ variant: 'secondary' })}>
              {tx.backTo(module.label)}
            </Link>
          }
        />
      </Card>
    </div>
  );
}
