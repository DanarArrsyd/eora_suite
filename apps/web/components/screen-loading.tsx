'use client';

import { localizedModules, matchRoute } from '@eora/features/navigation';
import { LoadingState, useLocale, useText } from '@eora/ui';
import { commonText } from '@/components/text';

/** What stands in for a screen while it loads: names it as the menu does, in the language in use. */
export function ScreenLoading({ module, item }: { module?: string; item?: string }) {
  const tx = useText(commonText);
  const locale = useLocale();
  const match = module && item ? matchRoute(localizedModules(locale), `/${module}/${item}`) : undefined;
  return <LoadingState title={match?.item ? tx.loadingScreen(match.item.label) : tx.loadingPage} />;
}
