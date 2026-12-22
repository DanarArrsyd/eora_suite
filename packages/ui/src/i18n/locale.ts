'use client';

import * as React from 'react';
import type { Dictionary, Locale, SameKeys } from './dictionary';

/**
 * The language in use. Signed in, the account decides (`GET /auth/me`, D-170) and `setLocale` is called with its answer;
 * before that the device does: the language used on it last, else the language of the browser. Pages are pre-rendered in
 * English and take the device's language over right after loading.
 */
const KEY = 'eora.locale';
const listeners = new Set<() => void>();
let current: Locale | undefined;

const isLocale = (value: unknown): value is Locale => value === 'en' || value === 'id';

function deviceLocale(): Locale {
  try {
    const last = window.localStorage.getItem(KEY);
    if (isLocale(last)) return last;
  } catch {
    // storage blocked: the browser's language decides
  }
  return /^(id|in)\b/i.test(window.navigator.language) ? 'id' : 'en';
}

/** The language in use now. For event handlers and other code outside a render; components use `useLocale`. */
export function getLocale(): Locale {
  if (typeof window === 'undefined') return 'en';
  return (current ??= deviceLocale());
}

export function setLocale(next: Locale): void {
  const changed = getLocale() !== next;
  current = next;
  try {
    window.localStorage.setItem(KEY, next);
  } catch {
    // storage blocked: the choice lasts until the page is loaded anew
  }
  if (changed) listeners.forEach((l) => l());
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => void listeners.delete(listener);
}

export function useLocale(): Locale {
  return React.useSyncExternalStore(subscribe, getLocale, () => 'en');
}

/** The texts of an area in the language in use. */
export function useText<T>(dict: Dictionary<T>): SameKeys<T> {
  return dict[useLocale()];
}

/** As `useText`, outside a render: a message made in an event handler. */
export function text<T>(dict: Dictionary<T>): SameKeys<T> {
  return dict[getLocale()];
}

/** Tells the browser and screen readers the language of the page. Rendered once, in the root layout. */
export function DocumentLanguage() {
  const locale = useLocale();
  React.useEffect(() => {
    document.documentElement.lang = locale;
  }, [locale]);
  return null;
}
