'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { api, call, useMe } from '@eora/features/auth';
import { ConfirmDialog, DomainStatusBadge, EnterprisePage, statusEntry } from '@eora/features/patterns';
import {
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  ErrorState,
  Field,
  InlineAlert,
  Input,
  LoadingState,
  PermissionDeniedState,
  Select,
  text,
  useLocale,
  useText,
} from '@eora/ui';
import { TextScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryAll, querySource } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { ApprovalPanel, when } from '@/modules/master/version-ui';
import { unitPrecisionError } from '@/modules/materials/resources';
import { SemiFinishedLocationField } from '@/modules/materials/semi-finished-location-field';
import { Quantity } from '@/components/quantity';
import { formatQty } from '@/components/format';
import { optionsOf } from '@/components/text/fields';
import { recordText } from '@/modules/master/text';
import { dispositionReasons } from './disposition-reasons';
import { useSelfApproval } from '@/modules/admin/self-approval';
import { NgPlaceField, OriginNote, refusal, scaled, useOrigins } from './repair-parts';
import { qualityText, type QualityTexts } from './text';

/*
 * M4 step 5 (doc 33 §1.5, D-113, doc 04 row 9, BR-QC-01..03): Quality → Pending QC Queue and Dispositions on the live API.
 * The inspector decides part or all of a lot waiting at the QC area — release, hold, rework, reject (with a reason) — and
 * the rest keeps waiting. Releasing a held quantity, or a rejected one, is asked of a second person (QCS).
 */

type Waiting = 'PENDING_QC' | 'HOLD' | 'REJECTED';
type Outcome = 'RELEASE' | 'HOLD' | 'REWORK' | 'REJECT';

export type QcLineRow = {
  id: string;
  code: string;
  version: number;
  plantId: string;
  plantCode: string;
  locationId: string;
  locationCode: string;
  locationType: string;
  itemId: string;
  itemCode: string;
  itemName: string;
  itemType: string;
  lotId: string | null;
  lotNo: string | null;
  stockStatus: Waiting;
  qty: string;
  uomCode: string;
  uomDecimals: number;
  updatedAt: string;
};

type DispositionRow = {
  id: string;
  code: string;
  docNo: string | null;
  version: number;
  status: 'SUBMITTED' | 'REJECTED' | 'POSTED' | 'REVERSED';
  outOfPolicy: boolean;
  plantCode: string;
  itemCode: string;
  itemName: string;
  lotNo: string | null;
  fromStatus: string;
  releasedQty: string;
  /** The FG receipt the release made at once (D-171). */
  fgReceiptNo?: string | null;
  holdQty: string;
  reworkQty: string;
  rejectQty: string;
  uomCode: string;
  note: string | null;
  reasons: string | null;
  requestedById: string | null;
  requestedByName: string | null;
  decidedByName: string | null;
  rejectReason: string | null;
  reversalId: string | null;
  reversalReason: string | null;
  reversalRequestedById: string | null;
  reversalRequestedByName: string | null;
  at: string;
};

const outcomesOf = (tx: QualityTexts): { value: Outcome; label: string; place: string }[] => [
  { value: 'RELEASE', label: tx.release, place: tx.staysReleased },
  { value: 'HOLD', label: tx.hold, place: tx.staysHold },
  { value: 'REWORK', label: tx.rework, place: tx.goesRepair },
  { value: 'REJECT', label: tx.reject, place: tx.goesNg },
];
const stockLabel = (s: string) => statusEntry('stock', s as Waiting).label;

