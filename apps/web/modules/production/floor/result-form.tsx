'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api, call } from '@eora/features/auth';
import { ConfirmDialog } from '@eora/features/patterns';
import { Button, Checkbox, Field, InlineAlert, Input, useText } from '@eora/ui';
import type { paths } from '@eora/api-client';
import { attemptProblem, useAttempt } from '@/components/attempt';
import { formatQty } from '@/components/format';
import { LostAnswer } from '@/components/lost-answer';
import { SemiFinishedLocationField } from '@/modules/materials/semi-finished-location-field';
import { NgPlaceField } from '@/modules/quality/repair-parts';
import type { RunRow } from '../runs';
import { scrapBody, ScrapLines, scrapProblem, useScrapItems, type Scrap } from '../scrap-lines';
import { productionText } from '../text';
import { DifferenceFields, differenceBody, differenceProblem, NO_DIFFERENCE, type Difference } from './difference';
import { balanceOf, consumptionsOf, EMPTY_ENTRY, entryProblem, lotKey, type LotEntry, type LotHere } from './result';

/*
 * The result of a run in one form (D-171, doc 57 §6): every lot at the work center is listed with its unit, the user enters
 * what is left of it, the pieces and the scrap. Nothing is consumed from the BOM by itself (BR-CON-05).
 */

export type RunHere = RunRow & {
  atWorkCenter: LotHere[];
  pairedOutput?: { itemCode: string; itemName: string; inspectionRequired: boolean } | null;
  /** The process of a work order with several (D-173): only the last makes the part. */
  stage?: { no: number; processName: string; last: boolean; outputItemCode: string | null; outputItemName: string | null } | null;
};
type ResultBody = NonNullable<paths['/production/postings']['post']['requestBody']>['content']['application/json'];
type Posted = {
  data: { docNo: string; replayed: boolean; lotNo: string | null; outputLots?: { itemCode: string; lotNo: string }[]; difference?: { qty: string } | null };
};

export const useRun = (id: string | null) =>
  useQuery({
    queryKey: ['master', 'production.runs', 'one', id],
    queryFn: async () => (await call(() => api.GET('/production/runs/{run}', { params: { path: { run: id! } } }))) as unknown as { data: RunHere },
    enabled: !!id,
    retry: false,
  });

const PIECES = ['good', 'ngRework', 'ngReject', 'pairedGood', 'pairedNgRework', 'pairedNgReject'] as const;
type Pieces = Record<(typeof PIECES)[number], string>;
const NO_PIECES: Pieces = { good: '', ngRework: '', ngReject: '', pairedGood: '', pairedNgRework: '', pairedNgReject: '' };

