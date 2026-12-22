'use client';

import * as React from 'react';
import { EoraMark, useText } from '@eora/ui';
import { DeviceLanguage } from './device-language';
import { signInText } from './text';

/** The frame around the sign-in pages: brand panel on wide screens, navy header on phones, one column of task content. */
export function AuthFrame({ children }: { children: React.ReactNode }) {
  const tx = useText(signInText);
  return (
    <div className="grid min-h-dvh bg-workspace lg:grid-cols-[minmax(360px,38%)_minmax(0,1fr)]">
      <aside className="hidden flex-col justify-between bg-sidebar px-12 py-10 text-on-accent lg:flex">
        <p className="m-0 flex items-center gap-2.5 text-[15px] font-semibold tracking-tight">
          <EoraMark tone="inverse" className="size-8" />
          EORA Suite
        </p>
        <div>
          <p className="m-0 text-[44px] leading-[1.1] font-semibold tracking-tight" aria-label={tx.tagline}>
            <span className="block">{tx.plan}</span>
            <span className="block">{tx.produce}</span>
            <span className="block">{tx.trace}</span>
            <span className="block">{tx.deliver}</span>
          </p>
          <p className="mt-6 mb-0 max-w-[34ch] text-[15px] leading-6 text-sidebar-ink">{tx.about}</p>
        </div>
        <p className="m-0 max-w-[40ch] text-[13px] leading-5 text-sidebar-ink">{tx.accessNote}</p>
      </aside>
      <div className="relative flex min-w-0 flex-col">
        <header className="flex h-14 items-center gap-2 bg-sidebar px-4 text-[15px] font-semibold text-on-accent lg:hidden">
          <EoraMark tone="inverse" className="size-7" />
          EORA Suite
          <DeviceLanguage className="ml-auto text-on-accent" />
        </header>
        <header className="absolute top-4 right-6 max-lg:hidden">
          <DeviceLanguage className="text-ink-2" />
        </header>
        <main id="main" className="flex flex-1 justify-center px-4 py-10 sm:items-center sm:py-16">
          <div className="w-full max-w-[400px]">{children}</div>
        </main>
      </div>
    </div>
  );
}
