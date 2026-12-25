'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, call } from '@eora/features/auth';
import { ConfirmDialog } from '@eora/features/patterns';
import { Button, Card, CardContent, CardHeader, CardTitle, Field, InlineAlert, Input, useText } from '@eora/ui';
import { attemptProblem, useAttempt } from '@/components/attempt';
import { formatQty } from '@/components/format';
import { LostAnswer } from '@/components/lost-answer';
import { queryAll } from '@/modules/master/source';
import { plain, scaled } from '@/modules/delivery/ship/lots';
import { productionText } from '../text';
import type { FloorLine } from './screen';

/*
 * Pieces of the process before that are left at the line (D-173 (3), doc 58 P-5): they stay for the next run, or go back to
 * the warehouse. Production counts them; what it does not find is a count difference, taken off when the warehouse receives.
 */

type Lot = { id: string; itemId: string; itemName: string; lotId: string | null; lotNo: string | null; workCenterId: string; qty: string; uomCode: string };
type Asked = { id: string; lotNo: string | null; askedQty: string; uomCode: string };
type Body = { workOrderId: string; workCenterId: string; itemId: string; lotId: string | null; qty: string; nothingLeft: true; note: null };

export function Leftover({ line: l, permissions, onDone }: { line: FloorLine; permissions: readonly string[]; onDone: (message: string) => void }) {
  const tx = useText(productionText);
  const canAsk = permissions.includes('materials.return.submit');
  const seesReturns = permissions.includes('materials.return.view');
  const here = l.before !== null && l.before !== undefined && Number(l.before.atLineQty) > 0;
  // after a result, and never under a run that still works on them
  const shown = canAsk && here && !l.progress.openRunId && Number(l.progress.doneQty) > 0;
  const lots = useQuery({
    queryKey: ['master', 'inventory.material_at_production', 'leftover', l.workOrderId, l.before?.itemId],
    queryFn: ({ signal }) =>
      queryAll<Lot>(
        'inventory.material_at_production',
        { workOrderId: l.workOrderId, itemId: l.before!.itemId, workCenterId: l.workCenterId },
        signal,
        'workOrderCode',
      ),
    enabled: shown,
  });
  const asked = useQuery({
    queryKey: ['master', 'materials.returns', 'leftover', l.workOrderId, l.before?.itemId],
    queryFn: ({ signal }) =>
      queryAll<Asked>('materials.returns', { workOrderId: l.workOrderId, itemId: l.before!.itemId, status: ['SUBMITTED'] }, signal, 'submittedAt'),
    enabled: shown && seesReturns,
  });
  // a failed refresh keeps the forms: one of them may hold a request whose answer never came
  if (shown && lots.isError && !lots.data) return <InlineAlert tone="danger" title={tx.floor.leftoverNotLoaded} />;
  if (!shown || !lots.data?.length || (seesReturns && asked.isPending)) return null;
  const waiting = asked.data ?? [];
  return (
    <Card>
      <CardHeader>
        <CardTitle>{tx.floor.leftoverTitle}</CardTitle>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        <p className="m-0 text-[13px] text-ink-2">{tx.floor.leftoverNote}</p>
        <ul className="m-0 flex list-none flex-col gap-3 p-0">
          {lots.data.map((lot) => {
            const a = waiting.find((x) => x.lotNo === lot.lotNo);
            return (
              <li key={lot.id} className="rounded-md border border-line p-3">
                <p className="m-0 text-[13.5px] font-medium break-words">{lot.itemName}</p>
                <p className="m-0 mt-0.5 text-[13px] text-ink-2 tabular-nums">
                  <span className="font-mono">{lot.lotNo ?? tx.noLot}</span> · {tx.floor.here(formatQty(lot.qty, lot.uomCode))}
                </p>
                {a ? (
                  <p className="m-0 mt-2 text-[13px] text-ink">{tx.floor.returnWaits(formatQty(a.askedQty, a.uomCode))}</p>
                ) : (
                  <ReturnLot lot={lot} workOrderId={l.workOrderId} onDone={onDone} />
                )}
              </li>
            );
          })}
        </ul>
      </CardContent>
    </Card>
  );
}

