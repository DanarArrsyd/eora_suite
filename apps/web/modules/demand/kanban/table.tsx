import * as React from 'react';
import { Trash2 } from 'lucide-react';
import { cn, IconButton, useLocale, useText } from '@eora/ui';
import { formatDay, formatNumber } from '@/components/format';
import { demandText } from '../text';
import { qtyOf, totals, type CellErrors, type Edit, type Edits, type Row } from './model';

export type TableProps = {
  rows: readonly Row[];
  dates: readonly string[];
  today: string;
  editable: boolean;
  /** A save is running: the cells stay as they were sent. */
  busy: boolean;
  showCustomer: boolean;
  edits: Edits;
  errors: CellErrors;
  onCell: (row: Row, date: string, text: string) => void;
  /** A block of cells pasted into one cell: it is for the paste dialog, never squeezed into the cell. */
  onBlock: (text: string) => void;
  onRemove: (row: Row) => void;
};

const NAME_W = 'w-[190px] min-w-[190px] max-w-[190px]';
const NO_W = 'w-[130px] min-w-[130px] max-w-[130px]';
const PO_W = 'xl:w-[110px] xl:min-w-[110px] xl:max-w-[110px]';
const SHADOW = 'shadow-[6px_0_6px_-6px_rgb(15_23_42/0.25)]';
/** The last fixed column casts the shadow: the part number, or the PO where the screen has room for it. */
const NO_EDGE = 'max-xl:shadow-[6px_0_6px_-6px_rgb(15_23_42/0.25)]';

const show = (qty: string | number) => (Number(qty) === 0 ? '' : formatNumber(qty, ''));

/** One day of one row: a number to read, or an input. What was delivered is in its name for a screen reader, and in the totals. */
function DayInput({
  row,
  date,
  text,
  error,
  onCell,
  onBlock,
  busy,
  className,
}: {
  row: Row;
  date: string;
  text: string | undefined;
  error: string | undefined;
  onCell: TableProps['onCell'];
  onBlock: TableProps['onBlock'];
  busy: boolean;
  className?: string;
}) {
  const tx = useText(demandText);
  const id = React.useId();
  const stored = qtyOf(row, date);
  const delivered = row.byDate[date]?.deliveredQty ?? '0';
  const label = tx.cellLabel(`${row.itemName} ${row.customerPoNo}`, formatDay(date));
  return (
    <>
      <input
        data-day={date}
        readOnly={busy}
        inputMode={row.uomDecimals === 0 ? 'numeric' : 'decimal'}
        autoComplete="off"
        aria-label={Number(delivered) > 0 ? `${label}, ${tx.cellDelivered(formatNumber(delivered, ''))}` : label}
        aria-invalid={error ? true : undefined}
        aria-describedby={error ? id : undefined}
        title={error}
        value={text ?? (Number(stored) === 0 ? '' : stored)}
        onChange={(e) => onCell(row, date, e.target.value.trim())}
        onFocus={(e) => e.target.select()}
        onPaste={(e) => {
          const block = e.clipboardData.getData('text/plain');
          if (busy || !/[\t\n]/.test(block.trim())) return;
          e.preventDefault();
          onBlock(block);
        }}
        onKeyDown={(e) => {
          if (!['Enter', 'ArrowDown', 'ArrowUp'].includes(e.key)) return;
          e.preventDefault();
          const column = [...document.querySelectorAll<HTMLInputElement>(`input[data-day="${date}"]`)];
          column[column.indexOf(e.currentTarget) + (e.key === 'ArrowUp' ? -1 : 1)]?.focus();
        }}
        className={cn(
          'w-full rounded-sm border border-line-control bg-surface text-right text-ink tabular-nums focus:border-ring focus:outline-2 focus:outline-offset-0 focus:outline-ring',
          'aria-[invalid=true]:border-stat-err aria-[invalid=true]:ring-1 aria-[invalid=true]:ring-stat-err',
          text !== undefined && !error && 'border-accent bg-selected font-semibold',
          className,
        )}
      />
      {error ? (
        <span id={id} className="sr-only">
          {error}
        </span>
      ) : null}
    </>
  );
}

