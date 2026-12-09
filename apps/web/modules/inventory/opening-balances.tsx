'use client';

import * as React from 'react';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Plus, Trash2 } from 'lucide-react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError, api, call, failureMessage, useMe } from '@eora/features/auth';
import type { Option } from '@eora/features/data';
import {
  ConfirmDialog,
  DataTable,
  DomainStatusBadge,
  EnterprisePage,
  FormActions,
  FormGrid,
  FormGridWide,
  FormPage,
  type STATUS_CATALOGUE,
  type EoraColumn,
} from '@eora/features/patterns';
import {
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  Combobox,
  DatePicker,
  EmptyState,
  ErrorState,
  Field,
  InlineAlert,
  Input,
  LoadingState,
  PermissionDeniedState,
  Select,
  type IsoDate,
} from '@eora/ui';
import { MasterScreen } from '@/modules/master/master-screen';
import { PLANT_FILTER } from '@/modules/master/resources';
import { queryAll, querySource, searchOptions } from '@/modules/master/source';
import type { MasterResource } from '@/modules/master/types';
import { ApprovalPanel, when } from '@/modules/master/version-ui';
import { unitPrecisionError } from '@/modules/materials/resources';
import { formatDay, formatQty } from '@/components/format';

/*
 * Opening balance (doc 41, D-143): Inventory → Control → Opening Balance. Inventory control enters the stock that is on
 * the floor at go-live, many lines at once; a second person approves it on the request's page. Only then are lots made
 * for lot-tracked items and the stock posted.
 */

type Status = 'SUBMITTED' | 'REJECTED' | 'POSTED' | 'REVERSED';
type StockStatus = keyof (typeof STATUS_CATALOGUE)['stock'];

export type OpeningRow = {
  id: string;
  code: string | null;
  version: number;
  status: Status;
  plantId: string;
  plantCode: string;
  effectiveDate: string;
  note: string | null;
  lineCount: number;
  itemCount: number;
  requestedById: string;
  requestedByName: string | null;
  submittedAt: string;
  decidedByName: string | null;
  decidedAt: string | null;
  rejectReason: string | null;
};

type LineRow = {
  id: string;
  lineNo: number;
  itemCode: string;
  itemName: string;
  locationCode: string;
  stockStatus: StockStatus;
  qty: string;
  uomCode: string;
  ownerCode: string | null;
  oldLotNo: string | null;
  oldLotDate: string | null;
  lotNo: string | null;
};

type Item = { id: string; code: string; name: string; itemType: string; lotControlled: boolean; baseUomCode: string; baseUomDecimals: number };

const BASE = '/inventory/opening-balances';
const STATUS_OPTIONS: Option[] = [
  { value: 'SUBMITTED', label: 'Submitted (waiting for approval)' },
  { value: 'POSTED', label: 'Posted' },
  { value: 'REJECTED', label: 'Rejected' },
  { value: 'REVERSED', label: 'Reversed' },
];
/** Where each item type is counted at go-live (the API refuses any other place). */
const PLACE: Record<string, 'RM_WAREHOUSE' | 'FG_WAREHOUSE'> = {
  RAW: 'RM_WAREHOUSE',
  CONSUMABLE: 'RM_WAREHOUSE',
  SEMI_FINISHED: 'RM_WAREHOUSE',
  FINISHED: 'FG_WAREHOUSE',
};
const COMPANY = 'COMPANY';
const label = (r: OpeningRow) => r.code ?? 'Opening balance request';
const lines = (n: number) => `${n} line${n === 1 ? '' : 's'}`;

