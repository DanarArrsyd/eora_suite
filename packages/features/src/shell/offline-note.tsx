'use client';

import { useText } from '@eora/ui';
import * as React from 'react';
import { WifiOff } from 'lucide-react';
import { shellText } from './text';

function subscribe(onChange: () => void) {
  window.addEventListener('online', onChange);
  window.addEventListener('offline', onChange);
  return () => {
    window.removeEventListener('online', onChange);
    window.removeEventListener('offline', onChange);
  };
}

/**
 * Says that the device has no connection (M7 A11, D-153). Menus opened before still open without one, with the figures
 * loaded last, so the page has to say so itself; loading a page anew shows the offline page instead.
 */
export function OfflineNote() {
  const tx = useText(shellText);
  const offline = React.useSyncExternalStore(
    subscribe,
    () => !navigator.onLine,
    () => false,
  );
  return (
    <div role="status">
      {offline ? (
        <p className="m-0 flex items-center gap-2 border-b border-line bg-stat-warn-bg px-4 py-1.5 text-[13px] text-stat-warn-fg">
          <WifiOff aria-hidden="true" className="size-4 shrink-0" />
          {tx.offline}
        </p>
      ) : null}
    </div>
  );
}