export const pendingQc = (tx: QualityTexts): MasterResource<QcLineRow> => ({
  id: 'pending-qc',
  resource: 'inventory.stock',
  permission: { view: 'quality.inspection.view', create: 'quality.inspection.post', label: tx.dispositionsNoun },
  noCreate: true,
  fixedFilters: { stockStatus: ['PENDING_QC', 'HOLD', 'REJECTED'], locationType: ['QC_AREA', 'NG_AREA'] },
  title: tx.pendingQc,
  itemLabel: tx.lots,
  singular: tx.lotOne,
  searchPlaceholder: tx.searchItem,
  rowLabel: (r) => tx.lotAt(r.itemCode, r.lotNo ?? tx.noLot, stockLabel(r.stockStatus), r.locationCode),
  openHref: (r) => `/quality/pending-qc?line=${r.id}`,
  defaultSort: [{ id: 'updatedAt', desc: false }],
  filters: [PLANT_FILTER],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'itemName', header: tx.partName, lead: true, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName ?? undefined },
    { id: 'itemCode', header: tx.partNo, sortable: true, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'lotNo', header: tx.lot, sortable: true, cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : tx.withoutLot) },
    { id: 'locationCode', header: tx.place, sortable: true, cell: (r) => r.locationCode },
    { id: 'plantCode', header: tx.plant, cell: (r) => r.plantCode },
    { id: 'stockStatus', header: tx.status, sortable: true, cell: (r) => <DomainStatusBadge domain="stock" status={r.stockStatus} /> },
    { id: 'qty', header: tx.quantity, numeric: true, critical: true, cell: (r) => <Quantity value={r.qty} uom={r.uomCode} /> },
    { id: 'updatedAt', header: tx.waitingSince, sortable: true, cell: (r) => when(r.updatedAt) },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Output comes from production postings.')),
  update: () => Promise.reject(new Error(tx.queueReadOnly)),
  readOnly: () => tx.queueReadOnly,
});

