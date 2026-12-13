'use client';

import * as React from 'react';

/**
 * Registers the service worker of this build (M7 A11, D-153). Only a production build has one: a development server on
 * the same address would otherwise be answered with an older build's files, so there any left-over one is removed.
 */
export function ServiceWorker() {
  React.useEffect(() => {
    if (!('serviceWorker' in navigator)) return;
    if (process.env.NODE_ENV !== 'production') {
      void navigator.serviceWorker.getRegistrations().then((all) => all.forEach((r) => void r.unregister()));
      void caches.keys().then((names) => names.filter((n) => n.startsWith('eora-')).forEach((n) => void caches.delete(n)));
      return;
    }
    // EORA works without it: a browser that refuses it only loses the installation and the offline page
    navigator.serviceWorker.register(`/sw.js?v=${process.env.NEXT_PUBLIC_EORA_BUILD}`).catch(() => undefined);
  }, []);
  return null;
}
