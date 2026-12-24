'use client';

import { useQuery } from '@tanstack/react-query';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { Field, InlineAlert, Select, useText } from '@eora/ui';
import { queryAll } from '@/modules/master/source';
import { formatQty } from '@/components/format';
import { qualityText } from './text';

/* Parts shared by the screens around repair (A17, doc 54): QC decisions, production postings, rework orders, FG recalls. */

/** A quantity as an integer at the ledger's scale (numeric 20,6): sums and comparisons without float drift. */
export const scaled = (qty: string): bigint => {
  const [whole = '0', fraction = ''] = qty.split('.');
  return BigInt(whole + fraction.padEnd(6, '0').slice(0, 6));
};

/** The first field message of a refused request, else its general message. */
export function refusal(e: unknown, fallback: string): string {
  if (e instanceof ApiError) {
    const errors = (e.problem as { errors?: Record<string, string[]> } | undefined)?.errors;
    const first = errors ? Object.values(errors)[0]?.[0] : undefined;
    if (first) return first;
  }
  return failureMessage(e, fallback);
}

const isRepair = (code: string) => code.startsWith('REPAIR');

/**
 * Where NG goods go (doc 54 W-2): rework to the repair area, rejected goods to the NG area. The server picks the place when
 * none is sent, so the field shows only when the plant leaves a choice; `value` is empty while the usual place applies. In a
 * plant without a repair area rework goes where its rejected goods go (`rejectId`, the place chosen for them), as the server
 * does it.
 */
export function NgPlaceField({
  kind,
  plantId,
  value,
  onValueChange,
  rejectId = '',
  label,
  className,
}: {
  kind: 'rework' | 'reject';
  plantId: string;
  value: string;
  onValueChange: (id: string) => void;
  rejectId?: string;
  label?: string;
  className?: string;
}) {
  const tx = useText(qualityText);
  const me = useMe();
  const canRead = (me.data?.permissions ?? []).includes('master.org.view');
  const places = useQuery({
    queryKey: ['master', 'core.locations', 'ng', plantId],
    queryFn: ({ signal }) =>
      queryAll<{ id: string; code: string; name: string }>('core.locations', { plantId, locationType: 'NG_AREA', status: 'ACTIVE' }, signal, 'code'),
    enabled: canRead,
  });
  const all = places.data ?? [];
  const reject = all.find((p) => !isRepair(p.code));
  const usual = kind === 'rework' ? (all.find((p) => isRepair(p.code)) ?? all.find((p) => p.id === rejectId) ?? reject) : reject;
  if (all.length === 0 || (all.length === 1 && usual)) return null;
  return (
    <Field label={label ?? (kind === 'rework' ? tx.reworkGoesTo : tx.rejectedGoesTo)} required={!usual} className={className}>
      {(control) => (
        <Select
          {...control}
          value={value || (usual?.id ?? '')}
          onValueChange={(v) => onValueChange(v === usual?.id ? '' : v)}
          placeholder={tx.chooseArea}
          options={all.map((p) => ({ value: p.id, label: `${p.code} · ${p.name}` }))}
        />
      )}
    </Field>
  );
}

export type Origins = {
  customerReturnQty: string;
  repairedQty: string;
  productionQty: string;
  /** Released, these goods become FG stock at once (D-171: finished parts of a plant that switched it on). */
  releaseToFg?: boolean;
};

/** What of a stock line in quality is still to handle, by origin (doc 54 W-4); the server enforces the order. */
export function useOrigins(lineId: string, enabled: boolean) {
  return useQuery({
    queryKey: ['master', 'quality.origins', lineId],
    queryFn: async () => ((await call(() => api.GET('/quality/stock-lines/{line}/origins', { params: { path: { line: lineId } } }))) as { data: Origins }).data,
    enabled: enabled && !!lineId,
  });
}

/** Tells apart goods of one line that are handled one group at a time; nothing when the line is all production goods. */
export function OriginNote({ origins, uom, verb }: { origins: Origins | undefined; uom: string; verb: string }) {
  const tx = useText(qualityText);
  if (!origins) return null;
  const groups = [
    [origins.customerReturnQty, tx.fromCustomer],
    [origins.repairedQty, tx.fromRepair],
    [origins.productionQty, tx.fromProduction],
  ].filter(([qty]) => Number(qty) > 0) as [string, string][];
  if (groups.length === 0 || (groups.length === 1 && Number(origins.productionQty) > 0)) return null;
  return (
    <InlineAlert tone="info" title={groups.length > 1 ? tx.differentOrigins : tx.theseGoods(groups[0]![1])} className="mb-4">
      {groups.length > 1 ? tx.oneGroup(groups.map(([qty, what]) => `${formatQty(qty, uom)} ${what}`).join(', '), verb) : null}
    </InlineAlert>
  );
}
