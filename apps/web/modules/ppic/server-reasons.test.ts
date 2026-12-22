import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { serverReason, serverReasons } from './server-reasons';

const API = join(__dirname, '../../../api/app/Modules');
const php = (path: string) => readFileSync(join(API, path), 'utf8');
/** The PHP strings of one line pattern, with each `{$value}` as a plain word. */
const strings = (source: string, line: RegExp) => [...source.matchAll(line)].map((m) => (m[1] ?? m[2])!.replace(/\{\$[^}]+\}/g, '7').replace(/\\"/g, '"'));

/** What the API can say, read from its source, so a new or reworded sentence fails here first. */
const SENTENCES = [
  ...strings(php('Planning/Http/WorkOrderController.php'), /\$why\[\] = (?:"((?:[^"\\]|\\.)*)"|'([^']*)');/g),
  ...strings(php('Traceability/Variance/WorkOrderReconciler.php'), /\$notFinal\[\] = (?:"((?:[^"\\]|\\.)*)"|'([^']*)');/g),
  ...strings(php('Traceability/Variance/WorkOrderReconciler.php'), /->reconcile\([^"\n]*"([^"]*)"\)/g),
  ...strings(php('Traceability/Variance/VarianceCalculator.php'), /[mM]issing\[\] = (?:"((?:[^"\\]|\\.)*)"|'([^']*)');/g),
  ...strings(php('Traceability/Variance/VarianceCalculator.php'), /missing\['pvs'\] = \['([^']*)'\]/g),
  'validated conversion profile of BRKT-01 from COIL-A, COIL-B',
];

describe('serverReason (A14)', () => {
  it('finds the sentences in the API', () => expect(SENTENCES.length).toBeGreaterThanOrEqual(19));

  it.each(SENTENCES)('says "%s" in Indonesian', (sentence) => {
    expect(serverReason(sentence, 'id')).not.toBe(sentence);
    expect(serverReason(sentence, 'en')).toBe(sentence);
  });

  it('keeps the values, joined reasons, and a sentence it does not know', () => {
    expect(serverReasons('work order not closed; 90 pcs of BRKT-01 (not lot-tracked) still Pending QC at the plant', 'id')).toBe(
      'work order belum ditutup; 90 pcs BRKT-01 (tidak dilacak per lot) masih Menunggu QC di plant ini',
    );
    expect(serverReason('something new', 'id')).toBe('something new');
  });
});
