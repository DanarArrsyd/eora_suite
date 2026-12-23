import type { EoraColumn } from '@eora/features/patterns';

/** What a list says about a part beside its code and name (D-171, doc 57 §3), as every query resource names it. */
export type PartIdentity = { partNo?: string | null; customerCodes?: string | null; spec?: string | null };

/** The customer's part number and the material of the BOM in force: the same two columns in every engineering list. */
export const partColumns = <T extends PartIdentity>(
  headers: { partNo: string; spec: string } = { partNo: 'Part no.', spec: 'Material spec' },
): EoraColumn<T>[] => [
  { id: 'partNo', header: headers.partNo, cell: (r) => (r.partNo ? <span className="font-mono">{r.partNo}</span> : '—') },
  { id: 'spec', header: headers.spec, textCol: true, cell: (r) => r.spec ?? '—', title: (r) => r.spec ?? undefined },
];
