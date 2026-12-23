import type { Locale } from '@eora/ui';
import { fieldsId } from '@/components/text/fields.id';

const DECISIONS: Readonly<Record<string, string>> = { Release: 'Lolos', Hold: 'Hold', Rework: 'Rework', Reject: 'Reject' };
/** The API's English reasons (`DispositionsQuery`), whose note follows them. */
const REASONS: Readonly<Record<string, string>> = {
  'Dimension out of tolerance': fieldsId.ngReasons.DIMENSION,
  'Visual (scratch, dent)': fieldsId.ngReasons.VISUAL,
  Burr: fieldsId.ngReasons.BURR,
  Crack: fieldsId.ngReasons.CRACK,
  Material: fieldsId.ngReasons.MATERIAL,
  Other: 'Lainnya',
};

/**
 * The reasons of a disposition as the API joins them, `Hold: Burr — note; Reject: Crack`, in the language in use. The notes
 * are the user's words and stay, except in the rare note that itself reads like a line (`…; Release`): the joined text does
 * not tell them apart. `disposition-reasons.test.ts` compares the words here with the API's.
 */
export function dispositionReasons(joined: string, locale: Locale): string {
  if (locale !== 'id') return joined;
  return joined.replace(/(^|; )(Release|Hold|Rework|Reject)(?:: ([^—;]+?))?(?= — |; |$)/g, (all, start: string, decision: string, reason?: string) =>
    reason === undefined ? `${start}${DECISIONS[decision]}` : REASONS[reason] ? `${start}${DECISIONS[decision]}: ${REASONS[reason]}` : all,
  );
}
