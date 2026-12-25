'use client';

import * as React from 'react';
import { Field, InlineAlert, Input, Select, useText } from '@eora/ui';
import { formatQty } from '@/components/format';
import { productionText, type ProductionTexts } from '../text';
import type { balanceOf } from './result';

/*
 * Pieces of the process before that a count did not find (D-173 (7), doc 58 P-16): shown while the numbers are typed, recorded
 * with the result. The reason is never needed to save; it may be filled in later from Count differences.
 */

export type Difference = { cause: string; note: string };
export const NO_DIFFERENCE: Difference = { cause: '', note: '' };
export type Cause = 'NG_NOT_RECORDED' | 'PREVIOUS_COUNT' | 'SETUP' | 'UNKNOWN';

export const causeOptions = (tx: ProductionTexts) => Object.entries(tx.floor.causes).map(([value, label]) => ({ value, label }));
/** What the result carries of it; nothing when there is no difference (any more). */
export const differenceBody = (there: boolean, d: Difference) =>
  there && d.cause ? { differenceCause: d.cause as Cause, ...(d.note.trim() ? { differenceNote: d.note.trim() } : {}) } : {};
export const differenceProblem = (tx: ProductionTexts, there: boolean, d: Difference): string | null =>
  there && d.note.trim() && !d.cause ? tx.floor.reasonForNote : null;

export function DifferenceFields({
  balance: b,
  uom,
  value,
  onChange,
}: {
  balance: NonNullable<ReturnType<typeof balanceOf>>;
  uom: string;
  value: Difference;
  onChange: (d: Difference) => void;
}) {
  const tx = useText(productionText);
  const qty = (v: string) => formatQty(v, uom);
  return (
    <div role="group" aria-label={tx.floor.difference(qty(b.difference))} className="flex flex-col gap-3">
      <InlineAlert tone="warning" title={tx.floor.difference(qty(b.difference))}>
        {tx.floor.differenceNote(qty(b.used), qty(b.made))}
      </InlineAlert>
      <div className="grid grid-cols-2 gap-3 max-md:grid-cols-1">
        <Field label={tx.floor.differenceReason} hint={tx.optionalDot}>
          {(control) => (
            <Select
              {...control}
              value={value.cause}
              onValueChange={(cause) => onChange({ ...value, cause })}
              placeholder={tx.floor.reasonLater}
              emptyLabel={tx.floor.reasonLater}
              options={causeOptions(tx)}
            />
          )}
        </Field>
        <Field label={tx.floor.differenceNoteLabel} hint={tx.optionalDot}>
          {(control) => <Input {...control} maxLength={500} value={value.note} onChange={(e) => onChange({ ...value, note: e.target.value })} />}
        </Field>
      </div>
    </div>
  );
}
