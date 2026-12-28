import type { Locale } from '@eora/ui';

/**
 * Why a work order stays open and why its reconciliation is not final yet come from the API as English sentences: the
 * reconciliation's are stored with every result, so older results have them too. A sentence this build does not know is shown
 * as it came. `server-reasons.test.ts` reads the API's source and fails when a sentence there has no translation here.
 */
const REASONS_ID: readonly (readonly [RegExp, string])[] = [
  // WorkOrderController::closeBlockers
  [/^(\d+) production run\(s\) still open; close or cancel them first\.$/, '$1 run produksi masih terbuka; tutup atau batalkan dulu.'],
  [/^material is still at production; return it, or ask for a close exception\.$/, 'Masih ada bahan di produksi; kembalikan, atau minta pengecualian tutup.'],
  [/^its unplanned output report waits for its review\.$/, 'Laporan Hasil Tanpa WO untuk work order ini masih menunggu pemeriksaan.'],
  [
    /^its unplanned output report needs a correction; reverse its posting and post the correction first\.$/,
    'Laporan Hasil Tanpa WO untuk work order ini perlu koreksi; reversal postingnya, lalu posting koreksinya dulu.',
  ],
  [
    /^a return or close exception \(or, for an unplanned work order, a reversal of its posting\) is still waiting for its decision\.$/,
    'Masih ada pengembalian atau pengecualian tutup (atau reversal posting, untuk work order tanpa rencana) yang menunggu keputusan.',
  ],
  // WorkOrderReconciler: not final because …
  [/^work order not closed$/, 'work order belum ditutup'],
  [/^(\S+) pcs still Pending QC$/, '$1 pcs masih Menunggu QC'],
  [/^(\S+) pcs of (.+) \(not lot-tracked\) still Pending QC at the plant$/, '$1 pcs $2 (tidak dilacak per lot) masih Menunggu QC di plant ini'],
  [/^consumption by difference \((.*)\)$/, 'pemakaian dihitung dari selisih ($1)'],
  [/^reversal requested for (.+), not decided yet$/, 'reversal $1 sudah diminta, belum diputuskan'],
  [/^reversal (.+) of (.+)$/, 'reversal $1 untuk $2'],
  // VarianceCalculator and WorkOrderReconciler: not calculable without …
  [/^(\S+) in KG \(it is counted in (\S+)\)$/, '$1 dalam KG (dihitung dalam $2)'],
  [/^(\S+) in whole sheets$/, '$1 dalam sheet utuh'],
  [/^production posted$/, 'produksi yang sudah diposting'],
  [/^material consumed$/, 'bahan yang terpakai'],
  [/^validated conversion profile of (\S+) from (.+)$/, 'profil konversi $1 dari $2 yang sudah divalidasi'],
  [/^mass of (\S+) \(no validated net weight per (\S+)\)$/, 'berat $1 (belum ada berat bersih per $2 yang divalidasi)'],
  [/^net weight of (\S+)$/, 'berat bersih $1'],
  [/^scrap weighed in KG \(posted in (\S+)\)$/, 'scrap yang ditimbang dalam KG (diposting dalam $1)'],
  [/^weighed scrap or "No scrap"$/, 'scrap yang ditimbang atau "Tidak ada scrap"'],
  [/^worked out for the whole work order, as the part has several processes$/, 'dihitung untuk seluruh work order, karena part ini punya beberapa proses'],
  [/^standard yield of the routing$/, 'yield standar di routing'],
];

/** One sentence of the API in the language in use. */
export function serverReason(sentence: string, locale: Locale): string {
  if (locale !== 'id') return sentence;
  const known = REASONS_ID.find(([pattern]) => pattern.test(sentence));
  return known ? sentence.replace(known[0], known[1]) : sentence;
}

/** Several sentences, as the query API joins them. */
export const serverReasons = (joined: string, locale: Locale): string =>
  joined
    .split('; ')
    .map((sentence) => serverReason(sentence, locale))
    .join('; ');
