'use client';

import * as React from 'react';
import { Button, InlineAlert, useText } from '@eora/ui';
import { commonText } from '@/components/text';

/** The answer of a posting never came: it may have been saved. Trying again sends the same request (`useAttempt`). */
export function LostAnswer({ busy, detail, onRetry, className }: { busy: boolean; detail?: string | null; onRetry: () => void; className?: string }) {
  const tx = useText(commonText);
  const box = React.useRef<HTMLSpanElement>(null);
  // the form is frozen, so the button that was pressed cannot take the focus back: continue here instead of at the page top
  React.useEffect(() => {
    if (busy) return;
    const timer = setTimeout(() => {
      const at = document.activeElement;
      if (!at || at === document.body) box.current?.querySelector('button')?.focus();
    }, 150);
    return () => clearTimeout(timer);
  }, [busy]);
  return (
    <InlineAlert
      tone="warning"
      title={tx.lostAnswer}
      className={className}
      action={
        <span ref={box}>
          <Button size="sm" aria-disabled={busy} onClick={() => (busy ? undefined : onRetry())}>
            {tx.lostAnswerRetry}
          </Button>
        </span>
      }
    >
      {detail ? `${detail} ` : ''}
      {tx.lostAnswerNote}
    </InlineAlert>
  );
}
