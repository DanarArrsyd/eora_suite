'use client';

import { useQuery } from '@tanstack/react-query';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { Field, InlineAlert, Select } from '@eora/ui';
import { queryAll } from '@/modules/master/source';
import { formatQty } from '@/components/format';

/* Parts shared by the screens around repair (A17, doc 54): QC decisions, production postings, rework orders, FG recalls. */

/** D-113 reasons for hold, rework and reject (tenant configuration later). */
export const REASONS = [
  { value: 'DIMENSION', label: 'Dimension out of tolerance' },
  { value: 'VISUAL', label: 'Visual (scratch, dent)' },
  { value: 'BURR', label: 'Burr' },
  { value: 'CRACK', label: 'Crack' },
  { value: 'MATERIAL', label: 'Material' },
  { value: 'OTHER', label: 'Other (explain)' },
];
export const reasonLabel = (code: string | null) => REASONS.find((r) => r.value === code)?.label ?? code ?? '—';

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
  label = kind === 'rework' ? 'Rework goes to' : 'Rejected goes to',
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
    <Field label={label} required={!usual} className={className}>
      {(control) => (
        <Select
          {...control}
          value={value || (usual?.id ?? '')}
          onValueChange={(v) => onValueChange(v === usual?.id ? '' : v)}
          placeholder="Choose the area"
          options={all.map((p) => ({ value: p.id, label: `${p.code} · ${p.name}` }))}
        />
      )}
    </Field>
  );
}

export type Origins = { customerReturnQty: string; repairedQty: string; productionQty: string };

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
  if (!origins) return null;
  const groups = [
    [origins.customerReturnQty, 'came back from the customer'],
    [origins.repairedQty, 'came back from repair'],
    [origins.productionQty, 'from production'],
  ].filter(([qty]) => Number(qty) > 0) as [string, string][];
  if (groups.length === 0 || (groups.length === 1 && Number(origins.productionQty) > 0)) return null;
  return (
    <InlineAlert tone="info" title={groups.length > 1 ? 'Goods of different origin lie here' : `These goods ${groups[0]![1]}`} className="mb-4">
      {groups.length > 1 ? `${groups.map(([qty, what]) => `${formatQty(qty, uom)} ${what}`).join(', ')}. ${verb} one group at a time, in this order.` : null}
    </InlineAlert>
  );
}
