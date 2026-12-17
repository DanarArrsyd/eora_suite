'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import { EnterprisePage } from '@eora/features/patterns';
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  ErrorState,
  Field,
  InlineAlert,
  LoadingState,
  PermissionDeniedState,
  Select,
  Textarea,
} from '@eora/ui';
import { MasterScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryString } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { when } from '@/modules/master/version-ui';
import { useSelfApproval } from '@/modules/admin/self-approval';

type CaseStatus = 'REQUIRED' | 'EXPLAINED' | 'CLOSED';
type CaseType = 'UNMEASURED_CONSUMPTION' | 'OVER_REPORT' | 'VARIANCE_BREACH';

/** `recon.cases` (M5 steps 7–9b, D-145 C-1). */
type CaseRow = {
  id: string;
  code: string;
  version: number;
  caseType: CaseType;
  status: CaseStatus;
  plantId: string;
  plantCode: string;
  workOrderId: string;
  workOrderCode: string;
  itemCode: string;
  runCode: string | null;
  documentCode: string | null;
  summary: string;
  openedByName: string | null;
  openedAt: string;
  resolutionType: string | null;
  explanation: string | null;
  evidence: string | null;
  adjustmentDocumentCode: string | null;
  explainedById: string | null;
  explainedByName: string | null;
  explainedAt: string | null;
  decidedByName: string | null;
  decidedAt: string | null;
  rejectReason: string | null;
};

export const CASE_TYPES: Record<CaseType, string> = {
  UNMEASURED_CONSUMPTION: 'Unmeasured consumption',
  OVER_REPORT: 'Over-reported output',
  VARIANCE_BREACH: 'Variance beyond tolerance',
};
const STATUS: Record<CaseStatus, { label: string; tone: 'warning' | 'info' | 'success' }> = {
  REQUIRED: { label: 'Explanation required', tone: 'warning' },
  EXPLAINED: { label: 'Waiting for decision', tone: 'info' },
  CLOSED: { label: 'Closed', tone: 'success' },
};
/** doc 16 §7 resolution types usable in M5 (D-145 C-3, C-6). */
const RESOLUTIONS = [
  { value: 'PROCESS_LOSS_EXPLAINED', label: 'Process loss explained (cause and reason code)' },
  { value: 'MEASUREMENT_ERROR', label: 'Measurement error' },
  { value: 'UNREPORTED_OUTPUT', label: 'Output not reported yet (late posting)' },
  { value: 'STANDARD_INCORRECT', label: 'Standard incorrect (profile, yield or weight)' },
  { value: 'ACTUAL_MATERIAL_LOSS_CONFIRMED', label: 'Actual material loss confirmed (with stock adjustment)' },
  { value: 'APPROVED_EXCEPTION', label: 'Approved exception (finality impossible)' },
];
const resolutionLabel = (v: string | null) => RESOLUTIONS.find((r) => r.value === v)?.label ?? v ?? '—';
const badge = (s: CaseStatus) => <Badge tone={STATUS[s]?.tone ?? 'info'}>{STATUS[s]?.label ?? s}</Badge>;

export const RECON_CASES: MasterResource<CaseRow> = {
  id: 'reconciliation-cases',
  resource: 'recon.cases',
  permission: { view: 'recon.case.view', create: 'recon.case.create', label: 'reconciliation cases' },
  noCreate: true,
  title: 'Reconciliation Cases',
  itemLabel: 'cases',
  singular: 'case',
  searchPlaceholder: 'Search case or work order…',
  rowLabel: (r) => `${r.code} ${r.workOrderCode}`,
  openHref: (r) => `/traceability/reconciliation-cases?case=${r.id}`,
  defaultSort: [{ id: 'openedAt', desc: true }],
  filters: [
    PLANT_FILTER,
    {
      key: 'status',
      type: 'multiselect',
      source: 'static',
      label: 'Status',
      options: (Object.keys(STATUS) as CaseStatus[]).map((s) => ({ value: s, label: STATUS[s].label })),
    },
    {
      key: 'caseType',
      type: 'multiselect',
      source: 'static',
      label: 'Type',
      options: (Object.keys(CASE_TYPES) as CaseType[]).map((t) => ({ value: t, label: CASE_TYPES[t] })),
    },
  ],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    { id: 'openedAt', header: 'Opened', lead: true, sortable: true, cell: (r) => when(r.openedAt) },
    { id: 'code', header: 'Case', cell: (r) => <span className="font-mono">{r.code}</span> },
    { id: 'caseType', header: 'Type', sortable: true, cell: (r) => CASE_TYPES[r.caseType] ?? r.caseType },
    { id: 'plantCode', header: 'Plant', cell: (r) => r.plantCode },
    { id: 'workOrderCode', header: 'Work order', cell: (r) => <span className="font-mono">{r.workOrderCode}</span> },
    { id: 'itemCode', header: 'Part no.', cell: (r) => r.itemCode },
    { id: 'summary', header: 'Summary', textCol: true, cell: (r) => r.summary, title: (r) => r.summary },
    { id: 'status', header: 'Status', sortable: true, cell: (r) => badge(r.status) },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Cases are opened by the reconciliation.')),
  update: () => Promise.reject(new Error('A case is explained and decided on its page.')),
  readOnly: () => 'A case is explained and decided on its page.',
};

