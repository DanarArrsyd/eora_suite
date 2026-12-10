'use client';

import * as React from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { ImagePlus, Trash2 } from 'lucide-react';
import { api, call, failureMessage, useMe } from '@eora/features/auth';
import { Button, InlineAlert } from '@eora/ui';

/*
 * Company logo for printed documents (D-150): shown on the company's page; those who maintain the organisation
 * upload a PNG or JPEG (≤ 2 MB) — the server trims, scales and re-encodes it — or remove it. The logo heads every PDF
 * of the company's plants (SPK first).
 */

type Company = { id: string; version: number; hasLogo?: boolean; logoUpdatedAt?: string | null };

export function CompanyLogoField({ company }: { company: Company }) {
  const me = useMe();
  const client = useQueryClient();
  const input = React.useRef<HTMLInputElement>(null);
  const [version, setVersion] = React.useState(company.version);
  const [hasLogo, setHasLogo] = React.useState(Boolean(company.hasLogo));
  const [stamp, setStamp] = React.useState(company.logoUpdatedAt ?? '');
  const [busy, setBusy] = React.useState(false);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [notice, setNotice] = React.useState<string | null>(null);
  const canEdit = (me.data?.permissions ?? []).includes('master.org.create');

  const done = async (res: { data: Company }, message: string) => {
    setVersion(res.data.version);
    setHasLogo(Boolean(res.data.hasLogo));
    setStamp(res.data.logoUpdatedAt ?? '');
    setNotice(message);
    await client.invalidateQueries({ queryKey: ['master'] });
  };
  const upload = async (file: File) => {
    setBusy(true);
    setProblem(null);
    setNotice(null);
    try {
      const body = new FormData();
      body.append('logo', file);
      const res = (await call(() =>
        api.PUT('/core/companies/{company}/logo', {
          params: { path: { company: company.id } },
          headers: { 'If-Match': `"${version}"` },
          body: body as never,
          bodySerializer: (b: unknown) => b as FormData,
        }),
      )) as unknown as { data: Company };
      await done(res, 'Logo saved. It now heads the PDFs of this company.');
    } catch (error) {
      setProblem(failureMessage(error));
    } finally {
      setBusy(false);
      if (input.current) input.current.value = '';
    }
  };
  const remove = async () => {
    setBusy(true);
    setProblem(null);
    setNotice(null);
    try {
      const res = (await call(() =>
        api.DELETE('/core/companies/{company}/logo', { params: { path: { company: company.id } }, headers: { 'If-Match': `"${version}"` } }),
      )) as unknown as { data: Company };
      await done(res, 'Logo removed. PDFs show the company name instead.');
    } catch (error) {
      setProblem(failureMessage(error));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="flex flex-col gap-2">
      {hasLogo ? (
        // eslint-disable-next-line @next/next/no-img-element -- a same-origin API image behind the session, not a static asset
        <img
          src={`/api/v1/core/companies/${company.id}/logo?v=${encodeURIComponent(stamp)}`}
          alt="Company logo"
          className="max-h-16 max-w-[260px] rounded border border-line bg-white object-contain p-1"
        />
      ) : (
        <span className="text-ink-2">No logo: PDFs show the company name.</span>
      )}
      {canEdit ? (
        <div className="flex flex-wrap gap-2">
          <input
            ref={input}
            type="file"
            accept="image/png,image/jpeg"
            className="sr-only"
            aria-label="Choose a logo image"
            onChange={(e) => {
              const file = e.target.files?.[0];
              if (file) void upload(file);
            }}
          />
          <Button size="sm" disabled={busy} onClick={() => input.current?.click()}>
            <ImagePlus aria-hidden="true" className="size-4" />
            {busy ? 'Saving…' : hasLogo ? 'Replace logo' : 'Upload logo'}
          </Button>
          {hasLogo ? (
            <Button size="sm" variant="danger-outline" disabled={busy} onClick={() => void remove()}>
              <Trash2 aria-hidden="true" className="size-4" />
              Remove
            </Button>
          ) : null}
        </div>
      ) : null}
      <span className="text-xs text-ink-2">PNG or JPEG, up to 2 MB. Margins are trimmed and the image is scaled for print.</span>
      {notice ? <InlineAlert tone="success" title={notice} /> : null}
      {problem ? (
        <InlineAlert tone="danger" title="Logo not saved">
          {problem}
        </InlineAlert>
      ) : null}
    </div>
  );
}
