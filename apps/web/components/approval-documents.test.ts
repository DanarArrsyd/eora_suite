import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, it } from 'vitest';
import { DOCUMENTS_ID } from '../../../packages/features/src/messages/id';

it('knows in Indonesian what the API calls a request without a number, read from its source (UAT V-4)', () => {
  const approvals = readFileSync(join(__dirname, '../../api/app/Platform/Approvals/Approvals.php'), 'utf8');
  const unnumbered = [...approvals.matchAll(/coalesce\(d\.doc_no, '([^']+)'\)/g)].map((m) => m[1]!);
  expect(unnumbered.length).toBeGreaterThan(5);
  expect([...new Set(unnumbered)].sort()).toEqual(Object.keys(DOCUMENTS_ID).sort());
});
