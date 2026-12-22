import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * D-154 (doc 46) guard: the module screens stay decluttered. A failure names the file and line; fix the screen. The
 * checks read the JSX with a small bracket-aware scanner (props may hold arrow functions, nested JSX and template
 * literals), not a line regex.
 */
const ROOT = join(__dirname);

/**
 * A translated screen (A14) names its texts by key (`tx.reject`): the English text is put back in its place on the same
 * line, so every rule below still reads words. The dictionaries are the ones the screen imports, and the shared field names.
 */
function withTexts(path: string, text: string): string {
  const areas = [...text.matchAll(/import (?:type )?\{ [^}]*\} from '(\.\/text|@\/[\w/-]+\/text)';/g)]
    .map((m) => m[1]!)
    // the screen's own texts first: a key may exist in the shared dictionary too
    .sort((a, b) => Number(b.startsWith('.')) - Number(a.startsWith('.')));
  if (areas.length === 0) return text;
  const dictionary = [
    ...areas.map((area) => (area.startsWith('.') ? join(path, '..', area, 'en.ts') : join(ROOT, '..', area.slice(2), 'en.ts'))),
    join(ROOT, '../components/text/fields.en.ts'),
  ]
    .map((file) => readFileSync(file, 'utf8'))
    .join('\n');
  return text.replace(/\btx\.(\w+)\b/g, (use, key: string) => {
    const value = dictionary.match(new RegExp(`^  ${key}:\\s*(?:\\([^)]*\\) =>\\s*)?(['"\\x60])(.*)\\1,$`, 'm'))?.[2];
    return value === undefined ? use : `'${value.replace(/\$\{[^}]+\}/g, 'x').replace(/'/g, '’')}'`;
  });
}
const files: { path: string; text: string }[] = [];
(function walk(dir: string) {
  for (const name of readdirSync(dir)) {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) walk(path);
    else if (path.endsWith('.tsx') && !path.endsWith('.test.tsx')) files.push({ path, text: withTexts(path, readFileSync(path, 'utf8')) });
  }
})(ROOT);

const where = (file: { path: string; text: string }, index: number, what: string) =>
  `${relative(ROOT, file.path)}:${file.text.slice(0, index).split('\n').length}  ${what.replace(/\s+/g, ' ').slice(0, 140)}`;

/** Index just past a string / template literal starting at `i` (template `${…}` parts are skipped as code). */
function skipString(text: string, i: number): number {
  const quote = text[i]!;
  for (let j = i + 1; j < text.length; j++) {
    if (text[j] === '\\') j++;
    else if (quote === '`' && text[j] === '$' && text[j + 1] === '{') j = skipExpression(text, j + 2, '}');
    else if (text[j] === quote) return j + 1;
  }
  return text.length;
}

/** Reads code from `i` until `stop` (or `,` / `}` / `)` / `]` / `>` / `/>` when listed) at depth 0; returns the end index. */
function skipExpression(text: string, i: number, stop: string): number {
  let depth = 0;
  for (let j = i; j < text.length; j++) {
    const c = text[j]!;
    if (c === '"' || c === "'" || c === '`') {
      j = skipString(text, j) - 1;
    } else if (c === '(' || c === '[' || c === '{') {
      depth++;
    } else if (c === ')' || c === ']' || c === '}') {
      if (depth === 0) return j;
      depth--;
    } else if (depth === 0 && stop.includes(c)) {
      // an arrow's `=>` is not the end of a JSX tag
      if (c === '>' && text[j - 1] === '=') continue;
      return j;
    }
  }
  return text.length;
}

/** Opening tags `<Name …>` with their props text. */
function tags(file: { text: string }, name: string): { index: number; props: string }[] {
  const out: { index: number; props: string }[] = [];
  const re = new RegExp(`<${name}\\b`, 'g');
  for (const m of file.text.matchAll(re)) {
    const start = m.index + m[0].length;
    const end = skipExpression(file.text, start, '>');
    out.push({ index: m.index, props: file.text.slice(start, end) });
  }
  return out;
}

