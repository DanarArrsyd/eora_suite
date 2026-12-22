import { StepUpPrompt } from '@eora/features/auth';
import { EoraQueryProvider } from '@eora/features/data';
import { AuthFrame } from '@/modules/auth/auth-frame';

/**
 * Sign-in surfaces (doc 28 §1): outside the workspace shell. Navy brand panel on wide screens continues into the primary
 * sidebar after sign-in; phones get a navy header instead. One column of task content, left aligned.
 */
export default function AuthLayout({ children }: { children: React.ReactNode }) {
  return (
    <EoraQueryProvider>
      <AuthFrame>{children}</AuthFrame>
      <StepUpPrompt />
    </EoraQueryProvider>
  );
}
