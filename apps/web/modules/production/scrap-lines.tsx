'use client';

import * as React from 'react';
import { useQuery } from '@tanstack/react-query';
import { Plus, Trash2 } from 'lucide-react';
import { Button, Checkbox, Field, Input, Select, useText } from '@eora/ui';
import { optionsOf } from '@/components/text/fields';
import { queryAll } from '@/modules/master/source';
import { productionText, type ProductionTexts } from './text';

/* Process scrap of a production posting (BR-OUT-04, D-111, D-144 B-5): the same lines on the run and on the SPK line. */

export type Scrap = { key: string; itemId: string; qty: string; reasonCode: string; note: string };
export type ScrapItem = { id: string; code: string; name: string; baseUomCode: string; baseUomDecimals: number };

export const useScrapItems = (enabled: boolean) =>
  useQuery({
    queryKey: ['master', 'core.items', 'scrap'],
    queryFn: ({ signal }) => queryAll<ScrapItem>('core.items', { itemType: 'SCRAP', status: 'ACTIVE' }, signal),
    enabled,
  });

/** What is missing in the lines, or null. */
export function scrapProblem(tx: ProductionTexts, lines: readonly Scrap[], items: readonly ScrapItem[] | undefined): string | null {
  for (const s of lines) {
    const item = items?.find((i) => i.id === s.itemId);
    if (!item) return tx.chooseScrapItems;
    if (!/^\d+(\.\d+)?$/.test(s.qty) || Number(s.qty) <= 0) return tx.scrapWeight(item.code);
    if (!s.reasonCode) return tx.chooseReasonOf(item.code);
    if (s.reasonCode === 'OTHER' && s.note.trim().length < 3) return tx.explainScrap(item.code);
  }
  return null;
}

/** The lines as the posting takes them. */
export const scrapBody = (lines: readonly Scrap[]) =>
  lines.map((s) => ({ itemId: s.itemId, qty: s.qty, reasonCode: s.reasonCode as 'SKELETON', note: s.note.trim() || null }));

export function ScrapLines({
  lines,
  items,
  onChange,
  noScrap,
  onNoScrap,
}: {
  lines: readonly Scrap[];
  items: { isPending: boolean; data?: readonly ScrapItem[] };
  onChange: React.Dispatch<React.SetStateAction<Scrap[]>>;
  /** The leader confirms that there was none (makes the material variance calculable). */
  noScrap: boolean;
  onNoScrap: (v: boolean) => void;
}) {
  const tx = useText(productionText);
  const itemOf = (id: string) => items.data?.find((i) => i.id === id);
  return (
    <>
      {lines.map((s, i) => (
        <div key={s.key} className="mt-3 grid grid-cols-[minmax(0,1fr)_120px_minmax(0,1fr)_minmax(0,1fr)_auto] items-end gap-3 max-lg:grid-cols-2">
          <Field label={tx.scrapItemLine(i + 1)}>
            {(control) => (
              <Select
                {...control}
                value={s.itemId}
                onValueChange={(v) => onChange((all) => all.map((x, j) => (j === i ? { ...x, itemId: v } : x)))}
                placeholder={items.isPending ? tx.loadingDots : tx.chooseScrapItem}
                options={(items.data ?? []).map((it) => ({ value: it.id, label: `${it.code} · ${it.name}` }))}
              />
            )}
          </Field>
          <Field label={tx.weight(i + 1, itemOf(s.itemId) ? ` (${itemOf(s.itemId)!.baseUomCode})` : '')}>
            {(control) => (
              <Input
                {...control}
                inputMode="decimal"
                className="tabular-nums"
                value={s.qty}
                onChange={(e) => onChange((all) => all.map((x, j) => (j === i ? { ...x, qty: e.target.value.trim() } : x)))}
              />
            )}
          </Field>
          <Field label={tx.reasonLine(i + 1)}>
            {(control) => (
              <Select
                {...control}
                value={s.reasonCode}
                onValueChange={(v) => onChange((all) => all.map((x, j) => (j === i ? { ...x, reasonCode: v } : x)))}
                placeholder={tx.choose}
                options={optionsOf(tx.scrapReasons)}
              />
            )}
          </Field>
          <Field label={tx.scrapNote(i + 1)}>
            {(control) => (
              <Input
                {...control}
                maxLength={500}
                value={s.note}
                onChange={(e) => onChange((all) => all.map((x, j) => (j === i ? { ...x, note: e.target.value } : x)))}
              />
            )}
          </Field>
          <Button variant="ghost" aria-label={tx.removeScrapLine(i + 1)} onClick={() => onChange((all) => all.filter((_, j) => j !== i))}>
            <Trash2 aria-hidden="true" className="size-4" />
          </Button>
        </div>
      ))}
      <Button
        size="sm"
        className="mt-3"
        onClick={() => onChange((all) => [...all, { key: crypto.randomUUID(), itemId: '', qty: '', reasonCode: '', note: '' }])}
      >
        <Plus aria-hidden="true" className="size-4" />
        {tx.addScrap}
      </Button>
      {lines.length === 0 ? (
        <label className="mt-3 flex items-center gap-2 text-[13.5px] text-ink">
          <Checkbox checked={noScrap} onChange={(e) => onNoScrap(e.target.checked)} />
          {tx.noScrapConfirmed}
        </label>
      ) : null}
    </>
  );
}