/** True when the value starting at `j` belongs to the prop `name` (not `aria-name` or `subname`). */
const named = (props: string, j: number, name: string) =>
  props.slice(Math.max(0, j - name.length - 1), j) === `${name}=` && /^$|[\s{]/.test(props.charAt(j - name.length - 2));

/** The raw value of a prop (`"…"`, `{…}`), or undefined. */
function prop(props: string, name: string): string | undefined {
  let depth = 0;
  for (let j = 0; j < props.length; j++) {
    const c = props[j]!;
    if (c === '"' || c === "'" || c === '`') {
      const end = skipString(props, j);
      if (depth === 0 && named(props, j, name)) return props.slice(j, end);
      j = end - 1;
    } else if (c === '{') {
      if (depth === 0 && named(props, j, name)) return props.slice(j, skipExpression(props, j + 1, '}') + 1);
      depth++;
    } else if (c === '}') depth--;
  }
  return undefined;
}

/** Static text of a value: string literals and template parts, with `${…}` code removed. */
function staticText(value: string): string {
  let out = '';
  for (let j = 0; j < value.length; j++) {
    const c = value[j]!;
    if (c === '"' || c === "'" || c === '`') {
      const end = skipString(value, j);
      // template parts: the literal text, then the text of each `${…}` part checked on its own
      let k = j + 1;
      while (k < end - 1) {
        if (c === '`' && value[k] === '$' && value[k + 1] === '{') {
          const close = skipExpression(value, k + 2, '}');
          // an interpolation reads as one word, so a sentence around it stays one part
          out += ` ${staticText(value.slice(k + 2, close)) || 'x'} `;
          k = close + 1;
        } else {
          if (value[k] === '\\') k++;
          out += value[k] ?? '';
          k++;
        }
      }
      out += ' · ';
      j = end - 1;
    }
  }
  return out.trim();
}

/** An explanation: a full stop or semicolon after words, or a run of more than five words (record context is short `·` parts). */
const SENTENCE = {
  test: (text: string) => /[a-z]{2,}[^.;]*[.;](\s|$)/.test(text) || text.split('·').some((part) => (part.match(/[A-Za-z][\w'-]*/g) ?? []).length > 5),
};

describe('UI declutter (D-154, doc 46)', () => {
  it('reads the words behind the keys of a translated screen', () => {
    const screen = files.find((f) => f.path.endsWith('master/version-ui.tsx'))!;
    expect(screen.text).toContain("'Submit for approval'");
    expect(screen.text).not.toContain('tx.reject}');
    // a config built from the texts, with a shared field name
    const receipts = files.find((f) => f.path.endsWith('materials/resources.tsx'))!;
    expect(receipts.text).toContain("title: 'RM Receipts'");
    expect(receipts.text).toContain("header: 'Item name'");
  });

  it('U-4: confirm titles name their object as a question, never "Verb this thing"', () => {
    const hits: string[] = [];
    const old = /^\s*[A-Z][a-z]+ this\b/;
    for (const f of files) {
      for (const t of tags(f, 'ConfirmDialog')) {
        const v = prop(t.props, 'title');
        if (v && old.test(staticText(v))) hits.push(where(f, t.index, `title=${v}`));
      }
      // confirm configs of master-style forms: `confirm: (…) => ({ title: '…' })`
      for (const m of f.text.matchAll(/\btitle: (['"`])([A-Z][a-z]+ this\b[^'"`]*)\1/g)) hits.push(where(f, m.index, m[0]));
    }
    expect(hits).toEqual([]);
  });

  it('U-3: a page title has no explanation sentence under it (record context only)', () => {
    const hits: string[] = [];
    for (const f of files) {
      // FormLayer wraps FormPage for master forms: its callers are checked, the pass-through inside it is not
      if (f.path.endsWith('form-layer.tsx')) continue;
      for (const name of ['EnterprisePage', 'FormPage', 'FormLayer']) {
        for (const t of tags(f, name)) {
          const v = prop(t.props, 'description');
          // a sentence in the literal text, or a value read from elsewhere (a variable or config field can hide one)
          if (v && (SENTENCE.test(staticText(v)) || (/^\{\s*[\w.?]+\s*\}$/.test(v) && v !== '{note}'))) hits.push(where(f, t.index, `description=${v}`));
        }
      }
      // a form's `note` is passed through to its page description: check it where it is written
      if (f.text.includes('description={note}'))
        for (const m of f.text.matchAll(/\bnote="([^"]*)"/g)) if (SENTENCE.test(m[1]!)) hits.push(where(f, m.index, m[0]));
    }
    expect(hits).toEqual([]);
  });

  it('U-5: an empty state is one line (no description)', () => {
    const hits: string[] = [];
    for (const f of files) for (const t of tags(f, 'EmptyState')) if (prop(t.props, 'description') !== undefined) hits.push(where(f, t.index, t.props));
    expect(hits).toEqual([]);
  });

  it('U-1: identity facts are their own column, not a secondary line', () => {
    const identity =
      /\b\w+\??\.(?:plantCode|warehouseCode|locationCode|lotNo|itemName|itemCode|partNo|partName|customerName|customerCode|customer|supplierName|createdByName|postedByName|approvedByName|calculatedByName|releasedByName|requestedByName|decidedByName|code|docNo|email|fileName|wo|part|item|lot|outputLot|inputLot|parentLot|parentLotNo|supplierLotNo|primaryPart|workCenter|workCenterCode|workOrderCode|cpoNo|scheduleRef|customerPart|bomRef)\b|\b(?:place|lotPlace)\(\b/;
    const hits: string[] = [];
    for (const f of files) {
      for (const m of f.text.matchAll(/\bsub: /g)) {
        const start = m.index + m[0].length;
        // a word of the dictionary (`tx.customer`) is a label, not the record's value
        const expr = f.text.slice(start, skipExpression(f.text, start, ',}')).replace(/\btx\.\w+/g, '');
        if (identity.test(expr)) hits.push(where(f, m.index, `sub: ${expr}`));
      }
    }
    expect(hits).toEqual([]);
  });

  it('U-1: no cell spreads over two lines', () => {
    const hits: string[] = [];
    for (const f of files) for (const m of f.text.matchAll(/line-clamp-\d/g)) hits.push(where(f, m.index, m[0]));
    expect(hits).toEqual([]);
  });

  it('U-7: destructive triggers are never ghost buttons', () => {
    const hits: string[] = [];
    for (const f of files) {
      for (const t of tags(f, 'Button')) {
        if (!/variant="ghost"/.test(t.props)) continue;
        if (t.props.trimEnd().endsWith('/')) continue;
        const end = t.index + '<Button'.length + t.props.length + 1;
        const label = f.text.slice(end, f.text.indexOf('</Button>', end)).replace(/<[^>]*>/g, ' ');
        if (/\b(?:Cancel|Reject|Revoke|Remove|Delete|Refuse|Suspend|Void)\b/.test(label)) hits.push(where(f, t.index, `<Button ${t.props}>${label}`));
      }
    }
    expect(hits).toEqual([]);
  });
});
