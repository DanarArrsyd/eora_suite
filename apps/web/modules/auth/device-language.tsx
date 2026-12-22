'use client';

import { authText } from '@eora/features/auth';
import { cn, setLocale, useLocale, useText, type Locale } from '@eora/ui';

const NAMES: Record<Locale, string> = { en: 'English', id: 'Indonesia' };

/**
 * The language of the pages before sign-in, kept on this device (doc 56 T-5). After sign-in the account's own language, or
 * the default of its workspace, takes over; it is changed in the account menu.
 */
export function DeviceLanguage({ className }: { className?: string }) {
  const tx = useText(authText);
  const locale = useLocale();
  return (
    <div role="group" aria-label={tx.language} className={cn('flex items-center gap-1 text-[13px] font-medium', className)}>
      {(Object.keys(NAMES) as Locale[]).map((l) => (
        <button
          key={l}
          type="button"
          lang={l}
          aria-pressed={locale === l}
          onClick={() => setLocale(l)}
          className="min-h-9 rounded-md px-2 underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-ring aria-pressed:font-semibold aria-pressed:underline max-lg:min-h-11"
        >
          {NAMES[l]}
        </button>
      ))}
    </div>
  );
}