const KanbanTableRow = React.memo(function KanbanTableRow({
  row,
  cells,
  problems,
  ...p
}: Omit<TableProps, 'rows' | 'edits' | 'errors'> & { row: Row; cells: Record<string, Edit> | undefined; problems: Record<string, string> | undefined }) {
  const tx = useText(demandText);
  const sum = totals(row, cells, p.dates);
  const td = 'border-b border-line px-2 py-1 whitespace-nowrap';
  const number = cn(td, 'text-right tabular-nums');
  return (
    <tr className="group">
      <th scope="row" title={row.itemName} className={cn(td, NAME_W, 'sticky left-0 z-1 truncate bg-surface text-left font-medium group-hover:bg-subtle')}>
        <span className="flex items-center gap-1">
          <span className="truncate">{row.itemName}</span>
          {row.lineId ? null : (
            <IconButton
              size="icon-sm"
              className="-my-1 ml-auto shrink-0"
              disabled={p.busy}
              aria-label={tx.removeRow(row.itemName)}
              onClick={() => p.onRemove(row)}
            >
              <Trash2 aria-hidden="true" />
            </IconButton>
          )}
        </span>
      </th>
      <td title={row.customerPartNo} className={cn(td, NO_W, NO_EDGE, 'sticky left-[190px] z-1 truncate bg-surface font-mono group-hover:bg-subtle')}>
        {row.customerPartNo}
      </td>
      {/* one part may stand on two POs: only the PO tells its rows apart */}
      <td
        title={row.customerPoNo}
        className={cn(td, PO_W, SHADOW, 'truncate bg-surface group-hover:bg-subtle max-xl:shadow-none xl:sticky xl:left-[320px] xl:z-1')}
      >
        {row.customerPoNo}
      </td>
      <td className={cn(td, 'font-mono')}>{row.itemCode}</td>
      {p.showCustomer ? <td className={td}>{row.customerCode}</td> : null}
      <td title={row.spec ?? undefined} className={cn(td, 'max-w-[200px] truncate')}>
        {row.spec ?? '—'}
      </td>
      {p.dates.map((date) => {
        const stored = row.byDate[date];
        const done = stored && Number(stored.qty) > 0 && Number(stored.deliveredQty) >= Number(stored.qty);
        return (
          <td key={date} className={cn('w-16 min-w-16 border-b border-line px-0.5 py-0.5 text-right tabular-nums', date === p.today && 'bg-selected')}>
            {p.editable && date >= p.today ? (
              <DayInput
                row={row}
                date={date}
                busy={p.busy}
                text={cells?.[date]?.text}
                error={problems?.[date]}
                onCell={p.onCell}
                onBlock={p.onBlock}
                className="h-7 px-1.5 text-[12.5px]"
              />
            ) : (
              <span className={cn('px-1.5', done && 'text-stat-ok-fg')}>{show(qtyOf(row, date))}</span>
            )}
          </td>
        );
      })}
      <td className={cn(number, 'border-l font-semibold')}>{formatNumber(sum.total, '')}</td>
      <td className={number}>{formatNumber(sum.delivered, '')}</td>
      <td className={cn(number, 'font-semibold')}>{formatNumber(sum.left, '')}</td>
    </tr>
  );
});

