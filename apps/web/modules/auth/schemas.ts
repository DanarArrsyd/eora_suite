import { z } from 'zod';
import type { SameKeys } from '@eora/ui';
import type { en } from './text/en';

/** Mirrors the server rules (D-B1-07): 12–1024 characters; the server also refuses breached passwords. */
export const newPasswordSchema = (tx: SameKeys<typeof en>) =>
  z
    .object({
      password: z.string().min(12, tx.atLeast12).max(1024, tx.atMost1024),
      password_confirmation: z.string().min(1, tx.repeatThePassword),
    })
    .refine((v) => v.password === v.password_confirmation, { path: ['password_confirmation'], message: tx.noMatch });

export type NewPassword = z.output<ReturnType<typeof newPasswordSchema>>;
