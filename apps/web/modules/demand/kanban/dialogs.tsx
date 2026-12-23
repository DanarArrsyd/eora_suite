import * as React from 'react';
import { useQuery } from '@tanstack/react-query';
import { Button, Field, InlineAlert, Input, Modal, ModalBody, ModalContent, ModalFooter, Select, Textarea, useText } from '@eora/ui';
import { queryAll } from '@/modules/master/source';
import { demandText } from '../text';
import { samePo, type Row } from './model';
import { matchPaste, parseKanban, type Match, type PastePart } from './paste';

export type CustomerPart = PastePart & { customerId: string; customerCode: string; itemId: string };
type CustomerOption = { value: string; label: string };

function useCustomerParts(customerId: string) {
  return useQuery({
    queryKey: ['master', 'picker', 'customerParts', customerId, 'kanban'],
    queryFn: ({ signal }) => queryAll<CustomerPart>('core.customer_items', { customerId, status: 'ACTIVE', current: 'true' }, signal),
    enabled: !!customerId,
    staleTime: 30_000,
  });
}

/** A part of the customer as a new row: nothing is stored until the table is saved. */
export const newRow = (part: CustomerPart, po: string, poLine: string): Row => ({
  key: `new:${part.id}:${po.toUpperCase()}:${poLine.toUpperCase()}`,
  lineId: null,
  customerId: part.customerId,
  customerCode: part.customerCode,
  customerItemId: part.id,
  customerPartNo: part.code,
  itemId: part.itemId,
  itemCode: part.itemCode,
  itemName: part.itemName,
  spec: null,
  // finished parts are counted in pieces; the server checks the unit of the part
  uomCode: 'PCS',
  uomDecimals: 0,
  customerPoNo: po,
  customerPoLine: poLine,
  byDate: {},
});

function CustomerField({ value, onChange, customers }: { value: string; onChange: (v: string) => void; customers: readonly CustomerOption[] }) {
  const tx = useText(demandText);
  return (
    <Field label={tx.customer} required>
      {(control) => <Select {...control} value={value} onValueChange={onChange} placeholder={tx.chooseCustomer} options={customers} />}
    </Field>
  );
}

type DialogProps = { open: boolean; onOpenChange: (open: boolean) => void; customer: string; customers: readonly CustomerOption[]; rows: readonly Row[] };

/** Adds one part with its customer PO (R-7): asked once, later kanban use the same row. */
export function AddPartDialog({ open, onOpenChange, onAdd, ...props }: DialogProps & { onAdd: (row: Row) => void }) {
  const tx = useText(demandText);
  return (
    <Modal open={open} onOpenChange={onOpenChange}>
      <ModalContent title={tx.addPart} closeLabel={tx.close}>
        {open ? <AddPartForm {...props} onCancel={() => onOpenChange(false)} onAdd={onAdd} /> : null}
      </ModalContent>
    </Modal>
  );
}

function AddPartForm({
  customer,
  customers,
  rows,
  onCancel,
  onAdd,
}: Omit<DialogProps, 'open' | 'onOpenChange'> & { onCancel: () => void; onAdd: (row: Row) => void }) {
  const tx = useText(demandText);
  const [customerId, setCustomerId] = React.useState(customer);
  const [partId, setPartId] = React.useState('');
  const [po, setPo] = React.useState('');
  const [poLine, setPoLine] = React.useState('');
  const [tried, setTried] = React.useState(false);
  const parts = useCustomerParts(customerId);
  const part = parts.data?.find((p) => p.id === partId);
  const listed = !!part && rows.some((r) => r.customerItemId === part.id && samePo(r.customerPoNo, po) && (!poLine.trim() || samePo(r.customerPoLine, poLine)));
  const add = () => {
    setTried(true);
    if (part && po.trim() && !listed) onAdd(newRow(part, po.trim(), poLine.trim()));
  };
  return (
    <>
      <ModalBody className="flex flex-col gap-4">
        <CustomerField
          value={customerId}
          onChange={(v) => {
            setCustomerId(v);
            setPartId('');
          }}
          customers={customers}
        />
        <Field label={tx.part} required error={parts.isError ? tx.partsNotLoaded : tried && !part ? tx.choosePart : undefined}>
          {(control) => (
            <Select
              {...control}
              value={partId}
              onValueChange={setPartId}
              disabled={!customerId}
              placeholder={customerId && parts.isPending ? tx.loadingDots : tx.choosePart}
              options={(parts.data ?? []).map((p) => ({ value: p.id, label: `${p.itemName} · ${p.code} · ${p.itemCode}` }))}
            />
          )}
        </Field>
        <Field label={tx.poNumber} required hint={tx.poHint} error={listed ? tx.alreadyListed : tried && !po.trim() ? tx.enterPo : undefined}>
          {(control) => <Input {...control} value={po} maxLength={40} onChange={(e) => setPo(e.target.value)} />}
        </Field>
        <Field label={tx.poLineOptional} hint={tx.poLineOptionalHint}>
          {(control) => <Input {...control} value={poLine} maxLength={20} onChange={(e) => setPoLine(e.target.value)} />}
        </Field>
      </ModalBody>
      <ModalFooter>
        <Button onClick={onCancel}>{tx.cancel}</Button>
        <Button variant="primary" onClick={add}>
          {tx.addPart}
        </Button>
      </ModalFooter>
    </>
  );
}

export type PastedChange = { row: Row; changes: Record<string, string> };

