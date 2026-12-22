'use client';

import { Button, ErrorState, useText } from '@eora/ui';
import { commonText } from '@/components/text';

export default function WorkspaceError({ error, reset }: { error: Error & { digest?: string }; reset: () => void }) {
  const tx = useText(commonText);
  return (
    <ErrorState
      title={tx.notDisplayed}
      description={tx.renderFailed(error.digest ?? 'n/a')}
      action={
        <Button variant="primary" onClick={reset}>
          {tx.tryAgain}
        </Button>
      }
    />
  );
}
