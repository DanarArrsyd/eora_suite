import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import ts from 'typescript';
import { describe, expect, it } from 'vitest';
import { NAV_ID } from '../../../packages/features/src/navigation/labels.id';
import { STATUS_ID } from '../../../packages/features/src/patterns/status-text.id';

/**
 * A14 (doc 56 T-6, D-161): the two languages have the same texts, and a translated screen writes none of its own. Types
 * already refuse a missing key; this also reads what a type cannot see. A new translated file joins `TRANSLATED`.
 */
const ROOT = join(__dirname, '../../..');

function walk(dir: string, out: string[] = []): string[] {
  for (const name of readdirSync(dir)) {
    if (name === 'node_modules' || name.startsWith('.next')) continue;
    const path = join(dir, name);
    if (statSync(path).isDirectory()) walk(path, out);
    else out.push(path);
  }
  return out;
}

const sources = ['packages/ui/src', 'packages/features/src', 'apps/web/app', 'apps/web/components', 'apps/web/modules'].flatMap((d) => walk(join(ROOT, d)));
const dictionaries = sources.filter((p) => p.endsWith('/text/en.ts')).map((p) => p.slice(0, -'en.ts'.length));

type Texts = { [key: string]: string | ((...args: unknown[]) => string) | Texts };

/** Every key with its text; a function is called with its parameter names, so a value left out of the sentence shows. */
function flatten(texts: Texts, prefix = ''): Map<string, string> {
  const out = new Map<string, string>();
  for (const [key, value] of Object.entries(texts)) {
    if (typeof value === 'string') out.set(prefix + key, value);
    else if (typeof value === 'function') out.set(prefix + key, value(...Array.from({ length: value.length }, (_, i) => `<${i}>`)));
    else for (const [k, v] of flatten(value, `${prefix}${key}.`)) out.set(k, v);
  }
  return out;
}
/** The glossary's prohibitions (doc 56 §3.1): no WIP, and a variance is never called a loss. */
const FORBIDDEN = /\bWIP\b|\b(selisih|variance|miss)\b[^.]*\b(hilang|rugi|loss|lost)\b/i;
const values = (s: string) => [...new Set(s.match(/<\d>/g) ?? [])].sort();

describe('dictionaries', () => {
  it('menus and statuses keep the glossary too', () => {
    const statuses = Object.values(STATUS_ID).flatMap((domain) => Object.values(domain));
    expect([...Object.values(NAV_ID), ...statuses].filter((label) => !label.trim() || FORBIDDEN.test(label))).toEqual([]);
  });

  it('are found', () => expect(dictionaries.length).toBeGreaterThanOrEqual(7));

  it.each(dictionaries.map((d) => [relative(ROOT, d), d]))('%s: the same keys and values in both languages, none empty', async (_name, dir) => {
    const en = flatten(((await import(/* @vite-ignore */ `${dir}en.ts`)) as { en: Texts }).en);
    const id = flatten(((await import(/* @vite-ignore */ `${dir}id.ts`)) as { id: Texts }).id);
    expect([...id.keys()].sort()).toEqual([...en.keys()].sort());
    for (const [key, english] of en) {
      const indonesian = id.get(key)!;
      expect(indonesian.trim(), key).not.toBe('');
      expect(values(indonesian), key).toEqual(values(english));
      expect(`${english} ${indonesian}`, key).not.toMatch(FORBIDDEN);
    }
  });
});

/** Files whose every visible text comes from a dictionary. */
const TRANSLATED = [
  /^packages\/ui\/src\/components\//,
  /^packages\/features\/src\/(auth|shell)\//,
  /^packages\/features\/src\/patterns\/(?!import-export\/import-wizard|status-badge)/, // the status catalogue is the English side of STATUS_ID
  // pages of the app folder hold no visible text but the browser tab's name, which stays English (static metadata)
  /^apps\/web\/app\/(\(auth\)\/layout|not-found|\(workspace\)\/(error|loading|layout))\.tsx$/,
  /^apps\/web\/components\/(planned-page|screen-loading|notifications-page|module-overview|approval-notice|quantity)\.tsx$/,
  /^apps\/web\/modules\/(auth|materials)\//,
  /^apps\/web\/modules\/(warehouse|delivery|demand)\//,
  /^apps\/web\/modules\/quality\/(registry|quality|fg-recalls|repair-parts)\.tsx$/,
  /^apps\/web\/modules\/production\/(registry|runs|rework-orders|unplanned-output|scrap-lines|floor\/.*)\.tsx$/,
  /^apps\/web\/modules\/inventory\/(owner|part-stock|resources|reversals)\.tsx$/,
  /^apps\/web\/modules\/ppic\/(work-orders|reconciliation-card|mrp)\.tsx$/,
  /^apps\/web\/modules\/master\/(editor|master-screen|version-ui|unsaved-guard|bulk-bar|form-layer|source)\.tsx?$/,
];
/** Codes, names, keys on a keyboard, the prototype shown without a session, and a label the screen replaces by its own text. */
const SAME_IN_BOTH =
  /^([A-Z0-9-]+|organisation master data|EORA( Suite)?|English|Indonesia|WIB|Ctrl K|Esc|PDF|Excel( \(\.xlsx\))?|EORA Suite · Prototype review\.|No session: modules, .*|Prototype: mock modules .*|Profile & devices \(later\)|Sign out \(no session\)|Company|Plant|BOM v|· \(op \)|Only companies and plants assigned to you .*|Plant [AB] · .*|PT Sample .*)$/;