export const OPENING_BALANCES: MasterResource<OpeningRow & { code: string }> = {
  id: 'opening-balances',
  resource: 'inventory.opening_balances',
  permission: {
    view: 'inventory.opening.view',
    create: 'inventory.opening.create',
    label: 'opening balances',
    alsoView: ['inventory.opening.approve'],
  },
  title: 'Opening Balance',
  description: 'Stock on hand at go-live, approved by a second person.',
  itemLabel: 'opening balances',
  singular: 'opening balance',
  createLabel: 'New opening balance',
  createHref: `${BASE}?new=1`,
  searchPlaceholder: 'Search opening balance…',
  rowLabel: (r) => `${r.code ?? 'opening balance request'} ${r.plantCode} ${lines(r.lineCount)}`,
  openHref: (r) => `${BASE}?request=${r.id}`,
  defaultSort: [{ id: 'submittedAt', desc: true }],
  filters: [PLANT_FILTER, { key: 'status', type: 'multiselect', source: 'static', label: 'Status', options: STATUS_OPTIONS }],
  filterPermissions: { plantId: 'master.org.view' },
  columns: [
    {
      id: 'submittedAt',
      header: 'Requested',
      lead: true,
      sortable: true,
      cell: (r) => when(r.submittedAt),
      sub: (r) => (r.code ? <span className="font-mono">{r.code}</span> : (r.requestedByName ?? undefined)),
    },
    { id: 'effectiveDate', header: 'Cut-over date', sortable: true, cell: (r) => formatDay(r.effectiveDate), sub: (r) => r.plantCode },
    { id: 'lineCount', header: 'Lines', numeric: true, cell: (r) => r.lineCount, sub: (r) => `${r.itemCount} item${r.itemCount === 1 ? '' : 's'}` },
    { id: 'note', header: 'Note', cell: (r) => r.note ?? '—' },
    { id: 'status', header: 'Status', sortable: true, cell: (r) => <DomainStatusBadge domain="document" status={r.status} /> },
  ],
  fields: [],
  blank: {},
  toForm: () => ({}),
  create: () => Promise.reject(new Error('Opening balances are entered on their own page.')),
  update: () => Promise.reject(new Error('A request is never edited: reject it and request again.')),
  readOnly: () => 'A request is never edited: reject it and request again.',
};

/** Inventory → Control → Opening Balance: the list, a new request (`?new=1`) or one request's page (`?request=<id>`). */
export function OpeningBalancesScreen() {
  const params = useSearchParams();
  const request = params?.get('request');
  if (request) return <OpeningPage key={request} id={request} />;
  if (params?.get('new')) return <NewOpeningBalance />;
  return <MasterScreen config={OPENING_BALANCES} />;
}

type Line = { key: string; item: Item | null; locationId: string; qty: string; owner: string; oldLotNo: string; oldLotDate: string };
const blankLine = (): Line => ({ key: crypto.randomUUID(), item: null, locationId: '', qty: '', owner: COMPANY, oldLotNo: '', oldLotDate: '' });

/** Typeahead over active stock items of every type, showing the base unit the quantity is entered in. */
function ItemPicker({
  value,
  onChange,
  ariaLabel,
  invalid,
  describedBy,
}: {
  value: Item | null;
  onChange: (item: Item | null) => void;
  ariaLabel: string;
  invalid?: boolean;
  describedBy?: string;
}) {
  const [query, setQuery] = React.useState('');
  const [debounced, setDebounced] = React.useState('');
  React.useEffect(() => {
    const t = window.setTimeout(() => setDebounced(query.trim()), 250);
    return () => window.clearTimeout(t);
  }, [query]);
  const results = useQuery({
    queryKey: ['master', 'picker', 'openingItems', debounced],
    queryFn: async ({ signal }) => {
      const found: Item[] = [];
      const page = await searchOptions(
        'core.items',
        (r) => {
          found.push(r as unknown as Item);
          return `${String(r.code)} · ${String(r.name)} (${String(r.baseUomCode)})`;
        },
        { status: 'ACTIVE', itemType: Object.keys(PLACE) },
        debounced,
        signal,
      );
      return { ...page, items: found };
    },
    placeholderData: keepPreviousData,
    staleTime: 60_000,
  });
  return (
    <Combobox
      aria-label={ariaLabel}
      aria-invalid={invalid || undefined}
      aria-describedby={describedBy}
      value={value?.id ?? ''}
      selectedLabel={value ? `${value.code} · ${value.name} (${value.baseUomCode})` : undefined}
      onValueChange={(id) => onChange(results.data?.items.find((i) => i.id === id) ?? null)}
      query={query}
      onQueryChange={setQuery}
      onOpen={() => (results.isError ? void results.refetch() : undefined)}
      options={results.data?.options ?? []}
      loading={results.isFetching && results.isPlaceholderData}
      more={results.data?.more}
      error={results.isError ? 'The items could not be loaded. Close and open the list to retry.' : undefined}
      placeholder="Choose an item"
      searchPlaceholder="Search item code or name"
    />
  );
}

