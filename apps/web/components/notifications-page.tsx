'use client';

import { useText } from '@eora/ui';
import { EnterprisePage, NotificationCenter } from '@eora/features/patterns';
import { commonText } from '@/components/text';

export function NotificationsScreen() {
  const tx = useText(commonText);
  return (
    <EnterprisePage title={tx.notifications} description={tx.notificationsNote}>
      <section aria-label={tx.inbox} className="max-w-[960px] rounded-lg border border-line bg-surface shadow-[var(--shadow-card)]">
        <NotificationCenter variant="page" />
      </section>
    </EnterprisePage>
  );
}
