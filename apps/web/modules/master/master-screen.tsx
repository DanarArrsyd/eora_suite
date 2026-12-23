'use client';

import * as React from 'react';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { FolderOpen, Pencil, Plus } from 'lucide-react';
import { useMe } from '@eora/features/auth';
import { activeFilterCount, usePageSizePreference, type FilterValues } from '@eora/features/data';
import {
  ActiveFilters,
  ColumnSettings,
  DataTable,
  EnterprisePage,
  ExportMenu,
  FilterBar,
  FilterToggle,
  ListSearch,
  ListWorkspace,
  Pagination,
  SavedViewsMenu,
  useFilterPanel,
  useListUrlState,
  type ColumnVisibility,
  type RowSelection,
  type ListUrlConfig,
} from '@eora/features/patterns';
import { Button, EmptyState, InlineAlert, LoadingState, PermissionDeniedState, Tooltip, useText, type Dictionary, type SameKeys } from '@eora/ui';
import Link from 'next/link';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { useSavedViews } from '@/components/use-saved-views';
import { MasterBulkBar } from './bulk-bar';
import { MasterEditor } from './editor';
import { exportSource, querySource } from './source';
import type { MasterResource, MasterRow } from './types';
import { recordText } from '@/modules/master/text';

/** doc 18 master-data table: lists need `master.org.view`, changes `master.org.create` (the server decides scope). */
export const ORG_PERMISSION = { view: 'master.org.view', create: 'master.org.create', label: 'organisation master data' } as const;
const EMPTY: never[] = [];
/** PDF exports wait for the print templates (O-010); lists export Excel (D-092). */
const EXCEL_ONLY = ['xlsx'] as const;

/** A list whose columns, filters and form speak the language in use (A14): the config is built once per language. */
export function TextScreen<Row extends MasterRow, T extends object>({
  texts,
  config,
}: {
  texts: Dictionary<T>;
  config: (tx: SameKeys<T>) => MasterResource<Row>;
}) {
  const tx = useText(texts);
  return <MasterScreen config={React.useMemo(() => config(tx), [config, tx])} />;
}

/**
 * Master Data list screen (doc 29 §1, page template §1): one composition of the shared patterns for every resource —
 * breadcrumb, title, primary action, search + filters, table, pagination, create/edit drawer. Rows come live from
 * GET /api/v1/query/{resource}; filtering, sorting and paging are server-side and kept in the URL.
 */
