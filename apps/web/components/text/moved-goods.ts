import { getLocale, type Locale } from '@eora/ui';

/**
 * The goods of a receipt or shipment as the query API joins them in English, `ITEM LOT QTY UNIT (what it serves); …`, in the
 * language in use. `moved-goods.test.ts` compares the words here with the API's.
 */
export function movedGoods(joined: string, locale: Locale = getLocale()): string {
  if (locale !== 'id') return joined;
  return joined.replace(/(^|; )(\S+) no lot /g, '$1$2 tanpa lot ').replace(/ \(replaces (\S+)\)(?=;|$)/g, ' (mengganti $1)');
}