function ReturnLot({ lot, workOrderId, onDone }: { lot: Lot; workOrderId: string; onDone: (message: string) => void }) {
  const tx = useText(productionText);
  const client = useQueryClient();
  const [count, setCount] = React.useState('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [checked, setChecked] = React.useState(false);
  const [asking, setAsking] = React.useState(false);
  const field = React.useRef<HTMLInputElement>(null);
  const [busy, setBusy] = React.useState(false);
  const attempt = useAttempt<Body>('rtn');
  const name = `${lot.itemName} ${lot.lotNo ?? tx.noLot}`;
  const whole = /^\d{1,12}$/.test(count);
  const missing = whole && scaled(count) < scaled(lot.qty) ? plain(scaled(lot.qty) - scaled(count)) : null;

  const wrong = !whole ? tx.floor.problems.notQty : scaled(count) > scaled(lot.qty) ? tx.floor.problems.tooMuch : undefined;

  const send = async (what: Body) => {
    setBusy(true);
    setProblem(null);
    try {
      await attempt.run(what, (key, body) => call(() => api.POST('/inventory/material-returns', { params: { header: { 'Idempotency-Key': key } }, body })));
      onDone(tx.floor.returnAsked(formatQty(what.qty, lot.uomCode)));
    } catch (e) {
      setProblem(attemptProblem(e, tx.floor.returnNotAsked));
    }
    setBusy(false);
    void client.invalidateQueries({ queryKey: ['master'] });
  };
  return (
    <form
      aria-label={tx.floor.returnOf(name)}
      className="mt-3 flex flex-col gap-3"
      onSubmit={(e) => {
        e.preventDefault();
        setChecked(true);
        if (wrong) field.current?.focus();
        else setAsking(true);
      }}
    >
      <fieldset disabled={busy || attempt.lost !== null} className="m-0 flex min-w-0 flex-wrap items-start gap-3 border-0 p-0">
        <Field label={tx.floor.countedNow(lot.uomCode)} error={checked ? wrong : undefined} className="w-44 max-md:w-full">
          {(control) => (
            <Input
              {...control}
              ref={field}
              aria-label={`${tx.floor.countedNow(lot.uomCode)} ${name}`}
              inputMode="numeric"
              autoComplete="off"
              className="text-right tabular-nums"
              value={count}
              onChange={(e) => setCount(e.target.value.trim())}
            />
          )}
        </Field>
        <Button type="submit" aria-label={`${tx.floor.returnToWarehouse} ${name}`} className="mt-[26px] max-md:mt-0 max-md:h-11 max-md:w-full">
          {tx.floor.returnToWarehouse}
        </Button>
      </fieldset>
      {missing ? <p className="m-0 text-[13px] text-ink">{tx.floor.willBeDifference(formatQty(missing, lot.uomCode))}</p> : null}
      {attempt.lost ? (
        <LostAnswer busy={busy} detail={problem} onRetry={() => void send(attempt.lost!)} />
      ) : problem ? (
        <InlineAlert tone="danger" title={tx.floor.returnNotAsked}>
          {problem}
        </InlineAlert>
      ) : null}
      <ConfirmDialog
        open={asking}
        onOpenChange={setAsking}
        title={Number(count) > 0 ? tx.floor.askReturn(formatQty(count || '0', lot.uomCode)) : tx.floor.askNothingLeft}
        description={missing ? tx.floor.willBeDifference(formatQty(missing, lot.uomCode)) : tx.floor.warehouseReceives}
        confirmLabel={tx.floor.returnToWarehouse}
        onConfirm={async () => {
          await send({ workOrderId, workCenterId: lot.workCenterId, itemId: lot.itemId, lotId: lot.lotId, qty: count, nothingLeft: true, note: null });
          setAsking(false);
        }}
      />
    </form>
  );
}
