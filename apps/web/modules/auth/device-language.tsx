'use client';

import { useQueryClient } from '@tanstack/react-query';
import { authText, ME_KEY, useSessionActions } from '@eora/features/auth';
import { cn, setLocale, useLocale, useText, type Locale } from '@eora/ui';

const NAMES: Record<Locale, string> = { en: 'English', id: 'Indonesia' };

/**
 * The language of the sign-in pages, kept on this device until somebody signs in (doc 56 T-5). The workspace picker and the
 * two-step page share this frame with a signed-in user: there the choice is stored with the account, as in the account menu.
 */
export function DeviceLanguage({ className }: { className?: string }) {
  const tx = useText(authText);
  const locale = useLocale();
  const client = useQueryClient();
  const { selectLocale } = useSessionActions();
  const choose = (next: Locale) => (client.getQueryData(ME_KEY) ? selectLocale.mutate(next) : setLocale(next));
  return (
    <div role="group" aria-label={tx.language} className={cn('flex items-center gap-1 text-[13px] font-medium', className)}>
      {(Object.keys(NAMES) as Locale[]).map((l) => (
        <button
          key={l}
          type="button"
          lang={l}
          aria-pressed={locale === l}
          disabled={selectLocale.isPending}
          onClick={() => choose(l)}
          className="min-h-9 rounded-md px-2 underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-ring aria-pressed:font-semibold aria-pressed:underline max-lg:min-h-11"
        >
          {NAMES[l]}
        </button>
      ))}
    </div>
  );
}
