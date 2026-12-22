/**
 * Dictionaries of the two UI languages (A14, D-161, doc 56). An area has one object per language with the same keys: a
 * plain text, or a function that puts values into a whole sentence. `SameKeys` makes a missing, extra or differently
 * parameterised key a type error, so no text is ever looked up by a string that may not exist.
 */
export type Locale = 'en' | 'id';

export type SameKeys<T> = {
  readonly [K in keyof T]: T[K] extends string ? string : T[K] extends (...args: infer A) => string ? (...args: A) => string : SameKeys<T[K]>;
};

export type Dictionary<T> = Readonly<Record<Locale, SameKeys<T>>>;

export function dictionary<T extends object>(en: T, id: SameKeys<NoInfer<T>>): Dictionary<T> {
  return { en: en as SameKeys<T>, id };
}
