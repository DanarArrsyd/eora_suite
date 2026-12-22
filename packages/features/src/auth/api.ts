import { getLocale, text } from '@eora/ui';
import { createApiClient, isProblemDetails, type ProblemDetails } from '@eora/api-client';
import { translateProblem } from '../messages/translate';
import { authText } from './text';

/**
 * Same-origin API client for the browser (ADR-0006): session cookie + Sanctum CSRF. Every state-changing request carries
 * `X-XSRF-TOKEN` from the `XSRF-TOKEN` cookie; the cookie is fetched once from `/sanctum/csrf-cookie` when missing.
 * No token is ever stored in JavaScript state or storage.
 */
export const api = createApiClient();

const SAFE = new Set(['GET', 'HEAD', 'OPTIONS']);

function readXsrf(): string | undefined {
  if (typeof document === 'undefined') return undefined;
  const raw = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));
  return raw ? decodeURIComponent(raw.slice('XSRF-TOKEN='.length)) : undefined;
}

export async function ensureCsrfCookie(force = false): Promise<void> {
  if (!force && readXsrf()) return;
  await fetch('/sanctum/csrf-cookie', { credentials: 'include', headers: { Accept: 'application/json' } });
}

api.use({
  async onRequest({ request }) {
    if (SAFE.has(request.method)) return request;
    await ensureCsrfCookie();
    const token = readXsrf();
    if (token) request.headers.set('X-XSRF-TOKEN', token);
    return request;
  },
});

/** An /api failure with its problem+json body (doc 24 §5) when the server sent one. */
export class ApiError extends Error {
  /** The problem in the language in use when it happened (A14); the English one where the API sent no key. */
  public readonly problem: ProblemDetails | null;

  constructor(
    public readonly status: number,
    problem: ProblemDetails | null,
  ) {
    const told = problem && translateProblem(problem, getLocale());
    super(told?.title ?? text(authText).requestFailedStatus(status));
    this.problem = told;
    this.name = 'ApiError';
  }

  get code(): string | undefined {
    return this.problem?.code;
  }

  /** Field errors of a 422 VALIDATION_FAILED, first message per field. */
  get fieldErrors(): Record<string, string> {
    return Object.fromEntries(Object.entries(this.problem?.errors ?? {}).map(([k, v]) => [k, v[0] ?? text(authText).invalidValue]));
  }
}

type Result<T> = { data?: T; error?: unknown; response: Response };

let askForCode: (() => Promise<boolean>) | null = null;

/** The dialog that asks for a fresh code (StepUpPrompt); resolves true once one was accepted. */
export function setCodePrompt(prompt: (() => Promise<boolean>) | null): void {
  askForCode = prompt;
}

/**
 * Unwraps an openapi-fetch result: the data, or an ApiError. A 419 retries once with a fresh CSRF cookie; a
 * 403 STEP_UP_REQUIRED asks for a code and then sends the same request again (the server did nothing the first time).
 */
export async function call<T>(request: () => Promise<Result<T>>): Promise<T> {
  let result = await request();
  if (result.response.status === 419) {
    await ensureCsrfCookie(true);
    result = await request();
  }
  if (result.response.status === 403 && isProblemDetails(result.error) && result.error.code === 'STEP_UP_REQUIRED' && askForCode && (await askForCode())) {
    result = await request();
  }
  if (result.response.ok) return result.data as T;
  throw new ApiError(result.response.status, isProblemDetails(result.error) ? result.error : null);
}

/** Message safe to show for an unexpected failure, with the support reference when present. */
export function failureMessage(error: unknown, fallback = text(authText).requestFailed): string {
  if (error instanceof ApiError) {
    const base = error.problem?.detail ?? error.problem?.title ?? fallback;
    return error.problem?.reference ? `${base} ${text(authText).reference(error.problem.reference)}` : base;
  }
  return `${fallback} ${text(authText).checkConnection}`;
}
