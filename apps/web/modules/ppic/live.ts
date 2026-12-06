'use client';

import { api, call } from '@eora/features/auth';
import type { FilterValues, ListQuery, ListResult, ListSource } from '@eora/features/data';
import { queryString } from '@/modules/master/source';
import {
  CT_RESOURCES,
  type FgAvailabilityRow,
  type OverviewResult,
  type OverviewSource,
  type WeeklyDemandRow,
  type DeliveryRiskRow,
  type WoProgressRow,
} from './contracts';

/*
 * Live Control Tower sources (M5 step 10, D-146): the M5-D8 screens read GET /api/v1/query/ct.* and the overview reads
 * GET /api/v1/planning/control-tower/overview. The server computes every business value; a status tab is a set of
 * server filters, never a client-side predicate. Other screens keep their typed mock sources and the "Mock data" label.
 */

type Envelope = { data: unknown[]; meta: { total: number; asOf: string; timezone: string } };

/** Status tab → the server filters it stands for. `all` adds nothing. */
export type ViewFilters = Record<string, Record<string, string>>;

const withView = (filters: FilterValues, views: ViewFilters, view: string): FilterValues => ({ ...filters, ...(views[view] ?? {}) });

async function fetchList(
  resource: string,
  query: Pick<ListQuery, 'filters' | 'search' | 'sort' | 'page' | 'pageSize'>,
  signal?: AbortSignal,
): Promise<Envelope> {
  const qs = queryString(query);
  return (await call(() => api.GET('/query/{resource}', { params: { path: { resource } }, querySerializer: () => qs, signal }))) as Envelope;
}

/** A live list that also tells which server filters a query stands for (its tab included), so an export matches the list. */
export type LiveListSource<T> = ListSource<T> & { filtersFor(query: Pick<ListQuery, 'filters' | 'view'>): FilterValues };

export function isLiveListSource<T>(source: ListSource<T>): source is LiveListSource<T> {
  return 'filtersFor' in source;
}

export function ctQuerySource<T>(resource: string, views: ViewFilters): LiveListSource<T> {
  return {
    resource,
    isMock: false,
    filtersFor: (query) => withView(query.filters, views, query.view),
    async list(query, signal): Promise<ListResult<T>> {
      const page = await fetchList(resource, { ...query, filters: withView(query.filters, views, query.view) }, signal);
      return { rows: page.data as T[], meta: { total: page.meta.total, asOf: page.meta.asOf, timezone: page.meta.timezone } };
    },
    // one count per tab, each the same query with that tab's filters (page size 1: only the total is read)
    async viewCounts(query, signal) {
      const entries = await Promise.all(
        ['all', ...Object.keys(views)].map(async (view) => {
          const page = await fetchList(
            resource,
            { filters: withView(query.filters, views, view), search: query.search, sort: [], page: 1, pageSize: 1 },
            signal,
          );
          return [view, page.meta.total] as const;
        }),
      );
      return Object.fromEntries(entries);
    },
  };
}

export const LIVE_VIEWS = {
  deliveryRisk: { atRisk: { atRisk: 'true' }, next7: { atRisk: 'true', dueWithin7: 'true' }, covered: { atRisk: 'false' } },
  woProgress: { active: { open: 'true' }, materialShort: { short: 'true' }, unmeasured: { unmeasured: 'true' }, closed: { status: 'CLOSED' } },
  fgAvailability: { available: { hasAvailable: 'true' }, blocked: { hasBlocked: 'true' }, incoming: { hasIncoming: 'true' }, atRisk: { atRiskDemand: 'true' } },
} satisfies Record<string, ViewFilters>;

/** The overview narrowed by the page's customer / part filters (ids). */
export const liveOverviewSource: OverviewSource = {
  resource: CT_RESOURCES.overview,
  isMock: false,
  async get(filters, signal) {
    const filter: Record<string, string> = {};
    if (filters.customer) filter['filter[customerId]'] = filters.customer;
    if (filters.part) filter['filter[itemId]'] = filters.part;
    const qs = new URLSearchParams(filter).toString();
    const res = (await call(() => api.GET('/planning/control-tower/overview', { querySerializer: () => qs, signal } as never))) as {
      data: Omit<OverviewResult, 'meta'>;
      meta: OverviewResult['meta'];
    };
    return { ...res.data, meta: res.meta };
  },
};

export const liveSources = {
  overview: liveOverviewSource,
  weeklyDemand: ctQuerySource<WeeklyDemandRow>(CT_RESOURCES.weeklyDemand, {}),
  deliveryRisk: ctQuerySource<DeliveryRiskRow>(CT_RESOURCES.deliveryRisk, LIVE_VIEWS.deliveryRisk),
  woProgress: ctQuerySource<WoProgressRow>(CT_RESOURCES.woProgress, LIVE_VIEWS.woProgress),
  fgAvailability: ctQuerySource<FgAvailabilityRow>(CT_RESOURCES.fgAvailability, LIVE_VIEWS.fgAvailability),
};
