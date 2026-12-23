<?php

declare(strict_types=1);

namespace App\Modules\Planning\ControlTower;

use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;

/**
 * `inventory.part_stock_demand` — Part Stock with the kanban of the day, for readers who also hold the demand permission
 * (doc 57 §3): the schedule lines due today with what was shipped on them, and what is still open from earlier days. A
 * superseded line counts for what it delivered; its open quantity stands on the lines that replaced it (D-038, D-122).
 */
final class PartStockDemandQuery extends PartStockQuery
{
    public function resource(): string
    {
        return 'inventory.part_stock_demand';
    }

    public function alsoRequires(): array
    {
        return ['demand.sales_order.view'];
    }

    public function from(): string
    {
        return parent::from().'
                 cross join lateral (
                   select coalesce(sum(o.required_qty) filter (where o.requirement_date = o.today), 0) as today_qty,
                          coalesce(sum(o.delivered) filter (where o.requirement_date = o.today), 0) as today_delivered,
                          coalesce(sum(greatest(o.required_qty - o.delivered, 0)) filter (where o.requirement_date = o.today), 0) as today_left,
                          coalesce(sum(greatest(o.required_qty - o.delivered, 0)) filter (where o.requirement_date < o.today), 0) as overdue
                     from (select s.requirement_date, case when s.status = \'SUPERSEDED\' then dl.qty else s.required_qty end as required_qty, dl.qty as delivered, d.today
                             from (select '.CtSql::TODAY." as today) d
                             join delivery_schedule_lines s on s.plant_id = p.id and s.requirement_date <= d.today
                              and (s.status in ('FIRM', 'PARTIALLY_FULFILLED') or (s.status in ('FULFILLED', 'SUPERSEDED') and s.requirement_date = d.today))
                             join sales_order_lines ol on ol.id = s.so_line_id and ol.item_id = i.id
                             cross join lateral (select ".CtSql::DELIVERED.' as qty) dl) o) dm';
    }

    public function fields(): array
    {
        return [
            ...parent::fields(),
            new Field('kanbanToday', 'trim_scale(dm.today_qty)', sortable: true),
            new Field('deliveredToday', 'trim_scale(dm.today_delivered)'),
            new Field('remainingToday', 'trim_scale(dm.today_left)', sortable: true),
            new Field('overdue', 'trim_scale(dm.overdue)', sortable: true),
            new Field('shortForKanban', '(st.fg < dm.today_left + dm.overdue)', Field::BOOLEAN, filterable: true),
        ];
    }

    public function exportColumns(): array
    {
        return [
            ...parent::exportColumns(),
            new ExportColumn('Overdue', 'overdue', ExportColumn::DECIMAL),
            new ExportColumn('Kanban today', 'kanbanToday', ExportColumn::DECIMAL),
            new ExportColumn('Delivered', 'deliveredToday', ExportColumn::DECIMAL),
            new ExportColumn('Remaining', 'remainingToday', ExportColumn::DECIMAL),
        ];
    }
}