function NewOpeningBalance() {
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canCreate = permissions.includes('inventory.opening.create');
  const router = useRouter();
  const client = useQueryClient();
  const tenant = me.data?.tenants.find((t) => t.id === me.data?.activeTenantId);
  const calendarToday = new Intl.DateTimeFormat('en-CA', { timeZone: tenant?.timezone ?? 'Asia/Jakarta' }).format(new Date());
  const [plant, setPlant] = React.useState('');
  const plantId = plant || me.data?.activePlantId || me.data?.plants[0]?.id || '';
  // the plant's production day, not the calendar date: before the day starts (e.g. 06:00) it is still yesterday
  const productionDay = useQuery({
    queryKey: ['inventory', 'opening-balances', 'production-day', plantId],
    queryFn: async () =>
      ((await call(() => api.GET('/inventory/opening-balances/production-day', { params: { query: { plantId } } }))) as { data: { productionDate: string } })
        .data.productionDate,
    enabled: canCreate && !!plantId,
    staleTime: 60_000,
  });
  const today = productionDay.data ?? calendarToday;
  const [picked, setDate] = React.useState('');
  const date = picked || today;
  const [note, setNote] = React.useState('');
  const [rows, setRows] = React.useState<Line[]>(() => [blankLine()]);
  const [errors, setErrors] = React.useState<Record<string, string>>({});
  const [problem, setProblem] = React.useState<string | null>(null);
  const [confirming, setConfirming] = React.useState(false);
  // one key per request attempt: a retried submit answers with the request it made (ADR-0014)
  const key = React.useRef(`ob-${crypto.randomUUID()}`);

  const places = useQuery({
    queryKey: ['master', 'core.locations', 'opening', plantId],
    queryFn: ({ signal }) =>
      queryAll<{ id: string; code: string; name: string; locationType: string }>(
        'core.locations',
        { plantId, status: 'ACTIVE', locationType: ['RM_WAREHOUSE', 'FG_WAREHOUSE'] },
        signal,
      ),
    enabled: canCreate && !!plantId,
  });
  const customers = useQuery({
    queryKey: ['master', 'core.customers', 'active'],
    queryFn: ({ signal }) => queryAll<{ id: string; code: string; name: string }>('core.customers', { status: 'ACTIVE' }, signal),
    enabled: canCreate,
  });

  if (me.isPending) return <LoadingState title="Loading" />;
  if (!canCreate) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState
          title="Entering opening balances is not available for your roles"
          description="Ask a tenant administrator for the inventory control role."
        />
      </div>
    );
  }

  const set = (i: number, patch: Partial<Line>) => setRows((all) => all.map((l, j) => (j === i ? { ...l, ...patch } : l)));
  const ownerOptions: Option[] = [
    { value: COMPANY, label: 'Company' },
    ...(customers.data ?? []).map((c) => ({ value: c.id, label: `${c.code} · ${c.name}` })),
  ];

  const check = (): Record<string, string> => {
    const found: Record<string, string> = {};
    if (!plantId) found.plantId = 'Choose the plant.';
    if (!date) found.effectiveDate = 'Choose the cut-over date.';
    rows.forEach((l, i) => {
      if (!l.item) {
        found[`lines.${i}.itemId`] = 'Choose the item.';
        return;
      }
      const place = places.data?.find((p) => p.id === l.locationId);
      if (!place || place.locationType !== PLACE[l.item.itemType]) {
        found[`lines.${i}.locationId`] = PLACE[l.item.itemType] === 'FG_WAREHOUSE' ? 'Choose an FG warehouse location.' : 'Choose a raw-material location.';
      }
      if (!/^\d+(\.\d+)?$/.test(l.qty) || Number(l.qty) <= 0) found[`lines.${i}.qty`] = 'Enter a quantity above zero.';
      else {
        const precision = unitPrecisionError(l.qty, l.item.baseUomCode, l.item.baseUomDecimals);
        if (precision) found[`lines.${i}.qty`] = precision;
      }
    });
    return found;
  };

  const submit = async () => {
    try {
      const result = (await call(() =>
        api.POST('/inventory/opening-balances', {
          params: { header: { 'Idempotency-Key': key.current } },
          body: {
            plantId,
            effectiveDate: date,
            note: note.trim() || null,
            lines: rows.map((l) => ({
              itemId: l.item!.id,
              locationId: l.locationId,
              qty: l.qty,
              ownerCustomerId: l.item!.lotControlled && l.owner !== COMPANY ? l.owner : null,
              oldLotNo: l.item!.lotControlled ? l.oldLotNo.trim() || null : null,
              oldLotDate: l.item!.lotControlled ? l.oldLotDate || null : null,
            })),
          },
        }),
      )) as { data: { documentId: string } };
      void client.invalidateQueries({ queryKey: ['master'] });
      router.push(`${BASE}?request=${result.data.documentId}&sent=1`);
    } catch (e) {
      if (e instanceof ApiError && e.status === 422) {
        setErrors(e.fieldErrors ?? {});
        setProblem('Check the highlighted lines. Nothing was sent.');
      } else {
        setProblem(failureMessage(e, 'The opening balance could not be sent.'));
      }
    } finally {
      setConfirming(false);
    }
  };

  const err = (name: string) => errors[name];
  const filled = rows.filter((l) => l.item).length;

  return (
    <FormPage
      title="New opening balance"
      description="Enter the stock counted at go-live, one line per lot, coil or bundle. A second person approves it; only then is the stock posted and each lot-tracked line given a new lot."
      back={{ href: BASE, label: 'All opening balances' }}
      width="wide"
    >
      <form
        aria-label="New opening balance"
        noValidate
        onSubmit={(e) => {
          e.preventDefault();
          const found = check();
          setErrors(found);
          setProblem(Object.keys(found).length ? 'Check the highlighted lines. Nothing was sent.' : null);
          if (!Object.keys(found).length) setConfirming(true);
        }}
        className="flex flex-col gap-5"
      >
        {problem ? (
          <InlineAlert tone="danger" title={problem}>
            {err('plantId') ?? err('effectiveDate') ?? err('lines') ?? null}
          </InlineAlert>
        ) : null}
        <FormGrid className="lg:grid-cols-3">
          <Field label="Plant" required error={err('plantId')}>
            {(c) => (
              <Select
                {...c}
                value={plantId}
                onValueChange={(v) => {
                  setPlant(v);
                  setRows((all) => all.map((l) => ({ ...l, locationId: '' })));
                }}
                options={(me.data?.plants ?? []).map((p) => ({ value: p.id, label: `${p.code} · ${p.name}` }))}
                placeholder="Choose a plant"
              />
            )}
          </Field>
          <Field
            label="Cut-over date"
            required
            error={err('effectiveDate')}
            hint="The production day the count belongs to: today’s production day or an earlier day of an open month."
          >
            {(c) => (
              <DatePicker
                {...c}
                label="Cut-over date"
                value={date as IsoDate}
                max={today as IsoDate}
                today={today as IsoDate}
                onChange={(v) => setDate(v ?? '')}
              />
            )}
          </Field>
          <Field label="Note" hint="Optional, e.g. the stock count sheet number.">
            {(c) => <Input {...c} value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} />}
          </Field>
        </FormGrid>

        <section aria-label="Lines" className="flex flex-col gap-3">
          <div className="flex flex-wrap items-baseline justify-between gap-2">
            <h2 className="m-0 text-sm font-semibold">
              Lines <span className="font-normal text-ink-2">({rows.length})</span>
            </h2>
            <p className="m-0 text-[13px] text-ink-2">
              Raw material and semi-finished stock go to a raw-material location, finished goods to the FG warehouse.
            </p>
          </div>
          <ol className="m-0 flex list-none flex-col gap-3 p-0">
            {rows.map((l, i) => {
              const n = i + 1;
              const want = l.item ? PLACE[l.item.itemType] : undefined;
              const placeOptions = (places.data ?? [])
                .filter((p) => !want || p.locationType === want)
                .map((p) => ({ value: p.id, label: `${p.code} · ${p.name}` }));
              return (
                <li key={l.key} aria-label={`Line ${n}`} className="rounded-md border border-line p-3">
                  <div className="grid grid-cols-[minmax(0,2fr)_minmax(0,1.2fr)_140px_auto] items-start gap-3 max-lg:grid-cols-2 max-md:grid-cols-1">
                    <Field label={`Item ${n}`} required error={err(`lines.${i}.itemId`)}>
                      {(c) => (
                        <ItemPicker
                          ariaLabel={`Item ${n}`}
                          invalid={c['aria-invalid']}
                          describedBy={c['aria-describedby']}
                          value={l.item}
                          onChange={(item) =>
                            set(i, {
                              item,
                              locationId: item && l.item && PLACE[item.itemType] === PLACE[l.item.itemType] ? l.locationId : '',
                              owner: COMPANY,
                              oldLotNo: '',
                              oldLotDate: '',
                            })
                          }
                        />
                      )}
                    </Field>
                    <Field label={`Location ${n}`} required error={err(`lines.${i}.locationId`)}>
                      {(c) => (
                        <Select
                          {...c}
                          value={l.locationId}
                          onValueChange={(v) => set(i, { locationId: v })}
                          options={placeOptions}
                          disabled={!l.item}
                          placeholder={!l.item ? 'Choose the item first' : places.isPending ? 'Loading…' : 'Choose a location'}
                        />
                      )}
                    </Field>
                    <Field label={`Quantity ${n}${l.item ? ` (${l.item.baseUomCode})` : ''}`} required error={err(`lines.${i}.qty`)}>
                      {(c) => (
                        <Input {...c} inputMode="decimal" className="tabular-nums" value={l.qty} onChange={(e) => set(i, { qty: e.target.value.trim() })} />
                      )}
                    </Field>
                    <div className="pt-6 max-md:pt-0">
                      <Button
                        type="button"
                        variant="ghost"
                        aria-label={`Remove line ${n}`}
                        disabled={rows.length === 1}
                        onClick={() => {
                          setRows((all) => all.filter((_, j) => j !== i));
                          setErrors({});
                        }}
                      >
                        <Trash2 aria-hidden="true" className="size-4" />
                      </Button>
                    </div>
                  </div>
                  {l.item?.lotControlled ? (
                    <div className="mt-3 grid grid-cols-3 gap-3 max-md:grid-cols-1">
                      <Field label={`Owner ${n}`} error={err(`lines.${i}.ownerCustomerId`)} hint="Company stock, or material that belongs to a customer.">
                        {(c) => <Select {...c} value={l.owner} onValueChange={(v) => set(i, { owner: v })} options={ownerOptions} />}
                      </Field>
                      <Field label={`Old lot number ${n}`} error={err(`lines.${i}.oldLotNo`)} hint="Optional: the lot, heat or coil number on the tag.">
                        {(c) => <Input {...c} maxLength={60} value={l.oldLotNo} onChange={(e) => set(i, { oldLotNo: e.target.value })} />}
                      </Field>
                      <Field label={`Old lot date ${n}`} error={err(`lines.${i}.oldLotDate`)} hint="Optional: when the old lot was made or received.">
                        {(c) => (
                          <DatePicker
                            {...c}
                            label={`Old lot date ${n}`}
                            value={l.oldLotDate as IsoDate}
                            max={today as IsoDate}
                            clearable
                            onChange={(v) => set(i, { oldLotDate: v ?? '' })}
                          />
                        )}
                      </Field>
                    </div>
                  ) : l.item ? (
                    <p className="m-0 mt-2 text-[13px] text-ink-2">{l.item.code} is not tracked by lot: its stock is counted as one quantity.</p>
                  ) : null}
                </li>
              );
            })}
          </ol>
          <div>
            <Button type="button" size="sm" onClick={() => setRows((all) => [...all, blankLine()])} disabled={rows.length >= 500}>
              <Plus aria-hidden="true" className="size-4" />
              Add line
            </Button>
          </div>
        </section>
        <FormGridWide>
          <p className="m-0 text-[13px] text-ink-2">An item that already has other stock postings at this plant is corrected with an adjustment instead.</p>
        </FormGridWide>
        <FormActions>
          <Button type="button" onClick={() => router.push(BASE)}>
            Cancel
          </Button>
          <Button type="submit" variant="primary">
            Send for approval
          </Button>
        </FormActions>
      </form>
      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title="Send this opening balance"
        description={`${lines(filled)} counted on ${formatDay(date)}. Nothing changes in stock until a second person approves it.`}
        confirmLabel="Send for approval"
        onConfirm={submit}
      />
    </FormPage>
  );
}

