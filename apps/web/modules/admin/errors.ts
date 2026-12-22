import { ApiError, failureMessage } from '@eora/features/auth';
import { text } from '@eora/ui';
import { commonText } from '@/components/text';
import type { SubmitResult } from '@eora/features/patterns';

/** Problem codes of the access endpoints (doc 24 §5) in words that say what to do next. Nothing names a permission. */
const MESSAGES = {
  FORBIDDEN: 'forbidden',
  SCOPE_FORBIDDEN: 'scopeForbidden',
  RATE_LIMITED: 'rateLimited',
  RETRYABLE_CONFLICT: 'retryableConflict',
} as const satisfies Record<string, keyof (typeof commonText)['en']>;

/** One sentence for a failed access action; the server detail wins when it explains the case (SoD, state changes). */
export function actionMessage(error: unknown, fallback: string): string {
  if (error instanceof ApiError) {
    const code = error.code ?? '';
    if (code in MESSAGES) {
      const tx = text(commonText);
      const message = tx[MESSAGES[code as keyof typeof MESSAGES]];
      return error.problem?.reference ? `${message} ${tx.reference(error.problem.reference)}` : message;
    }
  }
  return failureMessage(error, fallback);
}

/** EoraForm result for a failed submit: field errors of a 422 go back onto their fields. */
export function formFailure(error: unknown, fallback: string): SubmitResult {
  if (error instanceof ApiError && error.status === 422) {
    return { ok: false, message: text(commonText).checkFields, fieldErrors: error.fieldErrors };
  }
  return { ok: false, message: actionMessage(error, fallback) };
}