export function MasterScreen<T extends MasterRow>({ config, heading }: { config: MasterResource<T>; heading?: { title: string; sections: React.ReactNode } }) {
  const tx = useText(recordText);
  const me = useMe();
  const permissions = me.data?.permissions ?? [];
  const perm = config.permission ?? ORG_PERMISSION;
  const permLabel = perm === ORG_PERMISSION ? tx.orgData : perm.label;
  const canView = permissions.includes(perm.view) || ('alsoView' in perm && !!perm.alsoView?.some((p) => permissions.includes(p)));
  const canCreate = permissions.includes(perm.create) && !config.noCreate;
  // why the row action is not available to this user: its own permission, then the lists its drawer reads
  const actDenied = config.rowAction
    ? !permissions.includes(config.rowAction.permission)
      ? config.rowAction.deniedReason
      : config.rowAction.needs?.find((n) => !permissions.includes(n.permission))?.reason
    : undefined;
  const canAct = config.rowAction ? actDenied === undefined : canCreate;
  const source = React.useMemo(() => querySource<T>(config.resource), [config.resource]);
  const permissionKey = permissions.join(' ');
  const filters = React.useMemo(
    () => config.filters.filter((f) => !config.filterPermissions?.[f.key] || permissionKey.split(' ').includes(config.filterPermissions[f.key]!)),
    [config.filters, config.filterPermissions, permissionKey],
  );
  const client = useQueryClient();
  const router = useRouter();
  const [prefSize, setPrefSize] = usePageSizePreference();
  const urlConfig = React.useMemo<ListUrlConfig>(
    () => ({
      filterKeys: filters.map((f) => f.key),
      defaultSort: config.defaultSort,
      defaultView: 'all',
      defaultPageSize: Number(prefSize),
      keepParams: ['show', 'new', 'edit', 'act', 'view'],
    }),
    [filters, config.defaultSort, prefSize],
  );
  const list = useListUrlState(urlConfig);
  const { query } = list;
  const panel = useFilterPanel();
  const [visibility, setVisibility] = React.useState<ColumnVisibility>(() => Object.fromEntries((config.defaultHidden ?? []).map((id) => [id, false])));
  const saved = useSavedViews(config.id);
  // create and edit are pages of their own (D-140): `?new=1` and `?edit=<id>` on the list's URL, so Back returns to the
  // same filters and a page can be reloaded or shared; a row action (`?act=<id>`) opens as a dialog over the list
  const pathname = usePathname() ?? '/';
  const params = useSearchParams();
  const editId = params?.get('edit') ?? null;
  const actId = params?.get('act') ?? null;
  const viewId = params?.get('view') ?? null;
  const creating = params?.get('new') === '1';
  const [picked, setPicked] = React.useState<T | null>(null);
  const [notice, setNotice] = React.useState<{ title: string; partial: boolean; saved?: boolean } | null>(null);
  // A18 (D-166): ticked rows of this page, for lists with bulk actions; a new filter, search or page starts empty
  const listKey = JSON.stringify(query);
  const [ticked, setTicked] = React.useState<{ key: string; rows: RowSelection }>({ key: listKey, rows: {} });
  const selection = ticked.key === listKey ? ticked.rows : {};
  const setSelection = (rows: RowSelection) => setTicked({ key: listKey, rows });
  const listHref = React.useMemo(() => {
    const next = new URLSearchParams(params?.toString() ?? '');
    for (const k of ['new', 'edit', 'act', 'view']) next.delete(k);
    const qs = next.toString();
    return qs ? `${pathname}?${qs}` : pathname;
  }, [params, pathname]);
  const hrefWith = (key: 'new' | 'edit' | 'act' | 'view', value: string) => {
    const next = new URLSearchParams(params?.toString() ?? '');
    for (const k of ['new', 'edit', 'act', 'view']) next.delete(k);
    next.set(key, value);
    return `${pathname}?${next.toString()}`;
  };
  const targetId = editId ?? actId ?? viewId;
  // the record of `?edit=` / `?act=`: the row clicked, else read by id (a reload or a shared link)
  const target = useQuery({
    queryKey: ['master', config.resource, 'one', targetId],
    queryFn: async ({ signal }) =>
      (await source.list({ filters: { id: targetId! }, search: '', sort: config.defaultSort, page: 1, pageSize: 1, view: 'all' }, signal)).rows[0] ?? null,
    enabled: canView && !!targetId && picked?.id !== targetId,
    // read once per opening: a background refetch would reset a form being filled in
    refetchOnWindowFocus: false,
  });
  const targetRow = targetId ? (picked?.id === targetId ? picked : (target.data ?? null)) : null;
  const closeEditor = () => router.push(listHref);

  // what the API reads: the screen's filters (mapped where one choice stands for several API filters) plus fixed ones
  const apiFilters = { ...(config.mapFilters ? config.mapFilters(query.filters as Record<string, string | string[]>) : query.filters), ...config.fixedFilters };
  const rows = useQuery({
    // keyed by what the API reads: two screens on one resource with different mapped or fixed filters never share a cache entry
    queryKey: ['master', config.resource, query, apiFilters],
    queryFn: ({ signal }) => source.list({ ...query, filters: apiFilters }, signal),
    placeholderData: keepPreviousData,
    enabled: canView,
  });

  if (me.isPending) return <LoadingState title={tx.loadingWhat(config.title)} />;
  if (!canView) {
    return (
      <div className="p-6 max-md:p-4">
        <PermissionDeniedState title={tx.notForRoles(config.title)} description={tx.askRoleFor(permLabel)} />
      </div>
    );
  }

  const meta = rows.data?.meta;
  const status = rows.isError ? 'error' : rows.isPending ? 'loading' : 'ready';
  const filtersApplied = activeFilterCount(query.filters);
  const hasFilters = filtersApplied > 0 || !!query.search;
  const createLabel = config.createLabel ?? tx.newRecord(config.singular);
  const createReason = tx.noChanges(permLabel);

  const createButton = config.noCreate ? undefined : canCreate ? (
    <Button variant="primary" onClick={() => router.push(config.createHref ?? hrefWith('new', '1'))}>
      <Plus aria-hidden="true" className="size-4" />
      {createLabel}
    </Button>
  ) : (
    <Tooltip content={createReason}>
      <Button variant="primary" aria-disabled="true" aria-label={`${createLabel}. ${createReason}`} onClick={(e) => e.preventDefault()}>
        <Plus aria-hidden="true" className="size-4" />
        {createLabel}
      </Button>
    </Tooltip>
  );

  const onSaved = (message: string, partial?: boolean, created?: unknown) => {
    // the row clicked is now out of date: an edit URL opened again (e.g. by Back) reads the record afresh
    setPicked(null);
    client.removeQueries({ queryKey: ['master', config.resource, 'one'] });
    void client.invalidateQueries({ queryKey: ['master'] });
    // a record with its own page opens there once created
    const record = (created as { data?: T } | undefined)?.data;
    if (config.openHref && record?.id && !partial) router.push(config.openHref(record));
    else {
      setNotice({ title: message, partial: !!partial, saved: config.savedMessage !== undefined });
      router.push(listHref);
    }
  };
  const back = { label: tx.backTo((heading?.title ?? config.title).toLowerCase()), href: listHref };
  if (creating || editId) {
    if (creating && !canCreate) {
      return (
        <div className="p-6 max-md:p-4">
          <PermissionDeniedState title={tx.creatingNotForRoles(config.singular)} description={createReason} />
        </div>
      );
    }
    // a save drops the cached record (onSaved), so a cached copy here is never older than the last save
    if (editId && !targetRow) {
      return target.isPending || target.isFetching ? (
        <LoadingState title={tx.loadingWhat(config.singular)} />
      ) : (
        <div className="p-6 max-md:p-4">
          <EmptyState
            title={tx.notInScope(config.singular)}
            action={
              <Button size="sm" onClick={closeEditor}>
                {back.label}
              </Button>
            }
          />
        </div>
      );
    }
    return (
      <MasterEditor
        key={editId ?? 'new'}
        mode="page"
        config={config}
        row={editId ? targetRow : null}
        canEdit={canCreate}
        back={back}
        onClose={closeEditor}
        onSaved={onSaved}
      />
    );
  }

  return (
    <EnterprisePage
      title={heading?.title ?? config.title}
      actions={
        config.secondaryAction && config.secondaryAction.permissions.every((p) => permissions.includes(p)) ? (
          <div className="flex flex-wrap gap-2">
            <Button onClick={() => router.push(config.secondaryAction!.href)}>{config.secondaryAction.label}</Button>
            {createButton}
          </div>
        ) : (
          createButton
        )
      }
    >
      {heading?.sections}
      {notice ? (
        <InlineAlert
          tone={notice.partial ? 'warning' : 'success'}
          title={notice.partial ? tx.savedInPart : notice.title}
          className="mb-4"
          action={
            <Button size="sm" onClick={() => setNotice(null)}>
              {tx.dismiss}
            </Button>
          }
        >
          {notice.partial ? notice.title : notice.saved ? (config.savedNote ?? tx.listShowsPosted) : tx.listShowsSaved}
        </InlineAlert>
      ) : null}
      <ListWorkspace
        label={config.title}
        bulkBar={
          config.bulk && status === 'ready' && meta ? (
            <MasterBulkBar
              config={config.bulk}
              singular={config.singular}
              resource={config.resource}
              query={{ filters: apiFilters, search: query.search, sort: query.sort }}
              total={meta.total}
              selectedIds={Object.keys(selection)}
              pageIds={(rows.data?.rows ?? []).map((r) => r.id)}
              labelOf={(id) => {
                const row = rows.data?.rows.find((r) => r.id === id);
                return row ? config.rowLabel(row) : undefined;
              }}
              onSelect={(ids) => setSelection(Object.fromEntries(ids.map((id) => [id, true as const])))}
            />
          ) : undefined
        }
        toolbar={
          <>
            <div className="flex min-w-0 flex-wrap items-center gap-2 max-md:w-full">
              <ListSearch label={tx.searchFor(config.itemLabel)} placeholder={config.searchPlaceholder} value={query.search} onChange={list.setSearch} />
              {filters.length ? <FilterToggle panel={panel} count={filtersApplied} controlsId={`${config.id}-filters`} /> : null}
              <span className="text-[13px] whitespace-nowrap text-ink-2" aria-live="polite">
                <b className="font-semibold text-ink tabular-nums">{meta ? meta.total.toLocaleString('en-US') : '…'}</b>{' '}
                {meta?.total === 1 ? config.singular : config.itemLabel}
              </span>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <SavedViewsMenu
                views={saved.views}
                onApply={(v) => {
                  list.applyView({ filters: v.filters, search: v.search, sort: v.sort });
                  if (v.columns) setVisibility(v.columns);
                }}
                onSave={(name) => saved.save(name, { search: query.search, filters: query.filters, sort: query.sort, columns: visibility })}
                onDelete={saved.remove}
              />
              <ExportMenu
                resource={config.resource}
                source={exportSource}
                filtersApplied={filtersApplied}
                query={{ filters: apiFilters, search: query.search, sort: query.sort }}
                formats={EXCEL_ONLY}
                disabledReason={permissions.includes('exchange.export.export') ? undefined : tx.noExports}
              />
              <ColumnSettings columns={config.columns} value={visibility} onChange={setVisibility} />
            </div>
          </>
        }
        filterBar={
          filters.length ? (
            <FilterBar id={`${config.id}-filters`} fields={filters} values={query.filters} onApply={(v: FilterValues) => list.applyFilters(v)} panel={panel} />
          ) : undefined
        }
        activeFilters={
          <ActiveFilters
            fields={filters}
            values={query.filters}
            search={query.search}
            onRemove={list.removeFilter}
            onClearSearch={() => list.setSearch('')}
            onClearAll={list.clearFilters}
          />
        }
        pagination={
          status === 'ready' && meta && meta.total > 0 ? (
            <Pagination
              page={query.page}
              pageSize={query.pageSize}
              total={meta.total}
              itemLabel={config.itemLabel}
              onPageChange={list.setPage}
              onPageSizeChange={(s) => {
                setPrefSize(String(s));
                list.setPageSize(s);
              }}
            />
          ) : null
        }
      >
        <DataTable
          label={config.title}
          columns={config.columns}
          rows={rows.data?.rows ?? (EMPTY as T[])}
          getRowId={(r) => r.id}
          rowLabel={config.rowLabel}
          status={status}
          error={rows.error}
          onRetry={() => rows.refetch()}
          isFetching={rows.isFetching && !rows.isPending}
          sort={query.sort}
          onSortChange={list.setSort}
          columnVisibility={visibility}
          onColumnVisibilityChange={setVisibility}
          {...(config.bulk ? { selection, onSelectionChange: setSelection } : {})}
          skeletonRows={Math.min(query.pageSize, 8)}
          empty={
            hasFilters ? (
              <EmptyState
                title={tx.noMatches(config.itemLabel)}
                action={
                  <Button size="sm" onClick={list.clearFilters}>
                    {tx.clearFilters}
                  </Button>
                }
              />
            ) : (
              <EmptyState title={tx.noneYet(config.itemLabel)} />
            )
          }
          rowActions={{
            primary: (r) =>
              config.openHref
                ? { id: 'open', label: tx.open, icon: FolderOpen, onSelect: () => router.push(config.openHref!(r)) }
                : config.rowAction
                  ? {
                      id: 'act',
                      label: config.rowAction.label,
                      icon: Pencil,
                      onSelect: () => {
                        setPicked(r);
                        router.push(hrefWith('act', r.id));
                      },
                    }
                  : config.appendOnly || config.readOnly?.(r) || !canCreate
                    ? {
                        id: 'open',
                        label: tx.view,
                        icon: Pencil,
                        onSelect: () => {
                          setPicked(r);
                          router.push(hrefWith('view', r.id));
                        },
                      }
                    : {
                        id: 'open',
                        label: tx.edit,
                        icon: Pencil,
                        onSelect: () => {
                          setPicked(r);
                          router.push(hrefWith('edit', r.id));
                        },
                      },
          }}
        />
      </ListWorkspace>
      {viewId && targetRow ? (
        <MasterEditor key={viewId} mode="view" config={config} row={targetRow} canEdit={false} back={back} onClose={closeEditor} onSaved={onSaved} />
      ) : null}
      {config.rowAction && actId && targetRow ? (
        <MasterEditor
          key={actId}
          mode="dialog"
          config={config}
          row={targetRow}
          canEdit={canAct}
          deniedReason={actDenied}
          back={back}
          onClose={closeEditor}
          onSaved={onSaved}
        />
      ) : null}
    </EnterprisePage>
  );
}

