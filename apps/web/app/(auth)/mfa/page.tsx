import { Suspense } from 'react';
import type { Metadata } from 'next';
import { TwoStepSignIn } from '@/modules/auth/two-step';

export const metadata: Metadata = { title: 'Two-step sign-in' };

export default function Page() {
  return (
    <Suspense>
      <TwoStepSignIn />
    </Suspense>
  );
}
