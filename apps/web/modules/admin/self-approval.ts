'use client';

import { useQuery } from '@tanstack/react-query';
import { api, call } from '@eora/features/auth';

/*
 * A19 (doc 55, D-167): single-operator mode as the screens see it. The server decides every approval; this only tells a
 * screen when to offer the Supervisor "Submit and approve" (S-3).
 */

export type SingleOperatorMode = {
  enabled: boolean;
  changedAt: string | null;
  changedBy: string | null;
  reason: string | null;
  /** The signed-in user is a Supervisor of the whole company: they switch it and, while it is on, approve their own work. */
  canChange: boolean;
  /** Active members other than the user holding Supervisor or Company Super Admin (S-7). */
  otherCheckers: number;
};

export const SINGLE_OPERATOR_KEY = ['single-operator-mode'];

export function useSingleOperatorMode() {
  return useQuery({
    queryKey: SINGLE_OPERATOR_KEY,
    queryFn: async () => ((await call(() => api.GET('/core/single-operator-mode'))) as { data: SingleOperatorMode }).data,
    staleTime: 60_000,
    retry: false,
  });
}

/** True while the signed-in Supervisor may approve their own work: offers "Submit and approve" (S-3). */
export function useSelfApproval(): boolean {
  const mode = useSingleOperatorMode();
  return !!mode.data?.enabled && !!mode.data?.canChange;
}
