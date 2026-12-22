'use client';

import Link from 'next/link';
import { buttonVariants, EmptyState, useText } from '@eora/ui';
import { commonText } from '@/components/text';

export default function NotFound() {
  const tx = useText(commonText);
  return (
    <main className="grid min-h-dvh place-items-center bg-workspace p-6">
      <EmptyState
        title={tx.notFound}
        description={tx.notFoundNote}
        action={
          <Link href="/ppic" className={buttonVariants({ variant: 'primary' })}>
            {tx.goToPlanning}
          </Link>
        }
      />
    </main>
  );
}