const LINE_COLUMNS: EoraColumn<LineRow>[] = [
  { id: 'lineNo', header: 'Line', numeric: true, cell: (r) => r.lineNo },
  { id: 'itemName', header: 'Item name', lead: true, textCol: true, cell: (r) => r.itemName, title: (r) => r.itemName ?? undefined },
  { id: 'itemCode', header: 'Item code', cell: (r) => <span className="font-mono">{r.itemCode}</span> },
  { id: 'locationCode', header: 'Location', cell: (r) => r.locationCode, sub: (r) => <DomainStatusBadge domain="stock" status={r.stockStatus} /> },
  { id: 'qty', header: 'Quantity', numeric: true, critical: true, cell: (r) => formatQty(r.qty, r.uomCode) },
  { id: 'ownerCode', header: 'Owner', cell: (r) => r.ownerCode ?? 'Company' },
  {
    id: 'oldLotNo',
    header: 'Old lot',
    cell: (r) => r.oldLotNo ?? '—',
    sub: (r) => (r.oldLotDate ? formatDay(r.oldLotDate) : undefined),
  },
  { id: 'lotNo', header: 'New lot', cell: (r) => (r.lotNo ? <span className="font-mono">{r.lotNo}</span> : '—') },
];

function OpeningPage({ id }: { id: string }) {
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const canView = permissions.includes('inventory.opening.view') || permissions.includes('inventory.opening.approve');
  const canApprove = permissions.includes('inventory.opening.approve');
  const router = useRouter();
  const client = useQueryClient();
  const sent = useSearchParams()?.get('sent') === '1';
  const [notice, setNotice] = React.useState<string | null>(sent ? 'Opening balance sent; it waits for a second person to approve it' : null);
  // one key per approval attempt of this page: a retried approval replays instead of posting twice (ADR-0014)
  const key = React.useRef(`ob-approve-${id}-${crypto.randomUUID()}`);

  const row = useQuery({
    queryKey: ['master', 'inventory.opening_balances', 'one', id],
    queryFn: async ({ signal }) =>
      (
        await querySource<OpeningRow & { code: string }>('inventory.opening_balances').list(
          { filters: { id }, search: '', sort: [], page: 1, pageSize: 1, view: 'all' },
          signal,
        )
      ).rows[0] ?? null,
    enabled: canView,
  });
  const detail = useQuery({
    queryKey: ['master', 'inventory.opening_balance_lines', id],
    queryFn: ({ signal }) => queryAll<LineRow>('inventory.opening_balance_lines', { documentId: id }, signal, 'lineNo'),
    enabled: canView,
  });

  if (me.isPending || (canView && row.isPending)) return <LoadingState title="Loading opening balance" />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState
          title="Opening balances are not available for your roles"
          description="Ask a tenant administrator for a role that includes opening balances."
        />
      </div>
    );
  }
  const r = row.data;
  if (row.isError || !r) {
    return (
      <div className="p-6 max-md:p-4">
        {row.isError ? (
          <ErrorState
            title="The opening balance could not be loaded"
            description="Check your connection and try again."
            action={
              <Button size="sm" onClick={() => void row.refetch()}>
                Try again
              </Button>
            }
          />
        ) : (
          <EmptyState
            title="Opening balance not found"
            description="It does not exist or is outside the plants you can see."
            action={
              <Button size="sm" onClick={() => router.push(BASE)}>
                Back to opening balances
              </Button>
            }
          />
        )}
      </div>
    );
  }

  const mine = me.data?.user.id === r.requestedById;
  const facts: { label: string; value: React.ReactNode }[] = [
    { label: 'Plant', value: r.plantCode },
    { label: 'Cut-over date', value: formatDay(r.effectiveDate) },
    { label: 'Lines', value: `${lines(r.lineCount)}, ${r.itemCount} item${r.itemCount === 1 ? '' : 's'}` },
    { label: 'Note', value: r.note ?? '—' },
    ...(r.status === 'REJECTED' ? [{ label: 'Rejected because', value: r.rejectReason ?? '—' }] : []),
  ];

  return (
    <EnterprisePage
      title={label(r)}
      description={`Stock counted at ${r.plantCode} on ${formatDay(r.effectiveDate)}.`}
      meta={<DomainStatusBadge domain="document" status={r.status} />}
      actions={
        <Button onClick={() => router.push(BASE)}>
          <ArrowLeft aria-hidden="true" className="size-4" />
          All opening balances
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
              Dismiss
            </Button>
          }
        />
      ) : null}
      {r.status === 'SUBMITTED' && mine ? (
        <InlineAlert tone="info" title="You sent this opening balance" className="mb-4">
          Another person approves or rejects it.
        </InlineAlert>
      ) : null}
      <div className="grid grid-cols-[minmax(0,1fr)_320px] gap-4 max-lg:grid-cols-1">
        <div className="flex min-w-0 flex-col gap-4">
          <Card>
            <CardHeader>
              <CardTitle>Request</CardTitle>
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
          <DataTable
            label="Opening balance lines"
            columns={LINE_COLUMNS}
            rows={detail.data ?? []}
            getRowId={(l) => l.id}
            rowLabel={(l) => `Line ${l.lineNo} ${l.itemCode}`}
            status={detail.isPending ? 'loading' : detail.isError ? 'error' : 'ready'}
            onRetry={() => void detail.refetch()}
            sort={[]}
            onSortChange={() => undefined}
            density="comfortable"
            empty={<EmptyState title="No lines" />}
          />
        </div>
        <ApprovalPanel
          label="Opening balance"
          approval={{ kind: 'opening_balance', id: r.id }}
          record={{
            status: r.status === 'POSTED' || r.status === 'REVERSED' ? 'APPROVED' : r.status,
            preparedByName: r.requestedByName,
            approvedByName: r.decidedByName,
            approvedAt: r.decidedAt,
          }}
          can={{ view: true, create: false, submit: false, approve: canApprove && !mine }}
          approvedNote={`Posted as ${r.code ?? 'an opening balance'}. A posted opening balance is corrected by its reversal.`}
          rejectNote="Nothing changes in stock. The requester sees the reason and can send it again."
          act={async () => {
            const posted = (await call(() =>
              api.POST('/inventory/opening-balances/{openingBalance}/approve', {
                params: { path: { openingBalance: id }, header: { 'Idempotency-Key': key.current } },
              }),
            )) as { data: { docNo: string } };
            key.current = `ob-approve-${id}-${crypto.randomUUID()}`;
            return posted;
          }}
          reject={(why) =>
            call(() => api.POST('/inventory/opening-balances/{openingBalance}/reject', { params: { path: { openingBalance: id } }, body: { reason: why } }))
          }
          onDone={(message) => {
            setNotice(message.replace(/approved$/, 'approved and posted'));
            void client.invalidateQueries({ queryKey: ['master'] });
          }}
        />
      </div>
    </EnterprisePage>
  );
}
