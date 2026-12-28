import { afterEach, describe, expect, it } from 'vitest';
import { setLocale } from '@eora/ui';
import catalogue from '../../../../apps/api/resources/messages/en.json';
import { ApiError, failureMessage } from '../auth/api';
import { MESSAGES_ID, RULES_ID, TERMS_ID } from './id';
import { translate, translateProblem } from './translate';

type Entry = { title?: string; text: string };
/** The API's own catalogue: whatever it can say has to be known here. */
const api: { messages: Record<string, Entry>; terms: Record<string, Record<string, string>> } = catalogue;
const values = (e: Entry) => [...new Set(`${e.title ?? ''} ${e.text}`.match(/\{[^}]+\}/g) ?? [])].sort();

afterEach(() => setLocale('en'));

describe('messages of the API in Indonesian (A14 PR-2)', () => {
  it('knows every message of the API and none that is gone, with the same values', () => {
    expect(Object.keys(MESSAGES_ID).sort()).toEqual(Object.keys(api.messages).sort());
    for (const [key, english] of Object.entries(api.messages)) {
      const indonesian = MESSAGES_ID[key]!;
      expect(values(indonesian), key).toEqual(values(english));
      expect('title' in indonesian, key).toBe('title' in english);
      expect(indonesian.text.trim(), key).not.toBe('');
      expect(`${indonesian.title ?? ''} ${indonesian.text}`, key).not.toMatch(/\bWIP\b|\b(selisih|miss)\b[^.]*\b(hilang|rugi)\b/i);
    }
  });

  it('has the words of every code the API names', () => {
    for (const [domain, terms] of Object.entries(api.terms)) expect(Object.keys(TERMS_ID[domain] ?? {}).sort(), domain).toEqual(Object.keys(terms).sort());
    const used = Object.values(api.messages).flatMap((e) => [...`${e.title ?? ''} ${e.text}`.matchAll(/\{\w+\|(\w+)\}/g)].map((m) => m[1]!));
    expect([...new Set(used)].filter((d) => !TERMS_ID[d])).toEqual([]);
  });

  it('names a request that has no number yet in Indonesian, and keeps a number as it is (UAT V-4)', () => {
    const rejected = (document: string) => translate({ key: 'inbox.rejected', params: { document, kind: 'reversal', person: 'Budi' } }, 'id')?.title;
    expect(rejected('Reversal request')).toBe('Ditolak: Permintaan reversal');
    expect(rejected('REV-P1-2026-0001')).toBe('Ditolak: REV-P1-2026-0001');
  });

  it('puts values and the words of codes into the sentence', () => {
    const message = { key: 'issue.notReleased', params: { workOrder: 'WO-1', status: 'IN_PROGRESS' } };
    expect(translate(message, 'id')).toEqual({
      title: 'Work order belum dirilis',
      text: 'Bahan hanya dikeluarkan untuk work order yang sudah dirilis; WO-1 berstatus sedang produksi.',
    });
    expect(translate(message, 'en')).toBeUndefined();
    // a code without its own words, a key of a newer API, and a rule without its limit
    expect(translate({ ...message, params: { workOrder: 'WO-1', status: 'NEW_ONE' } }, 'id')?.text).toContain('berstatus new one');
    expect(translate({ key: 'not.known', params: {} }, 'id')).toBeUndefined();
    expect(translate({ key: 'rule.max', params: {} }, 'id')).toBeUndefined();
    expect(translate({ key: 'rule.max', params: { limit: '60' } }, 'id')).toEqual({ text: 'Paling banyak 60.' });
    expect(Object.values(RULES_ID).every((r) => r.trim())).toBe(true);
  });

  const problem = {
    type: 't',
    title: 'Validation failed',
    status: 422,
    code: 'VALIDATION_FAILED',
    detail: 'One or more fields are invalid.',
    message: { key: 'problem.validation', params: {} },
    errors: { qty: ['Only 5 PCS is there.', 'Something new.'], note: ['The note field is required.'] },
    errorMessages: { qty: [{ key: 'qc.onlyThere', params: { qty: '5', unit: 'PCS' } }, null], note: [{ key: 'rule.required', params: {} }] },
    reference: 'ab12-cd34',
  };

  it('shows a problem and its fields in the language in use, and keeps English where there is no key', () => {
    expect(new ApiError(422, problem).fieldErrors).toEqual({ qty: 'Only 5 PCS is there.', note: 'The note field is required.' });
    setLocale('id');
    const error = new ApiError(422, problem);
    expect(error.problem?.errors).toEqual({ qty: ['Di sana hanya ada 5 PCS.', 'Something new.'], note: ['Wajib diisi.'] });
    expect(error.message).toBe('Isian belum benar');
    expect(failureMessage(error)).toBe('Ada isian yang belum benar. Referensi ab12-cd34.');
    // a screen that rewords the problem keeps its words
    expect(new ApiError(409, { ...error.problem!, detail: 'Kata layar ini.', errors: undefined }).problem?.detail).toBe('Kata layar ini.');
  });

  it('knows a problem without words by its code, never replaces words it has no key for', () => {
    const bare = { type: 't', title: 'Forbidden', status: 403, code: 'FORBIDDEN' };
    expect(translateProblem(bare, 'id').title).toBe('Role Anda tidak mengizinkan ini.');
    expect(translateProblem({ ...bare, detail: 'Your own access can be changed only by another administrator.' }, 'id').title).toBe('Forbidden');
  });
});
