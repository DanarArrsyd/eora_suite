<?php

declare(strict_types=1);

namespace App\Modules\Planning\Queries;

use App\Modules\Core\Queries\PartIdentity;
use App\Platform\Export\ExportColumn;
use App\Platform\Export\Labels;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `planning.routings` — routings of the plants in the caller's `master.routing.view` scopes, with the version in effect
 * today (tenant calendar) and the open draft or submission, if any.
 */
final class RoutingsQuery extends QueryDefinition
{
    public function resource(): string
    {
        return 'planning.routings';
    }

    public function permission(): string
    {
        return 'master.routing.view';
    }

    public function from(): string
    {
        return "routings r
                 join plants p on p.tenant_id = r.tenant_id and p.id = r.plant_id
                 join items i on i.tenant_id = r.tenant_id and i.id = r.item_id
                 join tenants t on t.id = r.tenant_id
                 left join lateral (
                   select v.id, v.version_no, v.effective_from, v.standard_yield,
                          (select count(*) from routing_operations o where o.routing_version_id = v.id) as op_count
                     from routing_versions v
                    where v.routing_id = r.id and v.status in ('APPROVED', 'SUPERSEDED')
                      and v.effective_from <= (now() at time zone t.timezone)::date
                      and (v.effective_to is null or v.effective_to >= (now() at time zone t.timezone)::date)
                 ) cur on true
                 left join lateral (
                   select v.id, v.version_no, v.status from routing_versions v
                    where v.routing_id = r.id and v.status in ('DRAFT', 'SUBMITTED', 'REJECTED')
                    order by v.version_no desc limit 1
                 ) pend on true";
    }

    /** Counting and paging need neither the version in use nor the open version (shown-only laterals). */
    public function filterFrom(): string
    {
        return 'routings r
                 join plants p on p.tenant_id = r.tenant_id and p.id = r.plant_id
                 join items i on i.tenant_id = r.tenant_id and i.id = r.item_id';
    }

    public function idColumn(): string
    {
        return 'r.id';
    }

    public function plantColumn(): string
    {
        return 'r.plant_id';
    }

    public function companyColumn(): string
    {
        return 'p.company_id';
    }

    public function fields(): array
    {
        return [
            new Field('id', 'r.id', Field::UUID, filterable: true),
            new Field('code', 'r.routing_code', sortable: true, search: 'prefix'),
            new Field('routingKind', 'r.routing_kind', Field::ENUM, sortable: true, filterable: true, options: ['PRIMARY', 'ALTERNATE']),
            new Field('status', 'r.status', Field::ENUM, sortable: true, filterable: true, options: ['ACTIVE', 'INACTIVE']),
            new Field('plantId', 'r.plant_id', Field::UUID, filterable: true),
            new Field('plantCode', 'p.code', sortable: true),
            new Field('itemId', 'r.item_id', Field::UUID, filterable: true),
            new Field('itemCode', 'i.code', sortable: true, search: 'prefix', searchSql: self::itemMatch('r.item_id', 'code')),
            new Field('itemName', 'i.name', search: 'contains', searchSql: self::itemMatch('r.item_id', 'name')),
            ...PartIdentity::fields('r.item_id'),
            // B2-AT-12: `q` also finds a routing by the process of an operation (e.g. "blank" → Blanking), and the list
            // filters by a work center the routing runs on — both over versions that are not superseded
            new Field('operationProcess', 'pt.name', search: 'contains', listed: false,
                searchSql: self::operationMatch('join process_types pt on pt.id = o.process_type_id where pt.name {match}')),
            new Field('workCenterId', 'o.work_center_id', Field::UUID, filterable: true, listed: false,
                filterSql: self::operationMatch('where o.work_center_id {in}')),
            new Field('currentVersionId', 'cur.id', Field::UUID),
            new Field('currentVersionNo', 'cur.version_no', Field::INTEGER),
            new Field('currentEffectiveFrom', 'cur.effective_from::text'),
            new Field('currentStandardYield', 'cur.standard_yield::text'),
            new Field('currentOperationCount', 'cur.op_count', Field::INTEGER),
            new Field('pendingVersionId', 'pend.id', Field::UUID),
            new Field('pendingVersionNo', 'pend.version_no', Field::INTEGER),
            new Field('pendingStatus', 'pend.status'),
            new Field('updatedAt', 'r.updated_at', Field::INSTANT),
            new Field('version', 'r.version', Field::INTEGER),
        ];
    }

    public function title(): string
    {
        return 'Routings';
    }

    /** D-092: every column of the list, with the screen's headings; compound cells split into typed columns. */
    public function exportColumns(): array
    {
        return [
            new ExportColumn('Item', 'itemCode'),
            new ExportColumn('Item name', 'itemName'),
            new ExportColumn('Part no.', 'partNo'),
            new ExportColumn('Material spec', 'spec'),
            new ExportColumn('Routing', 'code'),
            new ExportColumn('Routing kind', 'routingKind', labels: Labels::ROUTING_KINDS),
            new ExportColumn('Plant', 'plantCode'),
            new ExportColumn('Version in use', 'currentVersionNo', ExportColumn::INTEGER),
            new ExportColumn('In use from', 'currentEffectiveFrom', ExportColumn::DATE),
            new ExportColumn('Standard yield %', static fn (array $r) => $r['currentStandardYield'] === null ? null : round((float) $r['currentStandardYield'] * 100, 3), ExportColumn::DECIMAL),
            new ExportColumn('Operations', 'currentOperationCount', ExportColumn::INTEGER),
            new ExportColumn('Open version', 'pendingVersionNo', ExportColumn::INTEGER),
            new ExportColumn('Open version status', 'pendingStatus', labels: Labels::VERSION_STATUS),
            new ExportColumn('Status', 'status', labels: Labels::MASTER_STATUS),
        ];
    }

    public function defaultSort(): array
    {
        return [['itemCode', false], ['code', false]];
    }

    /** Routings with an operation in a version that is not superseded, narrowed by `$where` over `o` (and its joins). */
    private static function operationMatch(string $where): string
    {
        return "r.id = any (array(select v.routing_id from routing_versions v join routing_operations o on o.routing_version_id = v.id
                 {$where} and v.status <> 'SUPERSEDED'))";
    }
}
