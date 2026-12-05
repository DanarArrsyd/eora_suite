<?php

declare(strict_types=1);

namespace App\Modules\Planning\ControlTower;

use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;
use stdClass;

/**
 * `ct.weekly_demand` — CT-9 weekly demand, the MPS netting bucket (doc 19 §7, BR-DEM-07/08/13, D-040, D-041, D-146):
 * one row per plant × customer part × ISO week (Monday). Firm required = required of the schedule lines due that week
 * (FIRM, partially fulfilled, fulfilled; a superseded revision counts what it delivered — ForecastLinesQuery::FIRM);
 * firm outstanding = required − delivered of the open lines; forecast = the ACTIVE forecast of that customer part and
 * week; net forecast = max(0, forecast − firm required); outstanding demand = firm outstanding + net forecast.
 * Weeks from the current one, and earlier weeks still outstanding. Read with `planning.control_tower.view`.
 */
final class WeeklyDemandQuery extends QueryDefinition
{
    public const array NUMBERS = ['firmRequired', 'firmOutstanding', 'forecast', 'netForecast', 'outstandingDemand'];

    public function resource(): string
    {
        return 'ct.weekly_demand';
    }

    public function permission(): string
    {
        return 'planning.control_tower.view';
    }

    /** The modules behind the columns (firm demand and forecast): a reader without one sees the overview card locked and this list refused (D-146 D-6). */
    public function alsoRequires(): array
    {
        return ['demand.sales_order.view', 'demand.forecast.view'];
    }

    public function from(): string
    {
        // ForecastLinesQuery::FIRM reads the forecast line `l`: the firm side here is the same rule, grouped per week
        $firm = "select s.tenant_id, s.plant_id, ol.customer_id, ol.customer_item_id, ol.item_id, date_trunc('week', s.requirement_date)::date as week_start,
                        sum(case when s.status = 'SUPERSEDED' then dl.qty else s.required_qty end) as required,
                        sum(case when s.status in ('FIRM', 'PARTIALLY_FULFILLED') then greatest(s.required_qty - dl.qty, 0) else 0 end) as outstanding
                   from delivery_schedule_lines s
                   join sales_order_lines ol on ol.tenant_id = s.tenant_id and ol.id = s.so_line_id
                   cross join lateral (select ".CtSql::DELIVERED." as qty) dl
                  where s.status in ('FIRM', 'PARTIALLY_FULFILLED', 'FULFILLED', 'SUPERSEDED')
                  group by 1, 2, 3, 4, 5, 6";
        $forecast = "select l.tenant_id, l.plant_id, l.customer_id, l.customer_item_id, l.item_id, l.week_start, sum(l.qty) as qty
                       from forecast_lines l join forecast_versions f on f.tenant_id = l.tenant_id and f.id = l.forecast_version_id and f.status = 'ACTIVE'
                      group by 1, 2, 3, 4, 5, 6";

        return "(select x.* from (select coalesce(fi.tenant_id, fc.tenant_id) as tenant_id, coalesce(fi.plant_id, fc.plant_id) as plant_id,
                        coalesce(fi.customer_id, fc.customer_id) as customer_id, coalesce(fi.customer_item_id, fc.customer_item_id) as customer_item_id,
                        coalesce(fi.item_id, fc.item_id) as item_id, coalesce(fi.week_start, fc.week_start) as week_start,
                        coalesce(fi.required, 0) as required, coalesce(fi.outstanding, 0) as outstanding, coalesce(fc.qty, 0) as forecast,
                        greatest(coalesce(fc.qty, 0) - coalesce(fi.required, 0), 0) as net,
                        md5(concat_ws('|', coalesce(fi.plant_id, fc.plant_id), coalesce(fi.customer_item_id, fc.customer_item_id),
                                      coalesce(fi.week_start, fc.week_start)))::uuid as id
                   from ({$firm}) fi
                   full join ({$forecast}) fc on fc.tenant_id = fi.tenant_id and fc.plant_id = fi.plant_id and fc.customer_item_id = fi.customer_item_id
                                            and fc.week_start = fi.week_start) x
                  where x.week_start >= date_trunc('week', ".CtSql::TODAY.')::date or x.outstanding > 0) d
                 join plants p on p.tenant_id = d.tenant_id and p.id = d.plant_id
                 join customers c on c.tenant_id = d.tenant_id and c.id = d.customer_id
                 join customer_items ci on ci.tenant_id = d.tenant_id and ci.id = d.customer_item_id
                 join items i on i.tenant_id = d.tenant_id and i.id = d.item_id';
    }

    public function idColumn(): string
    {
        return 'd.id';
    }

    public function plantColumn(): string
    {
        return 'd.plant_id';
    }

    public function companyColumn(): string
    {
        return 'p.company_id';
    }

    public function fields(): array
    {
        return [
            new Field('id', 'd.id', Field::UUID),
            new Field('bucket', "to_char(d.week_start, 'IYYY-\"W\"IW')", sortable: true),
            new Field('bucketStart', 'd.week_start::text', Field::DATE, sortable: true, filterable: true),
            new Field('plantId', 'd.plant_id', Field::UUID, filterable: true),
            new Field('plant', 'p.code'),
            new Field('customerId', 'd.customer_id', Field::UUID, filterable: true),
            new Field('customer', 'c.code', sortable: true),
            new Field('customerName', 'c.name'),
            new Field('customerPart', 'ci.customer_part_no'),
            new Field('itemId', 'd.item_id', Field::UUID, filterable: true),
            new Field('part', 'i.code', sortable: true, search: 'prefix', searchSql: self::itemMatch('d.item_id', 'code')),
            new Field('partName', 'i.name'),
            new Field('firmRequired', 'trim_scale(d.required)::text'),
            new Field('firmOutstanding', 'trim_scale(d.outstanding)::text', sortable: true),
            new Field('forecast', 'trim_scale(d.forecast)::text'),
            new Field('netForecast', 'trim_scale(d.net)::text'),
            new Field('outstandingDemand', 'trim_scale(d.outstanding + d.net)::text', sortable: true),
            new Field('matchStatus', "case when d.forecast > 0 and d.required > 0 then 'MATCHED' when d.forecast > 0 then 'FORECAST_ONLY' else 'NO_FORECAST' end",
                Field::ENUM, filterable: true, options: ['MATCHED', 'NO_FORECAST', 'FORECAST_ONLY']),
        ];
    }

    public function row(stdClass $row): array
    {
        return CtSql::numbers((array) $row, self::NUMBERS);
    }

    public function title(): string
    {
        return 'Weekly demand';
    }

    public function exportColumns(): array
    {
        return [
            new ExportColumn('Week', 'bucket'),
            new ExportColumn('Week start', 'bucketStart', ExportColumn::DATE),
            new ExportColumn('Customer', 'customer'),
            new ExportColumn('Customer part', 'customerPart'),
            new ExportColumn('Part', 'part'),
            new ExportColumn('Firm required', 'firmRequired', ExportColumn::DECIMAL),
            new ExportColumn('Firm outstanding', 'firmOutstanding', ExportColumn::DECIMAL),
            new ExportColumn('Forecast', 'forecast', ExportColumn::DECIMAL),
            new ExportColumn('Net forecast', 'netForecast', ExportColumn::DECIMAL),
            new ExportColumn('Outstanding demand', 'outstandingDemand', ExportColumn::DECIMAL),
            new ExportColumn('Match', 'matchStatus'),
        ];
    }

    public function defaultSort(): array
    {
        return [['bucketStart', false], ['part', false]];
    }
}