/** Several master resources behind one navigation item (e.g. Plants & Warehouses), switched with `?show=<id>`. */
export type MasterGroup = { title: string; parts: MasterResource<MasterRow>[] };

export function MasterGroupScreen({ group }: { group: MasterGroup }) {
  const tx = useText(recordText);
  const pathname = usePathname() ?? '/';
  const show = useSearchParams()?.get('show');
  const active = group.parts.find((p) => p.id === show) ?? group.parts[0]!;
  const sections =
    group.parts.length < 2 ? null : (
      <nav aria-label={tx.sections(group.title)} className="mb-4 flex gap-1 overflow-x-auto border-b border-line">
        {group.parts.map((p) => (
          <Link
            key={p.id}
            href={`${pathname}?show=${p.id}`}
            replace
            aria-current={p.id === active.id ? 'page' : undefined}
            className="-mb-px inline-flex h-10 items-center border-b-2 border-transparent px-3 text-[13.5px] font-medium whitespace-nowrap text-ink-2 no-underline hover:text-ink focus-visible:outline-2 focus-visible:outline-ring aria-[current=page]:border-accent aria-[current=page]:font-semibold aria-[current=page]:text-accent max-md:h-11"
          >
            {p.title}
          </Link>
        ))}
      </nav>
    );
  // one screen per section: the key resets list state and drawers when switching
  return <MasterScreen key={active.id} config={active} heading={{ title: group.title, sections }} />;
}
