import * as React from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ShellSessionProvider, type ShellIdentity } from '../shell/session';
import { FeedbackProvider } from '../patterns/feedback';

/** Test wrapper: fresh QueryClient (no retries), prototype session (or a signed-in identity) and feedback provider. */
export function Providers({ children, identity }: { children: React.ReactNode; identity?: ShellIdentity }) {
  const [client] = React.useState(() => new QueryClient({ defaultOptions: { queries: { retry: false } } }));
  return (
    <QueryClientProvider client={client}>
      <ShellSessionProvider identity={identity}>
        <FeedbackProvider>{children}</FeedbackProvider>
      </ShellSessionProvider>
    </QueryClientProvider>
  );
}