/** Traceability → Reconciliation Cases: the list, or one case at `?case=`. */
export function ReconCasesScreen() {
  const params = useSearchParams();
  const id = params?.get('case');
  if (id) return <ReconCasePage key={id} id={id} />;
  return <MasterScreen config={RECON_CASES} />;
}

function fieldError(e: unknown, fallback: string): string {
  if (e instanceof ApiError) {
    const errors = (e.problem as { errors?: Record<string, string[]> } | undefined)?.errors;
    const first = errors ? Object.values(errors)[0]?.[0] : undefined;
    if (first) return first;
  }
  return failureMessage(e, fallback);
}

/**
 * One case (D-145 C-1): what was found, the explanation (production leader or planner: resolution type, explanation,
 * evidence as text; a confirmed loss names its posted stock adjustment), and the decision by a second person (close, or
 * send back with the reason).
 */
function ReconCasePage({ id }: { id: string }) {
  const me = useMe();
  // D-167: the Supervisor in single-operator mode decides their own request too
  const selfOk = useSelfApproval();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('recon.case.view');
  const canExplain = permissions.includes('recon.case.create');
  const canDecide = permissions.includes('recon.case.approve');
  const router = useRouter();
  const client = useQueryClient();
  const [resolution, setResolution] = React.useState('');
  const [explanation, setExplanation] = React.useState('');
  const [evidence, setEvidence] = React.useState('');
  const [adjustment, setAdjustment] = React.useState('');
  const [reason, setReason] = React.useState('');
  const [problem, setProblem] = React.useState<string | null>(null);
  const [notice, setNotice] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);

  const query = useQuery({
    queryKey: ['master', 'recon.cases', 'one', id],
    queryFn: async ({ signal }) => {
      const qs = queryString({ filters: { id }, search: '', sort: [{ id: 'openedAt', desc: true }], page: 1, pageSize: 1 });
      const page = (await call(() => api.GET('/query/{resource}', { params: { path: { resource: 'recon.cases' } }, querySerializer: () => qs, signal }))) as {
        data: CaseRow[];
      };
      return page.data[0] ?? null;
    },
    enabled: canView,
    retry: false,
  });
  const c = query.data;
  const needsAdjustment = resolution === 'ACTUAL_MATERIAL_LOSS_CONFIRMED';
  // the case's own lookup of posted stock adjustments: readable by who explains (Codex on #110)
  const adjustments = useQuery({
    queryKey: ['master', 'recon.cases', 'adjustments', id],
    queryFn: async () =>
      (
        (await call(() => api.GET('/traceability/recon-cases/{case}/adjustments', { params: { path: { case: id } } }))) as {
          data: { id: string; code: string; postedAt: string; items: string | null }[];
        }
      ).data,
    enabled: !!c && needsAdjustment,
    retry: false,
  });

  if (me.isPending || (canView && query.isPending)) return <LoadingState title="Loading case" />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState
          title="Reconciliation cases are not available for your roles"
          description="Ask a tenant administrator for a role that reads cases."
        />
      </div>
    );
  }
  if (query.isError || !c) {
    return (
      <div className="p-6 max-md:p-4">
        <ErrorState
          title={query.isError ? 'The case could not be loaded' : 'Case not found'}
          action={<Button onClick={() => router.push('/traceability/reconciliation-cases')}>All cases</Button>}
        />
      </div>
    );
  }
  const own = me.data?.user.id === c.explainedById && !selfOk;
  const act = async (path: 'explain' | 'approve' | 'reject', body: Record<string, unknown>, done: string) => {
    setBusy(true);
    setProblem(null);
    setNotice(null);
    try {
      await call(() =>
        api.POST(`/traceability/recon-cases/{case}/actions/${path}` as '/traceability/recon-cases/{case}/actions/explain', {
          params: { path: { case: c.id } },
          headers: { 'If-Match': `"${c.version}"` },
          body: body as never,
        }),
      );
      await client.invalidateQueries({ queryKey: ['master', 'recon.cases'] });
      setNotice(done);
      setReason('');
    } catch (e) {
      setProblem(fieldError(e, 'The case could not be changed.'));
    }
    setBusy(false);
  };
  const explain = () => {
    if (!resolution) return setProblem('Choose the resolution.');
    if (explanation.trim().length < 3) return setProblem('Explain what happened.');
    if (needsAdjustment && !adjustment) return setProblem('Choose the posted stock adjustment that wrote the loss off.');
    void act(
      'explain',
      {
        resolutionType: resolution,
        explanation: explanation.trim(),
        evidence: evidence.trim() || null,
        adjustmentDocumentId: needsAdjustment ? adjustment : null,
      },
      'Explained. A second person decides it now.',
    );
  };

  const facts: { label: string; value: React.ReactNode }[] = [
    { label: 'Type', value: CASE_TYPES[c.caseType] ?? c.caseType },
    { label: 'Status', value: badge(c.status) },
    { label: 'Work order', value: <span className="font-mono">{`${c.workOrderCode} · ${c.itemCode}`}</span> },
    ...(c.documentCode ? [{ label: 'Posting', value: <span className="font-mono">{`${c.documentCode}${c.runCode ? ` · ${c.runCode}` : ''}`}</span> }] : []),
    { label: 'Opened', value: `${when(c.openedAt)}${c.openedByName ? ` · ${c.openedByName}` : ''}` },
  ];

  return (
    <EnterprisePage
      title={`Case ${c.code}`}
      description={CASE_TYPES[c.caseType] ?? 'Reconciliation case'}
      actions={
        <Button onClick={() => router.push('/traceability/reconciliation-cases')}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          All cases
        </Button>
      }
    >
      {notice ? (
        <InlineAlert tone="success" title="Saved" className="mb-4">
          {notice}
        </InlineAlert>
      ) : null}
      {problem ? (
        <InlineAlert tone="danger" title="Not saved" className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_340px] gap-4 max-lg:grid-cols-1">
        <div className="flex flex-col gap-4">
          <Card>
            <CardHeader>
              <CardTitle>What was found</CardTitle>
            </CardHeader>
            <CardContent>
              <p className="m-0 text-[13.5px] text-ink">{c.summary}</p>
              <p className="m-0 mt-2 text-[13px] text-ink-2">
                A variance is not a loss: it becomes one only when the explanation proves it and a stock adjustment writes it off.
              </p>
            </CardContent>
          </Card>

          {c.status !== 'REQUIRED' ? (
            <Card>
              <CardHeader>
                <CardTitle>Explanation</CardTitle>
              </CardHeader>
              <CardContent>
                <dl className="m-0 grid grid-cols-1 gap-y-1 text-[13.5px]">
                  <dt className="text-ink-2">Resolution</dt>
                  <dd className="m-0 text-ink">{resolutionLabel(c.resolutionType)}</dd>
                  <dt className="mt-2 text-ink-2">What happened</dt>
                  <dd className="m-0 whitespace-pre-wrap text-ink">{c.explanation}</dd>
                  {c.evidence ? (
                    <>
                      <dt className="mt-2 text-ink-2">Evidence</dt>
                      <dd className="m-0 whitespace-pre-wrap text-ink">{c.evidence}</dd>
                    </>
                  ) : null}
                  {c.adjustmentDocumentCode ? (
                    <>
                      <dt className="mt-2 text-ink-2">Stock adjustment</dt>
                      <dd className="m-0 font-mono text-ink">{c.adjustmentDocumentCode}</dd>
                    </>
                  ) : null}
                  <dt className="mt-2 text-ink-2">Explained by</dt>
                  <dd className="m-0 text-ink">{`${c.explainedByName ?? '—'}${c.explainedAt ? ` · ${when(c.explainedAt)}` : ''}`}</dd>
                  {c.status === 'CLOSED' ? (
                    <>
                      <dt className="mt-2 text-ink-2">Closed by</dt>
                      <dd className="m-0 text-ink">{`${c.decidedByName ?? '—'}${c.decidedAt ? ` · ${when(c.decidedAt)}` : ''}`}</dd>
                    </>
                  ) : null}
                </dl>
              </CardContent>
            </Card>
          ) : null}

          {c.status === 'REQUIRED' && canExplain ? (
            <Card>
              <CardHeader>
                <CardTitle>Explain the case</CardTitle>
              </CardHeader>
              <CardContent>
                {c.rejectReason ? (
                  <InlineAlert tone="warning" title="Sent back" className="mb-4">
                    {c.rejectReason}
                  </InlineAlert>
                ) : null}
                <form
                  aria-label="Explain the case"
                  className="grid grid-cols-1 gap-4"
                  onSubmit={(e) => {
                    e.preventDefault();
                    explain();
                  }}
                >
                  <Field label="Resolution" required>
                    {(control) => (
                      <Select
                        {...control}
                        value={resolution}
                        onValueChange={setResolution}
                        placeholder="Choose"
                        options={c.caseType === 'UNMEASURED_CONSUMPTION' ? RESOLUTIONS.filter((r) => r.value === 'APPROVED_EXCEPTION') : RESOLUTIONS}
                      />
                    )}
                  </Field>
                  {needsAdjustment ? (
                    <Field
                      label="Stock adjustment"
                      required
                      hint="The posted adjustment of this plant that wrote the loss off."
                      error={adjustments.isError ? 'The adjustments could not be loaded.' : undefined}
                    >
                      {(control) => (
                        <Select
                          {...control}
                          value={adjustment}
                          onValueChange={setAdjustment}
                          placeholder={adjustments.isPending ? 'Loading…' : 'Choose the adjustment'}
                          options={(adjustments.data ?? []).map((a) => ({ value: a.id, label: `${a.code}${a.items ? ` · ${a.items}` : ''}` }))}
                        />
                      )}
                    </Field>
                  ) : null}
                  <Field label="What happened" required>
                    {(control) => <Textarea {...control} rows={4} maxLength={2000} value={explanation} onChange={(e) => setExplanation(e.target.value)} />}
                  </Field>
                  <Field label="Evidence" hint="Measurements, scale, counts, document numbers.">
                    {(control) => <Textarea {...control} rows={3} maxLength={2000} value={evidence} onChange={(e) => setEvidence(e.target.value)} />}
                  </Field>
                  <div className="flex justify-end">
                    <Button type="submit" variant="primary" disabled={busy}>
                      Send for decision
                    </Button>
                  </div>
                </form>
              </CardContent>
            </Card>
          ) : null}

          {c.status === 'EXPLAINED' && canDecide ? (
            <Card>
              <CardHeader>
                <CardTitle>Decision</CardTitle>
              </CardHeader>
              <CardContent>
                {own ? (
                  <p className="m-0 text-[13.5px] text-ink-2">You explained this case: a second person decides it.</p>
                ) : (
                  <div className="grid grid-cols-1 gap-4">
                    <Field label="Reason to send it back" hint="Needed only to send it back.">
                      {(control) => <Textarea {...control} rows={2} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />}
                    </Field>
                    <div className="flex justify-end gap-2">
                      <Button
                        disabled={busy}
                        onClick={() =>
                          reason.trim().length < 3
                            ? setProblem('Say why it goes back.')
                            : void act('reject', { reason: reason.trim() }, 'Sent back to be explained again.')
                        }
                      >
                        Send back
                      </Button>
                      <Button variant="primary" disabled={busy} onClick={() => void act('approve', {}, 'Case closed.')}>
                        Close case
                      </Button>
                    </div>
                  </div>
                )}
              </CardContent>
            </Card>
          ) : null}
        </div>
        <Card>
          <CardHeader>
            <CardTitle>Case</CardTitle>
          </CardHeader>
          <CardContent>
            <dl className="m-0 grid grid-cols-1 gap-y-1 text-[13.5px]">
              {facts.map((f) => (
                <React.Fragment key={f.label}>
                  <dt className="mt-2 text-ink-2 first:mt-0">{f.label}</dt>
                  <dd className="m-0 text-ink">{f.value}</dd>
                </React.Fragment>
              ))}
            </dl>
          </CardContent>
        </Card>
      </div>
    </EnterprisePage>
  );
}
