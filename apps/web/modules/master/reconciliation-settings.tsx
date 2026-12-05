'use client';

import * as React from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, call, failureMessage, useMe } from '@eora/features/auth';
import { EnterprisePage } from '@eora/features/patterns';
import { Button, Card, CardContent, ErrorState, Field, InlineAlert, Input, LoadingState, PermissionDeniedState } from '@eora/ui';

type Settings = { gyvAbsPcs: string | null; gyvPct: string | null; umvAbsKg: string | null; umvPct: string | null; scaleResolutionKg: string; version: number };
type Form = { gyvAbsPcs: string; gyvPct: string; umvAbsKg: string; umvPct: string; scaleResolutionKg: string };

const NUMBER = /^\d+(\.\d+)?$/;

/**
 * Master Data → Reconciliation Settings (M5 step 9a, D-144 B-3/B-4, D-145 C-4): the tenant's default tolerance for
 * the work order result (GYV pieces AND %, UMV kg AND %; both empty = strict default) and the scale resolution behind
 * the UMV measurement floor. A planner may set a tighter or wider tolerance per item on Planning Parameters.
 */
export function ReconciliationSettingsScreen() {
  const me = useMe();
  const can = (me.data?.permissions ?? []).includes('recon.settings.create');
  const client = useQueryClient();
  const settings = useQuery({
    queryKey: ['recon-settings'],
    queryFn: async () => ((await call(() => api.GET('/traceability/recon-settings'))) as { data: Settings }).data,
    enabled: can,
    // a failure is shown with Try again at once, not hidden behind retries
    retry: false,
  });
  const [edited, setForm] = React.useState<Form | null>(null);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [notice, setNotice] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);
  const s = settings.data;
  // the form starts from the saved values until the controller changes a field
  const form =
    edited ??
    (s
      ? { gyvAbsPcs: s.gyvAbsPcs ?? '', gyvPct: s.gyvPct ?? '', umvAbsKg: s.umvAbsKg ?? '', umvPct: s.umvPct ?? '', scaleResolutionKg: s.scaleResolutionKg }
      : null);

  if (me.isPending || (can && settings.isPending)) return <LoadingState title="Loading reconciliation settings" />;
  if (can && settings.isError) {
    return (
      <div className="p-6 max-md:p-4">
        <ErrorState
          title="The reconciliation settings could not be loaded"
          description={failureMessage(settings.error, 'Try again in a moment.')}
          action={<Button onClick={() => void settings.refetch()}>Try again</Button>}
        />
      </div>
    );
  }
  if (!can || !form || !s) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title="Reconciliation settings are kept by the controller" description="Ask a tenant administrator for the controller role." />
      </div>
    );
  }
  const set = (key: keyof Form) => (e: React.ChangeEvent<HTMLInputElement>) => setForm({ ...form, [key]: e.target.value.trim() });
  const check = (): string | null => {
    for (const [abs, pct, name] of [
      ['gyvAbsPcs', 'gyvPct', 'GYV'],
      ['umvAbsKg', 'umvPct', 'UMV'],
    ] as const) {
      if (!form[abs] !== !form[pct]) return `${name}: give both the amount and the percentage, or leave both empty (strict default).`;
      if ((form[abs] && !NUMBER.test(form[abs])) || (form[pct] && !NUMBER.test(form[pct]))) return `${name}: enter numbers.`;
    }
    if (form.gyvAbsPcs && !/^\d+$/.test(form.gyvAbsPcs)) return 'GYV: the amount is a whole number of pieces.';
    if (!NUMBER.test(form.scaleResolutionKg) || Number(form.scaleResolutionKg) <= 0) return 'Scale resolution: enter a weight above 0 kg.';
    return null;
  };
  const save = async () => {
    const why = check();
    setProblem(why);
    setNotice(null);
    if (why) return;
    setBusy(true);
    try {
      const saved = (await call(() =>
        api.PUT('/traceability/recon-settings', {
          headers: { 'If-Match': `"${s.version}"` },
          body: {
            gyvAbsPcs: form.gyvAbsPcs === '' ? null : Number(form.gyvAbsPcs),
            gyvPct: form.gyvPct || null,
            umvAbsKg: form.umvAbsKg || null,
            umvPct: form.umvPct || null,
            scaleResolutionKg: form.scaleResolutionKg,
          },
        }),
      )) as { data: Settings };
      client.setQueryData(['recon-settings'], saved.data);
      setNotice('Saved. Work orders reconciled from now on use these values.');
    } catch (e) {
      setProblem(failureMessage(e, 'The settings could not be saved.'));
    }
    setBusy(false);
  };

  return (
    <EnterprisePage title="Reconciliation Settings" description="Default tolerance for work order variance and the scale resolution.">
      {notice ? (
        <InlineAlert tone="success" title="Settings saved" className="mb-4">
          {notice}
        </InlineAlert>
      ) : null}
      {problem ? (
        <InlineAlert tone="danger" title="Not saved" className="mb-4">
          {problem}
        </InlineAlert>
      ) : null}
      <Card>
        <CardContent className="pt-5">
          <p className="m-0 mb-4 text-[13.5px] text-ink-2">
            A final variance beyond the amount <strong className="font-semibold text-ink">and</strong> the percentage opens a case. Both empty: the strict
            default — any piece, or any material beyond the scales&apos; floor. Planning Parameters can set another tolerance per item.
          </p>
          <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
            <Field label="GYV tolerance (pcs)" hint="Pieces the consumed material should yield but nobody reported.">
              {(control) => <Input {...control} inputMode="numeric" className="tabular-nums" value={form.gyvAbsPcs} onChange={set('gyvAbsPcs')} />}
            </Field>
            <Field label="GYV tolerance (%)">
              {(control) => <Input {...control} inputMode="decimal" className="tabular-nums" value={form.gyvPct} onChange={set('gyvPct')} />}
            </Field>
            <Field label="UMV tolerance (kg)" hint="Material mass not explained by pieces and weighed scrap.">
              {(control) => <Input {...control} inputMode="decimal" className="tabular-nums" value={form.umvAbsKg} onChange={set('umvAbsKg')} />}
            </Field>
            <Field label="UMV tolerance (%)">
              {(control) => <Input {...control} inputMode="decimal" className="tabular-nums" value={form.umvPct} onChange={set('umvPct')} />}
            </Field>
            <Field label="Scale resolution (kg)" required hint="The smallest step the scales show; times the number of weighings, it is the UMV floor.">
              {(control) => (
                <Input {...control} inputMode="decimal" className="tabular-nums" value={form.scaleResolutionKg} onChange={set('scaleResolutionKg')} />
              )}
            </Field>
          </div>
          <div className="mt-5 flex justify-end">
            <Button variant="primary" disabled={busy} onClick={() => void save()}>
              {busy ? 'Saving…' : 'Save settings'}
            </Button>
          </div>
        </CardContent>
      </Card>
    </EnterprisePage>
  );
}
