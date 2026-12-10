import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * D-154 (doc 46) guard: the module screens stay decluttered. A failure names the file and line; fix the screen, or
 * — only for a reasoned exception — add the `file:line` text to the allow list below with the reason.
 */
const ROOT = join(__dirname);
const files: string[] = [];
(function walk(dir: string) {
  for (const name of readdirSync(dir)) {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) walk(path);
    else if (path.endsWith('.tsx') && !path.endsWith('.test.tsx')) files.push(path);
  }
})(ROOT);

type Hit = string;
function scan(pattern: RegExp): Hit[] {
  const hits: Hit[] = [];
  for (const file of files) {
    const text = readFileSync(file, 'utf8');
    for (const m of text.matchAll(pattern)) {
      const line = text.slice(0, m.index).split('\n').length;
      hits.push(`${relative(ROOT, file)}:${line}  ${m[0].replace(/\s+/g, ' ').slice(0, 120)}`);
    }
  }
  return hits;
}

describe('UI declutter (D-154, doc 46)', () => {
  it('U-4: confirm titles name their object as a question, never "Verb this thing"', () => {
    expect(scan(/title(?:=["{`]|: ['`])[A-Z][a-z]+ this [a-z][^'"`]*/g)).toEqual([]);
  });

  it('U-3: no fixed explanation sentence under a page title (record context only)', () => {
    expect(scan(/<(?:EnterprisePage|FormPage)\b(?:(?!<\/?(?:EnterprisePage|FormPage)\b)[\s\S]){0,400}?\bdescription="[^"]*"/g)).toEqual([]);
  });

  it('U-5: an empty state is one line (no description)', () => {
    expect(scan(/<EmptyState\b(?:(?!\/>|<\/EmptyState>)[\s\S]){0,400}?\bdescription=/g)).toEqual([]);
  });

  it('U-1: identity facts are their own column, not a secondary line', () => {
    expect(
      scan(
        /sub: \(\w\) => \w\.(?:plantCode|lotNo|itemName|itemCode|partNo|partName|customerName|customerCode|supplierName|createdByName|postedByName|approvedByName|calculatedByName|releasedByName|code|email|fileName)\b/g,
      ),
    ).toEqual([]);
  });

  it('U-1: no cell spreads over two lines', () => {
    expect(scan(/line-clamp-\d/g)).toEqual([]);
  });

  it('U-7: destructive page triggers are never ghost buttons', () => {
    expect(
      scan(
        /<Button\b(?:(?!<\/?Button\b)[\s\S]){0,300}?variant="ghost"(?:(?!<\/?Button\b)[\s\S]){0,300}?>\s*(?:Cancel|Reject|Revoke|Remove|Delete|Refuse|Suspend)\b/g,
      ),
    ).toEqual([]);
  });
});
