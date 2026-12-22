'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { paths } from '@eora/api-client';
import { setLocale, type Locale } from '@eora/ui';
import { api, ApiError, call } from './api';

export type Me = paths['/auth/me']['get']['responses'][200]['content']['application/json'];

export const ME_KEY = ['auth', 'me'] as const;

/**
 * The account's language (its own choice, else the default of the open workspace; D-170) is in use from here on, set before
 * anything renders with the answer. Without either, before a workspace is open, the device's language stays.
 */
function withLanguage(me: Me): Me {
  if (me.user.locale) setLocale(me.user.locale);
  return me;
}

/** The signed-in user, tenants, active tenant/plant and permission hints; `null` when not signed in (401). */
export function useMe() {
  return useQuery({
    queryKey: ME_KEY,
    queryFn: async ({ signal }): Promise<Me | null> => {
      try {
        return withLanguage(await call(() => api.GET('/auth/me', { signal })));
      } catch (e) {
        if (e instanceof ApiError && e.status === 401) return null;
        throw e;
      }
    },
    staleTime: 30_000,
    retry: (count, e) => !(e instanceof ApiError) && count < 2,
  });
}

/** On sign-out the service worker keeps nothing but the offline page (D-153); without one there is nothing to empty. */
function emptyDeviceCache() {
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return;
  void navigator.serviceWorker
    .getRegistration()
    .then((r) => r?.active?.postMessage({ type: 'signed-out' }))
    .catch(() => undefined);
}

/** Mutations that change the session: every one replaces the cached `me` and drops tenant-scoped data. */
export function useSessionActions() {
  const client = useQueryClient();
  const replace = (me: Me | null) => {
    client.removeQueries({ predicate: (q) => q.queryKey[0] !== ME_KEY[0] });
    client.setQueryData(ME_KEY, me && withLanguage(me));
  };

  const login = useMutation({
    mutationFn: (body: { email: string; password: string }) => call(() => api.POST('/auth/login', { body })),
    // 202: the password was right and a code is still needed; nobody is signed in yet
    onSuccess: (result) => ('user' in result ? replace(result) : undefined),
  });
  /** The second step of a sign-in, or a fresh code during a session: the tenant's data stays (only `me` is renewed). */
  const verifyCode = useMutation({
    mutationFn: (code: string) => call(() => api.POST('/auth/mfa/verify', { body: { code } })),
    onSuccess: (me) => client.setQueryData(ME_KEY, withLanguage(me)),
  });
  const selectTenant = useMutation({
    mutationFn: (tenantId: string) => call(() => api.POST('/auth/tenant', { body: { tenantId } })),
    onSuccess: replace,
  });
  const selectPlant = useMutation({
    mutationFn: (plantId: string) => call(() => api.POST('/auth/plant', { body: { plantId } })),
    onSuccess: replace,
  });
  /** The user's own language, stored with the account: the tenant's data stays (only `me` is renewed). */
  const selectLocale = useMutation({
    mutationFn: (locale: Locale) => call(() => api.POST('/auth/locale', { body: { locale } })),
    // an answer read before the change must not put the old language back
    onMutate: () => client.cancelQueries({ queryKey: ME_KEY }),
    onSuccess: (me) => client.setQueryData(ME_KEY, withLanguage(me)),
  });
  const logout = useMutation({
    mutationFn: () => call(() => api.POST('/auth/logout')),
    onSettled: () => {
      client.clear();
      client.setQueryData(ME_KEY, null);
      emptyDeviceCache();
    },
  });

  return { login, verifyCode, selectTenant, selectPlant, selectLocale, logout };
}

/**
 * Only paths of this site are followed after sign-in (no open redirect). The address is read the way the browser reads it:
 * tabs and line breaks vanish and `\\` counts as `/`, so `/<tab>/evil.example` would otherwise leave the site.
 */
export function safeNext(next: string | null | undefined, fallback = '/'): string {
  if (!next?.startsWith('/')) return fallback;
  try {
    const url = new URL(next, 'https://eora.invalid');
    return url.origin === 'https://eora.invalid' && !url.pathname.startsWith('//') ? url.pathname + url.search + url.hash : fallback;
  } catch {
    return fallback;
  }
}
