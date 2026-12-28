import type { ProblemDetails, ToldMessage } from '@eora/api-client';
import type { Locale } from '@eora/ui';
import { DOCUMENTS_ID, MESSAGES_ID, PROBLEMS_ID, RULES_ID, TERMS_ID } from './id';

/** A message of the API in one language: a problem or a notification has a title too. */
export type MessageEntry = { title?: string; text: string };

function fill(sentence: string, params: Readonly<Record<string, string>>): string {
  return sentence.replace(/\{(\w+)(?:\|(\w+))?\}/g, (_, name: string, terms: string | undefined) => {
    const value = params[name] ?? '';
    if (terms) return TERMS_ID[terms]?.[value] ?? value.toLowerCase().replace(/_/g, ' ');
    return name === 'document' ? (DOCUMENTS_ID[value] ?? value) : value;
  });
}

/**
 * The message in Indonesian, or undefined when there is nothing to translate: English is in use, the message has no key, or
 * this build does not know the key yet. The caller then shows the English text the API sent.
 */
export function translate(message: ToldMessage | null | undefined, locale: Locale): MessageEntry | undefined {
  if (locale !== 'id' || !message) return undefined;
  const entry = MESSAGES_ID[message.key];
  if (entry) return { ...(entry.title === undefined ? {} : { title: fill(entry.title, message.params) }), text: fill(entry.text, message.params) };
  const rule = message.key.startsWith('rule.') ? RULES_ID[message.key.slice('rule.'.length)] : undefined;
  // a rule whose limit the API did not send says no number
  return rule && !(rule.includes('{limit}') && !message.params.limit) ? { text: fill(rule, message.params) } : undefined;
}

/**
 * A problem with its texts in the language in use; the code, the reference and whatever has no translation stay. The keys are
 * used up: a screen that rewords the problem and wraps it again keeps its own words.
 */
export function translateProblem(problem: ProblemDetails, locale: Locale): ProblemDetails {
  if (locale !== 'id') return problem;
  const { message, errorMessages, ...rest } = problem;
  const told = translate(message, locale);
  // without a key only a problem nobody worded is known by its code; a worded one stays as the API said it
  const byCode = !message && !problem.detail ? PROBLEMS_ID[problem.code] : undefined;
  return {
    ...rest,
    ...(told ? { title: told.title ?? problem.title, detail: told.text } : byCode ? { title: byCode } : {}),
    ...(problem.errors
      ? {
          errors: Object.fromEntries(
            Object.entries(problem.errors).map(([field, texts]) => [
              field,
              texts.map((english, i) => translate(errorMessages?.[field]?.[i], locale)?.text ?? english),
            ]),
          ),
        }
      : {}),
  };
}
