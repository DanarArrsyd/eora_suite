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

/** The posting, and what else it did: where the good pieces of a process went and the difference it recorded. */
export const withOutcome = (
  tx: ProductionTexts,
  posted: string,
  o: { toNext: boolean; good?: string | null; item?: string | null; difference?: string | null; uom: string },
) => {
  const more = [
    ...(o.toNext && Number(o.good) > 0 ? [tx.floor.goodToNext(formatQty(o.good!, o.uom), o.item ?? '')] : []),
    ...(o.difference ? [tx.floor.differenceSaved(formatQty(o.difference, o.uom))] : []),
  ];
  return more.length ? `${posted}. ${more.join(' ')}` : posted;
};

export function DifferenceFields({
  balance: b,
  uom,
  value,
  checked,
  onChange,
}: {
  balance: NonNullable<ReturnType<typeof balanceOf>>;
  uom: string;
  value: Difference;
  /** After a try to save: a note without a reason is marked at the reason; the form's alert says it too. */
  checked: boolean;
  onChange: (d: Difference) => void;
}) {
  const tx = useText(productionText);
  const qty = (v: string) => formatQty(v, uom);
  const title = tx.floor.difference(qty(b.difference));
  // said once the typing stops, not at every digit
  const [said, setSaid] = React.useState('');
  React.useEffect(() => {
    const timer = setTimeout(() => setSaid(title), 800);
    return () => clearTimeout(timer);
  }, [title]);
  return (
    <div role="group" aria-label={tx.floor.countDifference} className="flex flex-col gap-3">
      <span role="status" className="sr-only">
        {said}
      </span>
      <InlineAlert tone="warning" role={undefined} title={title}>
        {tx.floor.differenceNote(qty(b.used), qty(b.made))}
      </InlineAlert>
      <div className="grid grid-cols-2 gap-3 max-md:grid-cols-1">
        <Field label={tx.floor.differenceReason} hint={tx.optionalDot} error={checked ? (differenceProblem(tx, true, value) ?? undefined) : undefined}>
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
