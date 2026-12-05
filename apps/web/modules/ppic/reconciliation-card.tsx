'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, call, failureMessage, useMe } from '@eora/features/auth';
import { Badge, Button, Card, CardContent, CardHeader, CardTitle, InlineAlert } from '@eora/ui';
import { queryString } from '@/modules/master/source';
import { formatMoment, formatQty } from '@/components/format';

type Status = 'NOT_CALCULABLE' | 'PROVISIONAL' | 'FINAL';

/** `recon.wo_results` (M5 step 9a, D-145 C-5): the latest reconciliation of a work order. */
export type WorkOrderResult = {
  id: string;
  versionNo: number;
  postings: number;
  uomCode: string;
  theoreticalQty: string | null;
  accountedQty: string;
  goodQty: string;
  gyv: string | null;
  gyvPct: string | null;
  gyvStatus: Status;
  gyvBreach: boolean | null;
  expectedGood: string | null;
  pvs: string | null;
  pvsPct: string | null;
  pvsStatus: Status;
  consumedKg: string | null;
  umvKg: string | null;
  umvPct: string | null;
  umvStatus: Status;
  umvBreach: boolean | null;
  umvFloorKg: string | null;
  missing: string | null;
  notFinalBecause: string | null;
  caseCode: string | null;
  calculatedByName: string | null;
  calculatedAt: string;
};

const STATUS: Record<Status, { tone: 'neutral' | 'info' | 'success'; label: string }> = {
  NOT_CALCULABLE: { tone: 'neutral', label: 'Not calculable' },
  PROVISIONAL: { tone: 'info', label: 'Provisional' },
  FINAL: { tone: 'success', label: 'Final' },
};

function signed(value: string, unit: string): string {
  return Number(value) > 0 ? `+${formatQty(value, unit)}` : formatQty(value, unit);
}

/** One indicator row: value with %, its status, and the breach of a FINAL value (ADR-0005). */
function Indicator({
  label,
  value,
  pct,
  status,
  breach,
  unit,
}: {
  label: string;
  value: string | null;
  pct: string | null;
  status: Status;
  breach: boolean | null;
  unit: string;
}) {
  return (
    <div className="flex items-baseline justify-between gap-3 border-b border-line py-2 last:border-b-0">
      <dt className="text-[13.5px] text-ink-2">{label}</dt>
      <dd className="m-0 flex flex-wrap items-center justify-end gap-2 text-[13.5px] text-ink">
        {value !== null ? (
          <span className="tabular-nums">
            {signed(value, unit)}
            {pct !== null ? <span className="text-ink-2">{` · ${pct}%`}</span> : null}
          </span>
        ) : null}
        <Badge tone={STATUS[status].tone}>{STATUS[status].label}</Badge>
        {breach === true ? <Badge tone="danger">Beyond tolerance</Badge> : breach === false ? <Badge tone="success">Within tolerance</Badge> : null}
      </dd>
    </div>
  );
}

/**
 * Reconciliation of a released work order (doc 02, ADR-0005): T against reported pieces, GYV / PvS / UMV with their
 * status, why it is not final yet, what is missing, and the breach case. The planner or inventory control recalculates
 * on demand; the WO close does it by itself.
 */
export function ReconciliationCard({ workOrderId, uomCode }: { workOrderId: string; uomCode: string }) {
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('recon.case.view') || permissions.includes('planning.wo.view');
  const canRun = permissions.includes('recon.result.create');
  const client = useQueryClient();
  const [busy, setBusy] = React.useState(false);
  const [problem, setProblem] = React.useState<string | null>(null);
  const result = useQuery({
    queryKey: ['master', 'recon.wo_results', workOrderId],
    queryFn: async ({ signal }) => {
      // the newest version, not the newest timestamp: concurrent writers stamp the transaction start (Codex on #109)
      const qs = queryString({ filters: { workOrderId }, search: '', sort: [{ id: 'versionNo', desc: true }], page: 1, pageSize: 1 });
      const page = (await call(() =>
        api.GET('/query/{resource}', { params: { path: { resource: 'recon.wo_results' } }, querySerializer: () => qs, signal }),
      )) as { data: WorkOrderResult[] };
      return page.data[0] ?? null;
    },
    enabled: canView,
  });
  if (!canView) return null;
  const r = result.data;
  const reconcile = async () => {
    setBusy(true);
    setProblem(null);
    try {
      await call(() => api.POST('/traceability/work-orders/{order}/actions/reconcile', { params: { path: { order: workOrderId } } }));
      await client.invalidateQueries({ queryKey: ['master', 'recon.wo_results', workOrderId] });
    } catch (e) {
      setProblem(failureMessage(e, 'The work order could not be reconciled.'));
    }
    setBusy(false);
  };

  return (
    <Card>
      <CardHeader className="flex flex-row items-center justify-between gap-3">
        <CardTitle>Reconciliation</CardTitle>
        {canRun ? (
          <Button size="sm" disabled={busy} onClick={() => void reconcile()}>
            {busy ? 'Reconciling…' : 'Reconcile now'}
          </Button>
        ) : null}
      </CardHeader>
      <CardContent>
        {problem ? (
          <InlineAlert tone="danger" title="Not reconciled" className="mb-3">
            {problem}
          </InlineAlert>
        ) : null}
        {result.isPending ? (
          <p className="m-0 text-[13.5px] text-ink-2">Loading…</p>
        ) : result.isError ? (
          <p className="m-0 text-[13.5px] text-stat-err">The reconciliation could not be loaded.</p>
        ) : !r ? (
          <p className="m-0 text-[13.5px] text-ink-2">Not reconciled yet. The close of the work order reconciles it.</p>
        ) : (
          <>
            <p className="m-0 mb-2 text-[13px] text-ink-2">
              {`Version ${r.versionNo} · ${r.postings} posting${r.postings === 1 ? '' : 's'} · ${formatMoment(r.calculatedAt)}${r.calculatedByName ? ` · ${r.calculatedByName}` : ''}`}
            </p>
            <dl className="m-0">
              <div className="flex items-baseline justify-between gap-3 border-b border-line py-2">
                <dt className="text-[13.5px] text-ink-2">Theoretical (T) · reported</dt>
                <dd className="m-0 text-[13.5px] text-ink tabular-nums">
                  {`${r.theoreticalQty === null ? '—' : formatQty(r.theoreticalQty, uomCode)} · ${formatQty(r.accountedQty, uomCode)}`}
                </dd>
              </div>
              <Indicator label="GYV (pieces)" value={r.gyv} pct={r.gyvPct} status={r.gyvStatus} breach={r.gyvBreach} unit={uomCode} />
              <Indicator label="PvS (good vs standard)" value={r.pvs} pct={r.pvsPct} status={r.pvsStatus} breach={null} unit={uomCode} />
              <Indicator label="UMV (material)" value={r.umvKg} pct={r.umvPct} status={r.umvStatus} breach={r.umvBreach} unit="KG" />
            </dl>
            {r.notFinalBecause ? <p className="m-0 mt-3 text-[13px] text-ink-2">{`Not final yet: ${r.notFinalBecause}.`}</p> : null}
            {r.missing ? <p className="m-0 mt-2 text-[13px] text-ink-2">{`Not calculable without: ${r.missing}.`}</p> : null}
            {r.caseCode ? (
              <InlineAlert tone="warning" title={`Case ${r.caseCode} is open`} className="mt-3">
                A final value is beyond its tolerance. The case is explained and closed in Reconciliation Cases.
              </InlineAlert>
            ) : null}
          </>
        )}
      </CardContent>
    </Card>
  );
}