/** Part × day (doc 57 §4). Part name and number stay in view while the days scroll; it opens at today. */
export function KanbanTable({ rows, edits, errors, ...p }: TableProps) {
  const tx = useText(demandText);
  const locale = useLocale();
  const scroller = React.useRef<HTMLDivElement>(null);
  const todayHead = React.useRef<HTMLTableCellElement>(null);
  const weekday = React.useMemo(() => new Intl.DateTimeFormat(locale === 'id' ? 'id-ID' : 'en-GB', { weekday: 'short', timeZone: 'UTC' }), [locale]);
  React.useEffect(() => {
    const box = scroller.current;
    const cell = todayHead.current;
    // the days before today are history: they are one scroll to the left, behind the fixed columns
    if (box && cell) box.scrollLeft = cell.offsetLeft - (window.matchMedia('(min-width: 1280px)').matches ? 430 : 320);
  }, []);
  const th = 'sticky top-0 z-2 h-9 border-b border-line bg-subtle px-2 text-left text-xs font-semibold whitespace-nowrap text-ink-2';
  return (
    <div
      ref={scroller}
      tabIndex={0}
      role="region"
      aria-label={tx.kanban}
      className="relative max-h-[calc(100dvh-340px)] min-h-60 overflow-auto border-t border-line focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
    >
      <table className="w-max min-w-full border-separate border-spacing-0 text-[12.5px]" aria-label={tx.kanban}>
        <thead>
          <tr>
            <th scope="col" className={cn(th, NAME_W, 'left-0 z-3')}>
              {tx.partName}
            </th>
            <th scope="col" className={cn(th, NO_W, NO_EDGE, 'left-[190px] z-3')}>
              {tx.partNo}
            </th>
            <th scope="col" className={cn(th, PO_W, SHADOW, 'max-xl:shadow-none xl:left-[320px] xl:z-3')}>
              {tx.poNo}
            </th>
            <th scope="col" className={th}>
              {tx.partId}
            </th>
            {p.showCustomer ? (
              <th scope="col" className={th}>
                {tx.customer}
              </th>
            ) : null}
            <th scope="col" className={th}>
              {tx.materialSpec}
            </th>
            {p.dates.map((date) => (
              <th
                key={date}
                ref={date === p.today ? todayHead : undefined}
                scope="col"
                aria-label={date === p.today ? `${formatDay(date)}, ${tx.todayMark}` : formatDay(date)}
                className={cn(th, 'w-16 min-w-16 text-right', date === p.today && 'bg-selected text-accent')}
              >
                <span className="mr-1 font-normal">{weekday.format(new Date(`${date}T00:00:00Z`))}</span>
                {Number(date.slice(8))}
              </th>
            ))}
            {[tx.total, tx.delivered, tx.left].map((h, i) => (
              <th key={h} scope="col" className={cn(th, 'text-right', i === 0 && 'border-l')}>
                {h}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <KanbanTableRow key={row.key} row={row} cells={edits[row.key]} problems={errors[row.key]} {...p} />
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** The phone shows one day at a time: a card per part with its quantity, delivered and left. */
export function KanbanCards({ rows, edits, errors, date, ...p }: Omit<TableProps, 'dates'> & { date: string }) {
  const tx = useText(demandText);
  return (
    <ul className="m-0 flex list-none flex-col gap-3 p-4">
      {rows.map((row) => {
        const text = edits[row.key]?.[date]?.text;
        const error = errors[row.key]?.[date];
        const sum = totals(row, edits[row.key], [date]);
        return (
          <li key={row.key} className="rounded-lg border border-line p-3">
            <div className="flex items-start justify-between gap-3">
              <p className="m-0 min-w-0 font-semibold break-words">{row.itemName}</p>
              {row.lineId ? null : (
                <IconButton
                  size="icon-sm"
                  className="shrink-0 max-md:size-11"
                  disabled={p.busy}
                  aria-label={tx.removeRow(row.itemName)}
                  onClick={() => p.onRemove(row)}
                >
                  <Trash2 aria-hidden="true" />
                </IconButton>
              )}
            </div>
            <dl className="mt-1 mb-2 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-0.5 text-[13px]">
              <dt className="text-ink-2">{tx.partNo}</dt>
              <dd className="m-0 font-mono break-all">{row.customerPartNo}</dd>
              <dt className="text-ink-2">{tx.poNo}</dt>
              <dd className="m-0 break-all">{row.customerPoNo}</dd>
              {p.showCustomer ? (
                <>
                  <dt className="text-ink-2">{tx.customer}</dt>
                  <dd className="m-0">{row.customerCode}</dd>
                </>
              ) : null}
              <dt className="text-ink-2">{tx.delivered}</dt>
              <dd className="m-0 tabular-nums">{formatNumber(sum.delivered, '')}</dd>
              <dt className="text-ink-2">{tx.left}</dt>
              <dd className="m-0 tabular-nums">{formatNumber(sum.left, '')}</dd>
            </dl>
            {p.editable && date >= p.today ? (
              <DayInput row={row} date={date} busy={p.busy} text={text} error={error} onCell={p.onCell} onBlock={p.onBlock} className="h-11 px-3 text-base" />
            ) : (
              <p className="m-0 text-right text-lg font-semibold tabular-nums">{formatNumber(sum.total, '')}</p>
            )}
            {error ? <p className="mt-1 mb-0 text-[13px] text-stat-err-fg">{error}</p> : null}
          </li>
        );
      })}
    </ul>
  );
}
