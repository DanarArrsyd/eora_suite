'use client';

import * as React from 'react';
import { ChevronDown, Download, FileSpreadsheet, FileText, Printer } from 'lucide-react';
import { Button, DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger, useText } from '@eora/ui';
import { useFeedback } from '../feedback';
import type { ExportFormat, ExportQuery, ExportSource } from './types';
import { patternsText } from '../text';

type Props = {
  resource: string;
  source: ExportSource;
  filtersApplied: number;
  /** The table's current filters, search and sort, replayed by the export. */
  query?: ExportQuery;
  /** Formats the server can produce (default Excel and PDF; live lists export Excel only until PDF templates exist). */
  formats?: readonly ExportFormat[];
  /** Missing export permission: menu stays visible with the reason. */ disabledReason?: string;
};

/** EoraExportMenu — Excel / PDF from the same query scope as the table; large exports run as jobs and notify via the bell. */
export function ExportMenu({ resource, source, filtersApplied, query, formats = ['xlsx', 'pdf'], disabledReason }: Props) {
  const tx = useText(patternsText);
  const notify = useFeedback();
  const run = async (format: ExportFormat) => {
    try {
      const { jobId } = await source.queue(format, { resource, filtersApplied, query });
      notify({
        tone: 'success',
        title: tx.exportQueued(format === 'xlsx' ? 'Excel' : 'PDF'),
        description: source.isMock ? tx.exportMock(jobId) : tx.exportNote,
      });
    } catch (e) {
      notify({
        tone: 'danger',
        title: tx.exportNotQueued,
        description: e instanceof Error && e.message ? e.message : tx.nothingExported,
      });
    }
  };
  return (
    <DropdownMenu modal={false}>
      <DropdownMenuTrigger asChild>
        <Button aria-label={tx.export}>
          <Download aria-hidden="true" />
          <span className="max-md:hidden">{tx.export}</span>
          <ChevronDown aria-hidden="true" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent className="w-72">
        {formats.map((f) => (
          <DropdownMenuItem
            key={f}
            aria-disabled={disabledReason ? true : undefined}
            onSelect={(e) => {
              if (disabledReason) e.preventDefault();
              else void run(f);
            }}
            className={disabledReason ? 'cursor-not-allowed text-ink-2' : undefined}
          >
            {f === 'xlsx' ? <FileSpreadsheet aria-hidden="true" /> : <FileText aria-hidden="true" />}
            {tx.withCurrentFilters(f === 'xlsx' ? 'Excel (.xlsx)' : 'PDF')}
          </DropdownMenuItem>
        ))}
        <DropdownMenuItem onSelect={() => window.print()}>
          <Printer aria-hidden="true" />
          {tx.print}
        </DropdownMenuItem>
        <DropdownMenuSeparator />
        <p className="m-0 px-3 py-1.5 text-xs text-ink-2">{disabledReason ?? tx.exportScope}</p>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