export function ResultForm({ run: r, onPosted, onLost }: { run: RunHere; onPosted: (message: string) => void; onLost: () => void }) {
  const tx = useText(productionText);
  const client = useQueryClient();
  const scrapItems = useScrapItems(true);
  const [entries, setEntries] = React.useState<Record<string, LotEntry>>({});
  const [evidence, setEvidence] = React.useState('');
  const [pieces, setPieces] = React.useState<Pieces>(NO_PIECES);
  const [scrap, setScrap] = React.useState<Scrap[]>([]);
  const [noScrap, setNoScrap] = React.useState(false);
  const [semiFinishedLocationId, setSemiFinishedLocationId] = React.useState('');
  const [reworkLocationId, setReworkLocationId] = React.useState('');
  const [ngLocationId, setNgLocationId] = React.useState('');
  // BR-OUT-07: asked when the server finds more pieces than the material allows
  const [overAsked, setOverAsked] = React.useState(false);
  const [overReason, setOverReason] = React.useState('');
  const [note, setNote] = React.useState('');
  const [difference, setDifference] = React.useState<Difference>(NO_DIFFERENCE);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [checked, setChecked] = React.useState(false);
  const [asking, setAsking] = React.useState(false);
  const [busy, setBusy] = React.useState(false);
  const attempt = useAttempt<ResultBody>('prd');

  // the page keeps the form: the run may show this result before its answer is known
  const frozen = attempt.lost !== null;
  React.useEffect(() => {
    if (frozen) onLost();
  }, [frozen, onLost]);

  const lots = r.atWorkCenter;
  const entryOf = (m: LotHere) => entries[lotKey(m)] ?? EMPTY_ENTRY;
  const setEntry = (m: LotHere, patch: Partial<LotEntry>) => setEntries((all) => ({ ...all, [lotKey(m)]: { ...(all[lotKey(m)] ?? EMPTY_ENTRY), ...patch } }));
  const wrong = (m: LotHere) => entryProblem(m, entryOf(m));
  const positive = (k: keyof Pieces) => Number(pieces[k]) > 0;
  const reworks = positive('ngRework') || positive('pairedNgRework');
  const rejects = positive('ngReject') || positive('pairedNgReject');
  // the good pieces of a process that is not the last go to the line of the next one by themselves
  const toNext = r.stage?.last === false;
  const needsDestination =
    !toNext &&
    r.itemType === 'SEMI_FINISHED' &&
    ((!r.inspectionRequired && positive('good')) || (Boolean(r.pairedOutput) && !r.pairedOutput?.inspectionRequired && positive('pairedGood')));
  const badPieces = (v: string) => v !== '' && !(r.uomDecimals === 0 ? /^\d{1,12}$/ : new RegExp(`^\\d{1,12}(\\.\\d{1,${r.uomDecimals}})?$`)).test(v);

  const balance = balanceOf(
    lots,
    entries,
    PIECES.map((k) => pieces[k]),
  );
  const missing = balance !== null && balance.missing > 0n;
  // pieces are counted: a scale is asked for only when something is weighed
  const countedOnly = lots.length > 0 && lots.every((m) => m.fromBefore);

  const check = (): string | null => {
    if (lots.some((m) => wrong(m))) return tx.floor.fixMarked;
    const used = consumptionsOf(lots, entries, evidence, tx.floor.counted);
    if (used.length === 0) return tx.floor.nothingUsed;
    if (used.some((c) => c.method !== 'UNMEASURED_BY_DIFFERENCE' && !c.evidence)) return tx.floor.enterScale;
    if (PIECES.some((k) => badPieces(pieces[k]))) return tx.floor.fixMarked;
    const scrapWrong = scrapProblem(tx, scrap, scrapItems.data);
    if (scrapWrong) return scrapWrong;
    if (!PIECES.some(positive) && scrap.length === 0) return tx.enterMade;
    if (balance && balance.missing < 0n) return tx.floor.madeMore(formatQty(balance.made, r.uomCode), formatQty(balance.used, r.uomCode));
    if (needsDestination && !semiFinishedLocationId) return tx.chooseSemiFinished;
    return differenceProblem(tx, missing, difference);
  };

  const request = (): ResultBody => ({
    runId: r.id,
    consumptions: consumptionsOf(lots, entries, evidence, tx.floor.counted),
    goodQty: pieces.good || null,
    ngReworkQty: pieces.ngRework || null,
    ngRejectQty: pieces.ngReject || null,
    ...(r.pairedOutput
      ? { pairedGoodQty: pieces.pairedGood || null, pairedNgReworkQty: pieces.pairedNgRework || null, pairedNgRejectQty: pieces.pairedNgReject || null }
      : {}),
    ...(needsDestination ? { semiFinishedLocationId } : {}),
    ...(reworks && reworkLocationId ? { reworkLocationId } : {}),
    ...(rejects && ngLocationId ? { ngLocationId } : {}),
    scrap: scrapBody(scrap),
    note: note.trim() || null,
    ...(noScrap && scrap.length === 0 ? { noScrap: true } : {}),
    ...(overAsked && overReason.trim() ? { overReportReason: overReason.trim() } : {}),
    ...differenceBody(missing, difference),
  });
  const post = async (what: ResultBody) => {
    setBusy(true);
    setProblem(null);
    try {
      const { data } = (await attempt.run(what, (key, body) =>
        call(() => api.POST('/production/postings', { params: { header: { 'Idempotency-Key': key } }, body })),
      )) as Posted;
      const outputs = r.pairedOutput ? data.outputLots?.map((lot) => `${lot.itemCode} · ${lot.lotNo}`).join(', ') : null;
      onPosted(
        [
          data.replayed
            ? tx.alreadyPosted(data.docNo)
            : tx.wasPosted(data.docNo, outputs ? tx.outputLots(outputs) : data.lotNo ? tx.outputLotIs(data.lotNo) : ''),
          ...(toNext && Number(what.goodQty) > 0 ? [tx.floor.goodToNext(formatQty(what.goodQty!, r.uomCode), r.stage?.outputItemName ?? '')] : []),
          ...(data.difference ? [tx.floor.differenceSaved(formatQty(data.difference.qty, r.uomCode))] : []),
        ].join(toNext || data.difference ? '. ' : ''),
      );
    } catch (e) {
      if (e instanceof ApiError && e.fieldErrors.overReportReason) setOverAsked(true);
      setProblem(attemptProblem(e, tx.couldNotPost));
    }
    setBusy(false);
    void client.invalidateQueries({ queryKey: ['master'] });
  };

  const piece = (k: keyof Pieces, label: string) => (
    <Field label={`${label} (${r.uomCode})`} error={checked && badPieces(pieces[k]) ? tx.floor.problems.notQty : undefined}>
      {(control) => (
        <Input
          {...control}
          inputMode={r.uomDecimals === 0 ? 'numeric' : 'decimal'}
          autoComplete="off"
          className="tabular-nums"
          value={pieces[k]}
          onChange={(e) => setPieces((p) => ({ ...p, [k]: e.target.value.trim() }))}
        />
      )}
    </Field>
  );
  const heading = 'm-0 text-[13.5px] font-semibold text-ink';

  // an answer that never came may have used up the material: its retry stays on the page
  if (lots.length === 0 && !attempt.lost) return <p className="m-0 text-[13px] text-ink-2">{tx.floor.materialFirst}</p>;
  return (
    <form
      aria-label={tx.floor.stepResult}
      className="flex flex-col gap-5"
      onSubmit={(e) => {
        e.preventDefault();
        setChecked(true);
        const why = check();
        setProblem(why);
        if (!why) setAsking(true);
      }}
    >
      <fieldset disabled={busy || attempt.lost !== null} className="m-0 flex min-w-0 flex-col gap-5 border-0 p-0">
        <section>
          <h3 className={heading}>{tx.floor.materialLeft}</h3>
          <p className="m-0 mt-1 text-[13px] text-ink-2">{countedOnly ? tx.floor.countLeftNote : tx.floor.materialLeftNote}</p>
          <ul className="m-0 mt-3 flex list-none flex-col gap-3 p-0">
            {lots.map((m) => {
              const e = entryOf(m);
              const name = `${m.itemName} ${m.lotNo ?? tx.noLot}`;
              const w = checked ? wrong(m) : wrong(m) === 'missing' || wrong(m) === 'why' ? null : wrong(m);
              return (
                <li
                  key={lotKey(m)}
                  className="grid grid-cols-[minmax(0,1fr)_200px] items-start gap-x-4 gap-y-2 rounded-md border border-line p-3 max-md:grid-cols-1"
                >
                  <div className="min-w-0">
                    <p className="m-0 text-[13.5px] font-medium break-words">{m.itemName}</p>
                    <p className="m-0 mt-0.5 text-[13px] text-ink-2 tabular-nums">
                      <span className="font-mono">{m.lotNo ?? tx.noLot}</span> · {tx.floor.here(formatQty(m.qty, m.uomCode))}
                    </p>
                    {m.fromBefore ? null : (
                      <label className="mt-2 flex min-h-6 items-center gap-2 text-[13px] text-ink max-md:min-h-11">
                        <Checkbox
                          aria-label={tx.floor.unmeasuredOf(name)}
                          checked={e.unmeasured}
                          onChange={(ev) => setEntry(m, { unmeasured: ev.target.checked })}
                        />
                        {tx.floor.unmeasured}
                      </label>
                    )}
                  </div>
                  {e.unmeasured ? (
                    <Field label={tx.whyNotMeasured} error={w ? tx.floor.problems[w] : undefined}>
                      {(control) => (
                        <Input
                          {...control}
                          aria-label={tx.floor.whyOf(name)}
                          maxLength={200}
                          value={e.why}
                          onChange={(ev) => setEntry(m, { why: ev.target.value })}
                        />
                      )}
                    </Field>
                  ) : (
                    <Field label={`${tx.left} (${m.uomCode})`} error={w ? tx.floor.problems[w] : undefined}>
                      {(control) => (
                        <Input
                          {...control}
                          aria-label={tx.floor.leftOf(name, m.uomCode)}
                          inputMode={m.uomDecimals === 0 ? 'numeric' : 'decimal'}
                          autoComplete="off"
                          className="text-right tabular-nums"
                          value={e.left}
                          onChange={(ev) => setEntry(m, { left: ev.target.value.trim() })}
                        />
                      )}
                    </Field>
                  )}
                </li>
              );
            })}
          </ul>
          {lots.some((m) => entryOf(m).unmeasured) ? (
            <InlineAlert tone="warning" title={tx.notMeasured} className="mt-3">
              {tx.notMeasuredNote}
            </InlineAlert>
          ) : null}
          {countedOnly ? null : (
            <Field label={tx.floor.scale} hint={tx.floor.scaleHint} className="mt-3 max-w-sm">
              {(control) => <Input {...control} maxLength={200} value={evidence} onChange={(e) => setEvidence(e.target.value)} />}
            </Field>
          )}
        </section>

        <section>
          <h3 className={heading}>{r.pairedOutput ? r.itemName : tx.pieces}</h3>
          <div className="mt-2 grid grid-cols-3 gap-3 max-md:grid-cols-1">
            {piece('good', tx.good)}
            {piece('ngRework', tx.floor.ngRepair)}
            {piece('ngReject', tx.ngReject)}
          </div>
          {r.pairedOutput ? (
            <fieldset className="m-0 mt-4 min-w-0 border-0 p-0">
              <legend className="p-0 text-[13.5px] font-semibold text-ink">{r.pairedOutput.itemName}</legend>
              <div className="mt-2 grid grid-cols-3 gap-3 max-md:grid-cols-1">
                {piece('pairedGood', tx.secondGood)}
                {piece('pairedNgRework', tx.secondRework)}
                {piece('pairedNgReject', tx.secondReject)}
              </div>
            </fieldset>
          ) : null}
          {missing ? (
            <div className="mt-4">
              <DifferenceFields balance={balance} uom={r.uomCode} value={difference} onChange={setDifference} />
            </div>
          ) : null}
          {reworks || rejects ? (
            <div className="mt-3 grid grid-cols-2 gap-3 empty:hidden max-md:grid-cols-1">
              {reworks ? (
                <NgPlaceField
                  kind="rework"
                  rejectId={rejects ? ngLocationId : ''}
                  plantId={r.plantId}
                  value={reworkLocationId}
                  onValueChange={setReworkLocationId}
                />
              ) : null}
              {rejects ? <NgPlaceField kind="reject" plantId={r.plantId} value={ngLocationId} onValueChange={setNgLocationId} /> : null}
            </div>
          ) : null}
          {needsDestination ? (
            <div className="mt-3">
              <SemiFinishedLocationField plantId={r.plantId} value={semiFinishedLocationId} onValueChange={setSemiFinishedLocationId} />
            </div>
          ) : null}
        </section>

        <section>
          <h3 className={heading}>{tx.scrap}</h3>
          <ScrapLines lines={scrap} items={scrapItems} onChange={setScrap} noScrap={noScrap} onNoScrap={setNoScrap} />
        </section>

        {overAsked ? (
          <Field label={tx.whyMorePieces} required hint={tx.overReportHint}>
            {(control) => <Input {...control} maxLength={500} value={overReason} onChange={(e) => setOverReason(e.target.value)} />}
          </Field>
        ) : null}
        <Field label={tx.note} hint={tx.optionalDot}>
          {(control) => <Input {...control} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}
        </Field>
      </fieldset>
      {/* beside the button: at the top of a long form nobody on a phone would see it */}
      {attempt.lost ? (
        <LostAnswer busy={busy} detail={problem} onRetry={() => void post(attempt.lost!)} />
      ) : problem ? (
        <InlineAlert tone="danger" title={tx.notPosted}>
          {problem}
        </InlineAlert>
      ) : null}
      <div className="flex justify-end">
        <Button type="submit" variant="primary" disabled={busy || attempt.lost !== null} className="max-md:h-11 max-md:w-full">
          {tx.floor.saveResult}
        </Button>
      </div>
      <ConfirmDialog
        open={asking}
        onOpenChange={setAsking}
        title={tx.askPost(
          Number(pieces.good || 0) + Number(pieces.pairedGood || 0),
          [pieces.ngRework, pieces.ngReject, pieces.pairedNgRework, pieces.pairedNgReject].reduce((n, v) => n + Number(v || 0), 0),
          r.uomCode,
          r.code,
        )}
        description={tx.postLines(consumptionsOf(lots, entries, evidence).length, scrap.length)}
        confirmLabel={tx.floor.saveResult}
        onConfirm={async () => {
          await post(request());
          setAsking(false);
        }}
      />
    </form>
  );
}