export const dispositions = (tx: QualityTexts): MasterResource<DispositionRow> => ({
  id: 'inspection-lots',
  resource: 'quality.dispositions',
  permission: {
    view: 'quality.inspection.view',
    create: 'quality.inspection.post',
    label: tx.dispositionsNoun,
    alsoView: ['quality.disposition_release.approve'],
  },
  noCreate: true,
  title: tx.dispositions,
  itemLabel: tx.dispositionsLower,
  singular: tx.dispositionOne,
  searchPlaceholder: tx.searchDisposition,
  rowLabel: (r) => `${r.code} ${r.itemCode} ${r.lotNo ?? tx.noLot}`,
  openHref: (r) => `/quality/inspection-lots?request=${r.id}`,
  defaultSort: [{ id: 'at', desc: true }],
  filters: [PLANT_FILTER],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    {
      id: 'at',
      header: tx.when,
      lead: true,
      sortable: true,
      cell: (r) => when(r.at),
    },
    { id: 'docNo', header: tx.document, cell: (r) => (r.docNo ? <span className="font-mono">{r.docNo}</span> : tx.releaseRequest) },
    { id: 'itemCode', header: tx.partNo, cell: (r) => <span className="font-mono">{r.itemCode}</span> },
    { id: 'lotNo', header: tx.lot, cell: (r) => r.lotNo ?? tx.withoutLot },
    {
      id: 'outcome',
      header: tx.decision,
      cell: (r) =>
        [
          [r.status === 'SUBMITTED' || r.status === 'REJECTED' ? tx.release : tx.released, r.releasedQty],
          [tx.hold, r.holdQty],
          [tx.rework, r.reworkQty],
          [tx.reject, r.rejectQty],
        ]
          .filter(([, q]) => Number(q) > 0)
          .map(([l, q]) => `${l} ${q}`)
          .join(' · ') || '—',
      sub: (r) => (r.outOfPolicy ? tx.outOfPolicyFrom(stockLabel(r.fromStatus)) : undefined),
    },
    { id: 'status', header: tx.status, sortable: true, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Dispositions are made from the Pending QC Queue.')),
  update: () => Promise.reject(new Error(tx.dispositionReadOnly)),
  readOnly: () => tx.dispositionReadOnly,
});

/** Quality → Pending QC Queue: the queue, or one lot's page with `?line=<stock line>`. */
export function PendingQcScreen() {
  const line = useSearchParams()?.get('line');
  return line ? <LotPage key={line} id={line} /> : <TextScreen texts={qualityText} config={pendingQc} />;
}

/** Quality → Dispositions: the list, or one disposition or release request with `?request=<id>`. */
export function DispositionsScreen() {
  const request = useSearchParams()?.get('request');
  return request ? <DispositionPage key={request} id={request} /> : <TextScreen texts={qualityText} config={dispositions} />;
}

type Decision = { qty: string; reasonCode: string; note: string };
const BLANK_DECISION: Decision = { qty: '', reasonCode: '', note: '' };

function LotPage({ id }: { id: string }) {
  const tx = useText(qualityText);
  const outcomes = outcomesOf(tx);
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('quality.inspection.view');
  const canDecide = permissions.includes('quality.inspection.post');
  const canAsk = permissions.includes('quality.inspection.submit');
  const router = useRouter();
  const client = useQueryClient();
  const [decisions, setDecisions] = React.useState<Record<Outcome, Decision>>({
    RELEASE: BLANK_DECISION,
    HOLD: BLANK_DECISION,
    REWORK: BLANK_DECISION,
    REJECT: BLANK_DECISION,
  });
  // W-2: empty while the plant's usual repair and NG area apply
  const [reworkLocationId, setReworkLocationId] = React.useState('');
  const [ngLocationId, setNgLocationId] = React.useState('');
  const [askQty, setAskQty] = React.useState('');
  const [askReason, setAskReason] = React.useState('');
  const [semiFinishedLocationId, setSemiFinishedLocationId] = React.useState('');
  const [notice, setNotice] = React.useState<string | null>(null);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [confirm, setConfirm] = React.useState<null | 'decide' | 'ask'>(null);
  // one key per attempt: a retried post replays instead of posting twice (ADR-0014)
  const key = React.useRef(`qcd-${crypto.randomUUID()}`);

  const line = useQuery({
    queryKey: ['master', 'inventory.stock', 'qc', id],
    queryFn: async ({ signal }) => (await queryAll<QcLineRow>('inventory.stock', { id }, signal, 'itemCode'))[0] ?? null,
    enabled: canView,
  });
  const r = line.data;
  const origins = useOrigins(id, canView);

  if (me.isPending || (canView && line.isPending)) return <LoadingState title={tx.loadingLot} />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.qualityDenied} description={tx.askInspector} />
      </div>
    );
  }
  const posted = notice ? (
    <InlineAlert
      tone="success"
      title={notice}
      className="mb-4"
      action={
        <Button size="sm" onClick={() => setNotice(null)}>
          {tx.dismiss}
        </Button>
      }
    />
  ) : null;
  if (line.isError || !r || !['PENDING_QC', 'HOLD', 'REJECTED'].includes(r.stockStatus)) {
    return (
      <div className="p-6 max-md:p-4">
        {/* deciding all that waited takes the lot off the page, never the number of what was posted */}
        {posted}
        {line.isError ? (
          <ErrorState
            title={tx.lotNotLoaded}
            description={tx.checkConnection}
            action={
              <Button size="sm" onClick={() => void line.refetch()}>
                {tx.tryAgain}
              </Button>
            }
          />
        ) : (
          <EmptyState
            title={tx.nothingWaits}
            action={
              <Button size="sm" onClick={() => router.push('/quality/pending-qc')}>
                {tx.backToQueue}
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const allowed: Outcome[] = r.stockStatus === 'PENDING_QC' ? ['RELEASE', 'HOLD', 'REWORK', 'REJECT'] : r.stockStatus === 'HOLD' ? ['REWORK', 'REJECT'] : [];
  // W-6: goods back from the customer are released only by a second person, also after their repair
  const returned = r.stockStatus === 'PENDING_QC' && Number(origins.data?.customerReturnQty ?? 0) > 0;
  const rejectPlace = decisions.REJECT.qty ? ngLocationId : '';
  const semiFinished = r.itemType === 'SEMI_FINISHED';
  const finished = r.itemType === 'FINISHED';
  // where a release goes depends on the plant (D-171): never promised before the server told it
  const releaseGoes = semiFinished
    ? tx.materialsLocation
    : finished && !origins.data
      ? tx.placeUnknown
      : origins.data?.releaseToFg
        ? tx.goesFg
        : finished
          ? tx.waitsReceipt
          : tx.staysReleased;
  const asked = (Object.entries(decisions) as [Outcome, Decision][]).filter(([o, d]) => allowed.includes(o) && d.qty !== '');
  const set = (o: Outcome, patch: Partial<Decision>) => setDecisions((all) => ({ ...all, [o]: { ...all[o], ...patch } }));
  const check = (): string | null => {
    if (asked.length === 0) return tx.enterOne;
    let total = 0n;
    for (const [o, d] of asked) {
      const label = outcomes.find((x) => x.value === o)!.label;
      if (!/^\d+(\.\d+)?$/.test(d.qty) || Number(d.qty) <= 0) return tx.labelAboveZero(label);
      const precision = unitPrecisionError(d.qty, r.uomCode, r.uomDecimals);
      if (precision) return tx.labelProblem(label, precision);
      if (o === 'RELEASE' && returned) return tx.returnedAskBelow;
      if (o === 'RELEASE' && semiFinished && !semiFinishedLocationId) return tx.semiFinishedDestination;
      if (o !== 'RELEASE' && !d.reasonCode) return tx.labelChooseReason(label);
      if (d.reasonCode === 'OTHER' && d.note.trim().length < 3) return tx.labelExplain(label);
      if (d.note.trim() !== '' && d.note.trim().length < 3) return tx.labelNote3(label);
      total += scaled(d.qty);
    }
    if (total > scaled(r.qty)) return tx.onlyWaits(formatQty(r.qty, r.uomCode));
    return null;
  };
  const decide = async () => {
    const { data } = (await call(() =>
      api.POST('/quality/dispositions', {
        params: { header: { 'Idempotency-Key': key.current } },
        body: {
          stockLineId: r.id,
          note: null,
          // only the place of an outcome that is entered: what the form shows is what is sent
          ngLocationId: rejectPlace || null,
          ...(decisions.REWORK.qty && reworkLocationId ? { reworkLocationId } : {}),
          ...(semiFinished && decisions.RELEASE.qty ? { semiFinishedLocationId } : {}),
          lines: asked.map(([o, d]) => ({
            outcome: o,
            qty: d.qty,
            reasonCode: o === 'RELEASE' ? null : (d.reasonCode as 'DIMENSION'),
            note: d.note.trim() || null,
          })),
        },
      }),
    )) as { data: { docNo: string; replayed: boolean; fgReceiptNo?: string | null } };
    key.current = `qcd-${crypto.randomUUID()}`;
    const released = Number(decisions.RELEASE.qty) > 0;
    setDecisions({ RELEASE: BLANK_DECISION, HOLD: BLANK_DECISION, REWORK: BLANK_DECISION, REJECT: BLANK_DECISION });
    setReworkLocationId('');
    setNgLocationId('');
    const { docNo, replayed, fgReceiptNo } = data;
    setNotice(
      (replayed ? tx.alreadyPosted(docNo) : tx.wasPosted(docNo)) + (fgReceiptNo ? tx.nowInFg(fgReceiptNo) : released && finished ? tx.waitsForReceipt : ''),
    );
    setProblem(null);
    void client.invalidateQueries({ queryKey: ['master'] });
  };
  const ask = async () => {
    await call(() =>
      api.POST('/quality/release-requests', {
        params: { header: { 'Idempotency-Key': key.current } },
        body: { stockLineId: r.id, qty: askQty, reason: askReason.trim(), qcLocationId: null, ...(semiFinished ? { semiFinishedLocationId } : {}) },
      }),
    );
    key.current = `qcd-${crypto.randomUUID()}`;
    setAskQty('');
    setAskReason('');
    setNotice(tx.releaseAsked);
    setProblem(null);
    void client.invalidateQueries({ queryKey: ['master'] });
  };

  return (
    <EnterprisePage
      title={`${r.itemCode}${r.lotNo ? ` · ${r.lotNo}` : ''}`}
      description={`${formatQty(r.qty, r.uomCode)} · ${r.locationCode}`}
      meta={<DomainStatusBadge domain="stock" status={r.stockStatus} />}
      actions={
        <Button onClick={() => router.push('/quality/pending-qc')}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          {tx.queue}
        </Button>
      }
    >
      {posted}
      {problem ? (
        <InlineAlert tone="danger" title={tx.notSent} className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      {origins.isError ? (
        <InlineAlert
          tone="warning"
          title={tx.originNotRead}
          className="mb-4"
          action={
            <Button size="sm" onClick={() => void origins.refetch()}>
              {tx.tryAgain}
            </Button>
          }
        >
          {tx.returnedOnlyRequest}
        </InlineAlert>
      ) : null}
      <OriginNote origins={origins.data} uom={r.uomCode} verb={tx.decide} />
      {allowed.length > 0 && canDecide ? (
        <Card className="mb-4">
          <CardHeader>
            <CardTitle>{tx.decide}</CardTitle>
          </CardHeader>
          <CardContent>
            <p className="m-0 mb-3 text-[13px] text-ink-2">
              {tx.enterDecided} {r.stockStatus === 'HOLD' ? tx.heldNote : ''}
            </p>
            <div className="flex flex-col divide-y divide-line">
              {outcomes
                .filter((o) => allowed.includes(o.value))
                .map((o) => (
                  <fieldset
                    key={o.value}
                    className="m-0 grid min-w-0 grid-cols-[minmax(0,180px)_minmax(0,1fr)_minmax(0,1fr)] items-start gap-x-3 gap-y-2 border-0 px-0 py-3 first:pt-0 max-md:grid-cols-1"
                  >
                    <legend className="col-span-full float-left m-0 w-full p-0 text-[13.5px] font-semibold text-ink">
                      {o.label} <span className="font-normal text-ink-2">· {o.value === 'RELEASE' ? releaseGoes : o.place}</span>
                    </legend>
                    <Field label={`${o.label} (${r.uomCode})`}>
                      {(control) => (
                        <Input
                          {...control}
                          inputMode="decimal"
                          className="tabular-nums"
                          value={decisions[o.value].qty}
                          onChange={(e) => set(o.value, { qty: e.target.value.trim() })}
                        />
                      )}
                    </Field>
                    {o.value === 'RELEASE' ? (
                      <p className="m-0 self-center text-[13px] text-ink-2 max-md:hidden">{tx.noReasonNeeded}</p>
                    ) : (
                      <Field label={tx.labelReason(o.label)}>
                        {(control) => (
                          <Select
                            {...control}
                            value={decisions[o.value].reasonCode}
                            onValueChange={(v) => set(o.value, { reasonCode: v })}
                            placeholder={tx.choose}
                            options={optionsOf(tx.ngReasons)}
                          />
                        )}
                      </Field>
                    )}
                    <Field label={tx.labelNote(o.label)}>
                      {(control) => (
                        <Input {...control} maxLength={500} value={decisions[o.value].note} onChange={(e) => set(o.value, { note: e.target.value })} />
                      )}
                    </Field>
                    {o.value === 'REWORK' && decisions.REWORK.qty ? (
                      <NgPlaceField
                        className="col-span-2 max-md:col-span-1"
                        kind="rework"
                        rejectId={rejectPlace}
                        plantId={r.plantId}
                        value={reworkLocationId}
                        onValueChange={setReworkLocationId}
                      />
                    ) : null}
                    {o.value === 'REJECT' && decisions.REJECT.qty ? (
                      <NgPlaceField
                        className="col-span-2 max-md:col-span-1"
                        kind="reject"
                        plantId={r.plantId}
                        value={ngLocationId}
                        onValueChange={setNgLocationId}
                      />
                    ) : null}
                    {o.value === 'RELEASE' && semiFinished && decisions.RELEASE.qty ? (
                      <SemiFinishedLocationField plantId={r.plantId} value={semiFinishedLocationId} onValueChange={setSemiFinishedLocationId} />
                    ) : null}
                  </fieldset>
                ))}
            </div>
            <div className="mt-4 flex justify-end">
              <Button
                variant="primary"
                onClick={() => {
                  const why = check();
                  setProblem(why);
                  if (!why) setConfirm('decide');
                }}
              >
                {tx.postDecision}
              </Button>
            </div>
          </CardContent>
        </Card>
      ) : null}
      {(r.stockStatus !== 'PENDING_QC' || returned) && canAsk ? (
        <Card>
          <CardHeader>
            <CardTitle>{returned ? tx.askReturned : tx.askOutOfPolicy}</CardTitle>
          </CardHeader>
          <CardContent>
            <p className="m-0 mb-3 text-[13px] text-ink-2">
              {returned ? tx.needsSecond.returned : r.stockStatus === 'HOLD' ? tx.needsSecond.hold : tx.needsSecond.rejected}
            </p>
            <div className="grid grid-cols-[minmax(0,160px)_minmax(0,1fr)] gap-3 max-md:grid-cols-1">
              <Field label={tx.releaseIn(r.uomCode)}>
                {(control) => (
                  <Input {...control} inputMode="decimal" className="tabular-nums" value={askQty} onChange={(e) => setAskQty(e.target.value.trim())} />
                )}
              </Field>
              <Field label={tx.reason} required hint={tx.releaseReasonHint}>
                {(control) => <Input {...control} maxLength={500} value={askReason} onChange={(e) => setAskReason(e.target.value)} />}
              </Field>
              {semiFinished ? <SemiFinishedLocationField plantId={r.plantId} value={semiFinishedLocationId} onValueChange={setSemiFinishedLocationId} /> : null}
            </div>
            <div className="mt-4 flex justify-end">
              <Button
                onClick={() => {
                  const why =
                    !/^\d+(\.\d+)?$/.test(askQty) || Number(askQty) <= 0
                      ? tx.enterRelease
                      : scaled(askQty) > scaled(r.qty)
                        ? tx.onlyHere(formatQty(r.qty, r.uomCode))
                        : (unitPrecisionError(askQty, r.uomCode, r.uomDecimals) ??
                          (askReason.trim().length < 3 ? tx.giveReason : semiFinished && !semiFinishedLocationId ? tx.semiFinishedDestination : null));
                  setProblem(why);
                  if (!why) setConfirm('ask');
                }}
              >
                {tx.askRelease}
              </Button>
            </div>
          </CardContent>
        </Card>
      ) : null}

      <ConfirmDialog
        open={confirm === 'decide'}
        onOpenChange={(v) => (v ? undefined : setConfirm(null))}
        title={tx.askDecide(
          asked.map(([o, d]) => `${outcomes.find((x) => x.value === o)!.label} ${d.qty}`).join(', '),
          r.uomCode,
          r.itemCode,
          r.lotNo ?? tx.noLot,
        )}
        description={tx.decisionCorrection}
        confirmLabel={tx.postDecision}
        onConfirm={async () => {
          try {
            await decide();
          } catch (e) {
            setProblem(refusal(e, tx.couldNotDecide));
          }
          setConfirm(null);
        }}
      />
      <ConfirmDialog
        open={confirm === 'ask'}
        onOpenChange={(v) => (v ? undefined : setConfirm(null))}
        title={tx.askReleaseQty(formatQty(askQty, r.uomCode))}
        description={tx.nothingMovesYet}
        confirmLabel={tx.askRelease}
        onConfirm={async () => {
          try {
            await ask();
          } catch (e) {
            setProblem(refusal(e, tx.couldNotAsk));
          }
          setConfirm(null);
        }}
      />
    </EnterprisePage>
  );
}

function DispositionPage({ id }: { id: string }) {
  const tx = useText(qualityText);
  const locale = useLocale();
  const me = useMe();
  // D-167: the Supervisor in single-operator mode decides their own request too
  const selfOk = useSelfApproval();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('quality.inspection.view') || permissions.includes('quality.disposition_release.approve');
  const canApprove = permissions.includes('quality.disposition_release.approve');
  const router = useRouter();
  const client = useQueryClient();
  const [notice, setNotice] = React.useState<string | null>(null);
  const key = React.useRef(`qcr-approve-${id}-${crypto.randomUUID()}`);
  // one key per attempt for the reversal decision (D-113: a quality supervisor decides it)
  const receipt = React.useRef<string | null>(null);
  const reverseKey = React.useRef(`qcrv-${crypto.randomUUID()}`);
  const row = useQuery({
    queryKey: ['master', 'quality.dispositions', 'one', id],
    queryFn: async ({ signal }) =>
      (await querySource<DispositionRow>('quality.dispositions').list({ filters: { id }, search: '', sort: [], page: 1, pageSize: 1, view: 'all' }, signal))
        .rows[0] ?? null,
    enabled: canView,
  });
  if (me.isPending || (canView && row.isPending)) return <LoadingState title={tx.loadingDisposition} />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.qualityDenied} description={tx.askQuality} />
      </div>
    );
  }
  const r = row.data;
  if (row.isError || !r) {
    return (
      <div className="p-6 max-md:p-4">
        <EmptyState
          title={tx.dispositionNotFound}
          action={
            <Button size="sm" onClick={() => router.push('/quality/inspection-lots')}>
              {tx.backToDispositions}
            </Button>
          }
        />
      </div>
    );
  }
  const mine = me.data?.user.id === r.requestedById;
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: tx.part, value: `${r.itemCode} · ${r.itemName}` },
    { label: tx.lot, value: r.lotNo ?? tx.withoutLot },
    { label: tx.from, value: stockLabel(r.fromStatus) },
    ...(Number(r.releasedQty) > 0
      ? [{ label: r.status === 'SUBMITTED' || r.status === 'REJECTED' ? tx.releaseAskedLabel : tx.released, value: `${formatQty(r.releasedQty, r.uomCode)}` }]
      : []),
    ...(r.fgReceiptNo ? [{ label: tx.fgReceipt, value: <span className="font-mono">{r.fgReceiptNo}</span> }] : []),
    ...(Number(r.holdQty) > 0 ? [{ label: tx.hold, value: `${formatQty(r.holdQty, r.uomCode)}` }] : []),
    ...(Number(r.reworkQty) > 0 ? [{ label: tx.rework, value: `${formatQty(r.reworkQty, r.uomCode)}` }] : []),
    ...(Number(r.rejectQty) > 0 ? [{ label: tx.reject, value: `${formatQty(r.rejectQty, r.uomCode)}` }] : []),
    ...(r.reasons ? [{ label: tx.reasons, value: dispositionReasons(r.reasons, locale) }] : []),
    { label: r.outOfPolicy ? tx.reason : tx.note, value: r.note ?? '—' },
    ...(r.status === 'REJECTED' ? [{ label: tx.rejectedBecause, value: r.rejectReason ?? '—' }] : []),
    ...(r.reversalId ? [{ label: tx.reversalAsked, value: `${r.reversalReason ?? '—'} (${r.reversalRequestedByName ?? tx.unknown})` }] : []),
  ];
  return (
    <EnterprisePage
      title={r.docNo ?? tx.releaseRequestOf(r.itemCode)}
      description={r.outOfPolicy ? tx.outOfPolicyRelease : undefined}
      meta={<DomainStatusBadge domain="document" status={r.status} />}
      actions={
        <Button onClick={() => router.push('/quality/inspection-lots')}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          {tx.allDispositions}
        </Button>
      }
    >
      {notice ? (
        <InlineAlert
          tone="success"
          title={notice}
          className="mb-4"
          action={
            <Button size="sm" onClick={() => setNotice(null)}>
              {tx.dismiss}
            </Button>
          }
        />
      ) : null}
      {r.status === 'SUBMITTED' && mine && !selfOk ? (
        <InlineAlert tone="info" title={tx.youAsked} className="mb-4">
          {tx.secondDecides}
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_320px] gap-4 max-lg:grid-cols-1">
        <Card>
          <CardHeader>
            <CardTitle>{r.outOfPolicy ? tx.releaseRequest : tx.disposition}</CardTitle>
          </CardHeader>
          <CardContent>
            <dl className="m-0 grid grid-cols-[160px_minmax(0,1fr)] gap-x-4 gap-y-2.5 text-[13.5px] max-sm:grid-cols-1 max-sm:gap-y-1">
              {facts.map((f) => (
                <React.Fragment key={f.label}>
                  <dt className="text-ink-2 max-sm:mt-2">{f.label}</dt>
                  <dd className="m-0 text-ink">{f.value}</dd>
                </React.Fragment>
              ))}
            </dl>
          </CardContent>
        </Card>
        <div className="flex flex-col gap-4">
          {r.outOfPolicy ? (
            <ApprovalPanel
              label={tx.releasePanel}
              approval={{ kind: 'quality_release', id: r.id }}
              record={{
                status: r.status === 'POSTED' || r.status === 'REVERSED' ? 'APPROVED' : r.status,
                preparedByName: r.requestedByName,
                approvedByName: r.decidedByName,
                approvedAt: r.status === 'SUBMITTED' ? null : r.at,
              }}
              can={{ view: true, create: false, submit: false, approve: canApprove && (!mine || selfOk) }}
              approvedNote={tx.releasePosted(r.docNo ?? tx.aDisposition)}
              rejectNote={tx.releaseRejectNote}
              act={async () => {
                const posted = await call(() =>
                  api.POST('/quality/release-requests/{release}/approve', { params: { path: { release: id }, header: { 'Idempotency-Key': key.current } } }),
                );
                key.current = `qcr-approve-${id}-${crypto.randomUUID()}`;
                receipt.current = (posted as { data?: { fgReceiptNo?: string | null } }).data?.fgReceiptNo ?? null;
                return posted;
              }}
              reject={(why) => call(() => api.POST('/quality/release-requests/{release}/reject', { params: { path: { release: id } }, body: { reason: why } }))}
              onDone={(message) => {
                setNotice(
                  message === text(recordText).words.approve.did(tx.releasePanel)
                    ? tx.releaseApproved + (receipt.current ? tx.nowInFg(receipt.current) : '')
                    : message,
                );
                void client.invalidateQueries({ queryKey: ['master'] });
              }}
            />
          ) : null}
          {r.reversalId ? (
            <ApprovalPanel
              label={tx.reversal}
              approval={r.reversalId ? { kind: 'reversal', id: r.reversalId } : undefined}
              record={{ status: 'SUBMITTED', preparedByName: r.reversalRequestedByName, approvedByName: null, approvedAt: null }}
              can={{ view: true, create: false, submit: false, approve: canApprove && (me.data?.user.id !== r.reversalRequestedById || selfOk) }}
              approvedNote={tx.reversalPosted}
              rejectNote={tx.reversalRejectNote}
              act={async () => {
                const reversal = r.reversalId!;
                const posted = await call(() =>
                  api.POST('/inventory/reversals/{reversal}/approve', { params: { path: { reversal }, header: { 'Idempotency-Key': reverseKey.current } } }),
                );
                reverseKey.current = `qcrv-${crypto.randomUUID()}`;
                return posted;
              }}
              reject={(why) =>
                call(() => api.POST('/inventory/reversals/{reversal}/reject', { params: { path: { reversal: r.reversalId! } }, body: { reason: why } }))
              }
              onDone={(message) => {
                setNotice(message === text(recordText).words.approve.did(tx.reversal) ? tx.reversalApproved : message);
                void client.invalidateQueries({ queryKey: ['master'] });
              }}
            />
          ) : null}
        </div>
      </div>
    </EnterprisePage>
  );
}
