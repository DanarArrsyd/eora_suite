import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { serverReason, serverReasons } from './server-reasons';

const API = join(__dirname, '../../../api/app/Modules');
const php = (path: string) => readFileSync(join(API, path), 'utf8');
/** Every text put in one of these variables, whatever the statement looks like (list, condition, joined parts); each value is a plain word. */
function sentences(path: string, variables: string): string[] {
  const statements = [...php(path).matchAll(new RegExp(`\\$(?:${variables})(?:\\[[^\\]]*\\])* = ([\\s\\S]*?);\\n`, 'g'))].map((m) => m[1]!);
  return statements.flatMap((statement) =>
    [
      ...statement
        .replace(/'\.\$[\w>-]+\.'/g, '7')
        .replace(/'\.implode\(.*$/, "7'")
        .matchAll(/"((?:[^"\\]|\\.)*)"|'([^']*)'/g),
    ]
      .map((m) => (m[1] ?? m[2])!.replace(/\{\$[^}]+\}/g, '7'))
      .filter((text) => !/^(gyv|pvs|umv|missing)$/.test(text)),
  );
}

/** A sentence kept as a constant and only named where it is used. */
const constants = (path: string): string[] => [...php(path).matchAll(/const string \w+ = '([^']* [^']*)';/g)].map((m) => m[1]!);

const RECONCILER = 'Traceability/Variance/WorkOrderReconciler.php';
/** What the API can say, read from its source, so a new or reworded sentence fails here first. */
const SENTENCES = [
  ...new Set([
    ...sentences('Planning/Http/WorkOrderController.php', 'why'),
    ...sentences(RECONCILER, 'notFinal|missing'),
    ...[...php(RECONCILER).matchAll(/->reconcile\([^"\n]*"([^"]*)"\)/g)].map((m) => m[1]!.replace(/\{\$[^}]+\}/g, '7')),
    ...sentences('Traceability/Variance/VarianceCalculator.php', 'missing|umvMissing'),
    ...constants('Traceability/Variance/VarianceCalculator.php'),
  ]),
];

describe('serverReason (A14)', () => {
  it('finds the sentences in the API', () => expect(SENTENCES.length).toBe(22));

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