/** Pasted cells with a preview; they become unsaved edits of the table, saved together or not at all. */
export function PasteDialog({
  open,
  onOpenChange,
  initial,
  onUse,
  ...props
}: DialogProps & { month: string; today: string; initial: string; onUse: (changes: PastedChange[]) => void }) {
  const tx = useText(demandText);
  return (
    <Modal open={open} onOpenChange={onOpenChange}>
      <ModalContent title={tx.pasteExcel} closeLabel={tx.close} size="lg">
        {open ? <PasteForm {...props} initial={initial} onCancel={() => onOpenChange(false)} onUse={onUse} /> : null}
      </ModalContent>
    </Modal>
  );
}

function PasteForm({
  customer,
  customers,
  rows,
  month,
  today,
  initial,
  onCancel,
  onUse,
}: Omit<DialogProps, 'open' | 'onOpenChange'> & {
  month: string;
  today: string;
  initial: string;
  onCancel: () => void;
  onUse: (changes: PastedChange[]) => void;
}) {
  const tx = useText(demandText);
  const [customerId, setCustomerId] = React.useState(customer);
  const [text, setText] = React.useState(initial);
  const [po, setPo] = React.useState('');
  const parts = useCustomerParts(customerId);
  const pasted = React.useMemo(() => parseKanban(text, month), [text, month]);
  const matches = React.useMemo(
    () =>
      parts.data && !pasted.problem
        ? matchPaste(
            pasted,
            parts.data,
            rows.map((r) => ({
              key: r.key,
              customerItemId: r.customerItemId,
              po: r.customerPoNo,
              days: Object.fromEntries(Object.values(r.byDate).map((d) => [d.date, d.qty])),
            })),
            po,
            today,
          )
        : [],
    [pasted, parts.data, rows, po, today],
  );
  const refused = matches.filter((m) => m.issue).length;
  const changing = matches.filter((m) => !m.issue && Object.keys(m.changes).length);
  const untouched = matches.reduce((n, m) => n + m.untouched.length, 0);
  const past = matches.reduce((n, m) => n + m.past.length, 0);
  // every pasted day from today on, also one equal to what is stored: it takes back an unsaved edit typed before
  const use = () =>
    onUse(
      matches
        .filter((m) => m.target || Object.keys(m.changes).length)
        .map((m) => ({
          row:
            rows.find((r) => r.key === m.target) ??
            newRow(
              parts.data!.find((p) => p.id === m.part!.id)!,
              m.po,
              '',
            ),
          changes: Object.fromEntries(Object.entries(m.row.cells).filter(([date]) => date >= today)),
        })),
    );
  return (
    <>
      <ModalBody className="flex flex-col gap-4">
        <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
          <CustomerField value={customerId} onChange={setCustomerId} customers={customers} />
          <Field label={tx.pastePo} hint={tx.pastePoHint}>
            {(control) => <Input {...control} value={po} maxLength={40} onChange={(e) => setPo(e.target.value)} />}
          </Field>
        </div>
        <Field label={tx.pasteArea} hint={tx.pasteHint} error={pasted.problem && pasted.problem !== 'empty' ? tx.pasteProblems[pasted.problem] : undefined}>
          {(control) => (
            <Textarea
              {...control}
              rows={4}
              wrap="off"
              spellCheck={false}
              className="font-mono text-xs"
              value={text}
              onChange={(e) => setText(e.target.value)}
            />
          )}
        </Field>
        {parts.isError ? <InlineAlert tone="danger" title={tx.partsNotLoaded} /> : null}
        {refused ? <InlineAlert tone="danger" title={tx.pasteBlocked(refused)} /> : null}
        {untouched ? <InlineAlert tone="warning" title={tx.pasteUntouched(untouched)} /> : null}
        {past ? <InlineAlert title={tx.pastePast(past)} /> : null}
        {matches.length ? <Preview matches={matches} /> : null}
      </ModalBody>
      <ModalFooter>
        <Button onClick={onCancel}>{tx.cancel}</Button>
        <Button variant="primary" disabled={refused > 0 || changing.length === 0} onClick={use}>
          {tx.pasteUse}
        </Button>
      </ModalFooter>
    </>
  );
}

function Preview({ matches }: { matches: readonly Match[] }) {
  const tx = useText(demandText);
  // refused rows first: they are what has to be corrected
  const sorted = [...matches].sort((a, b) => Number(!!b.issue) - Number(!!a.issue) || a.row.line - b.row.line);
  const head = 'sticky top-0 bg-subtle px-3 py-2 text-left text-xs font-semibold whitespace-nowrap text-ink-2';
  return (
    <div
      tabIndex={0}
      role="region"
      aria-label={tx.pasteResult}
      className="max-h-64 overflow-auto rounded-md border border-line focus-visible:outline-2 focus-visible:outline-ring"
    >
      <table className="w-full border-collapse text-[12.5px]" aria-label={tx.pasteResult}>
        <thead>
          <tr>
            {[tx.pasteLine, tx.partName, tx.partNo, tx.poNo, tx.pasteStatus].map((h) => (
              <th key={h} scope="col" className={head}>
                {h}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {sorted.map((m) => {
            const changes = Object.keys(m.changes).length;
            return (
              <tr key={m.row.line} className="border-t border-line">
                <td className="px-3 py-1.5 tabular-nums">{m.row.line}</td>
                <td className="px-3 py-1.5">{m.part?.itemName ?? '—'}</td>
                <td className="px-3 py-1.5 font-mono whitespace-nowrap">{m.row.partNo || m.row.code}</td>
                <td className="px-3 py-1.5 whitespace-nowrap">{m.po ? `${m.po}${m.target ? '' : ` (${tx.pasteNewRow})`}` : '—'}</td>
                <td className={m.issue ? 'px-3 py-1.5 font-medium text-stat-err-fg' : 'px-3 py-1.5'}>
                  {m.issue ? tx.pasteIssues[m.issue] : changes ? tx.pasteChanges(changes) : tx.pasteNoChange}
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}
