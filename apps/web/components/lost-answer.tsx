'use client';

import { Button, InlineAlert, useText } from '@eora/ui';
import { commonText } from '@/components/text';

/** The answer of a posting never came: it may have been posted. Trying again sends the same request (`useAttempt`). */
export function LostAnswer({ busy, onRetry, className }: { busy: boolean; onRetry: () => void; className?: string }) {
  const tx = useText(commonText);
  return (
    <InlineAlert
      tone="warning"
      title={tx.lostAnswer}
      className={className}
      action={
        <Button size="sm" disabled={busy} onClick={onRetry}>
          {tx.lostAnswerRetry}
        </Button>
      }
    >
      {tx.lostAnswerNote}
    </InlineAlert>
  );
}