const SPOKEN = /^(aria-label|title|label|placeholder|description|hint|alt|closeLabel|confirmLabel|submitLabel|searchPlaceholder|emptyLabel|footer)$/;

function writtenTexts(path: string): string[] {
  const file = ts.createSourceFile(path, readFileSync(path, 'utf8'), ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const found: string[] = [];
  const report = (node: ts.Node, value: string) => {
    const words = value.replace(/&\w+;/g, ' ').replace(/\s+/g, ' ').trim();
    if (/[A-Za-z]{2}/.test(words) && !SAME_IN_BOTH.test(words)) {
      found.push(`${relative(ROOT, path)}:${file.getLineAndCharacterOfPosition(node.getStart()).line + 1}  ${words}`);
    }
  };
  /** The texts an expression may show: itself, or either side of a condition or fallback. */
  const shown = (node: ts.Node): void => {
    if (ts.isStringLiteralLike(node)) report(node, node.text);
    else if (ts.isTemplateExpression(node)) report(node, [node.head.text, ...node.templateSpans.map((s) => s.literal.text)].join(' '));
    else if (ts.isConditionalExpression(node)) [node.whenTrue, node.whenFalse].forEach(shown);
    else if (ts.isBinaryExpression(node))
      [node.left, node.right].forEach((side) => (ts.isBinaryExpression(node) && /^(===|!==)$/.test(node.operatorToken.getText()) ? undefined : shown(side)));
    else if (ts.isParenthesizedExpression(node)) shown(node.expression);
  };
  /** A sentence or a label of several words, wherever it is written: a message handed to a function, a default, a return. */
  const isSentence = (value: string) => /^[A-Z][a-z]+('[a-z]+)?( [^/]|…|\.$)/.test(value.trim());
  const visit = (node: ts.Node): void => {
    if (ts.isImportDeclaration(node) || ts.isTypeNode(node) || (ts.isNewExpression(node) && node.expression.getText() === 'Error')) return;
    if (ts.isJsxAttribute(node) && node.name.getText() === 'className') return;
    if ((ts.isStringLiteralLike(node) && isSentence(node.text)) || (ts.isTemplateExpression(node) && isSentence(node.head.text + '…')))
      report(node, ts.isTemplateExpression(node) ? node.head.text : node.text);
    if (ts.isJsxText(node)) report(node, node.text);
    else if (ts.isJsxExpression(node) && node.expression && !ts.isJsxAttribute(node.parent)) shown(node.expression);
    else if (ts.isJsxAttribute(node) && SPOKEN.test(node.name.getText()) && node.initializer) {
      shown(ts.isJsxExpression(node.initializer) && node.initializer.expression ? node.initializer.expression : node.initializer);
    } else if (
      ts.isPropertyAssignment(node) &&
      /^(message|title|description|hint|label|header|singular|itemLabel|noun|createLabel|submitLabel|confirmLabel|searchPlaceholder|deniedReason|savedNote)$/.test(
        node.name.getText(),
      )
    )
      shown(node.initializer);
    ts.forEachChild(node, visit);
  };
  visit(file);
  return [...new Set(found)];
}

describe('translated screens', () => {
  const files = sources.filter(
    (p) => /\.tsx?$/.test(p) && !/\.test\.|\/examples\/|\.mock\.|\/text\/|status-text\.id/.test(p) && TRANSLATED.some((r) => r.test(relative(ROOT, p))),
  );

  it('exist', () => {
    expect(files.length).toBeGreaterThan(40);
    expect(existsSync(join(ROOT, 'docs/56-TWO-LANGUAGES-SCOPE.md'))).toBe(true);
  });

  it('write no text of their own', () => expect(files.flatMap(writtenTexts)).toEqual([]));
});
