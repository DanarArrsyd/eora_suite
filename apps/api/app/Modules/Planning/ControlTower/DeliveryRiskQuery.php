<?php

declare(strict_types=1);

namespace App\Modules\Planning\ControlTower;

use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;
use stdClass;

/**
 * `ct.delivery_risk` — CT-8 Shortage & Delivery Risk (doc 19 §3, D-043, D-146): one row per open delivery schedule line
 * with its projected supply before the due date, each class in its own column (CtSql::risk()). At risk when the
 * projection does not cover the outstanding quantity; reasons NO_WO (no released work order for the part),
 * MATERIAL_SHORT (a released WO of the part due by then is short of material, D-4), QC_BACKLOG (Pending QC would cover
 * part of the gap but is never projected). Read with `planning.control_tower.view` inside the plants of its scopes.
 */
final class DeliveryRiskQuery extends QueryDefinition
{
    public const array NUMBERS = ['outstanding', 'fgAvailable', 'reserved', 'qcReleased', 'pendingQc', 'plannedOutput', 'earlierDemand', 'projected', 'gap'];

    public function resource(): string
    {
        return 'ct.delivery_risk';
    }

    public function permission(): string
    {
        return 'planning.control_tower.view';
    }

    /** The modules behind the columns (demand, stock and work-order supply): a reader without one sees the overview card locked and this list refused (D-146 D-6). */
    public function alsoRequires(): array
    {
        return ['demand.sales_order.view', 'inventory.stock.view', 'planning.wo.view'];
    }

    public function from(): string
    {
        return CtSql::risk().' r
                 join plants p on p.tenant_id = r.tenant_id and p.id = r.plant_id
                 join customers c on c.tenant_id = r.tenant_id and c.id = r.customer_id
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
            new Field('id', 'r.id', Field::UUID),
            new Field('scheduleRef', "r.so_no || ' ' || r.so_line_no || '/' || r.schedule_no"),
            new Field('revision', 'r.revision', Field::INTEGER),
            new Field('dueDate', 'r.requirement_date::text', Field::DATE, sortable: true, filterable: true),
            new Field('plantId', 'r.plant_id', Field::UUID, filterable: true),
            new Field('plant', 'p.code'),
            new Field('customerId', 'r.customer_id', Field::UUID, filterable: true),
            new Field('customer', 'c.code', sortable: true),
            new Field('customerName', 'c.name'),
            new Field('itemId', 'r.item_id', Field::UUID, filterable: true),
            new Field('part', 'i.code', sortable: true, search: 'prefix', searchSql: self::itemMatch('r.item_id', 'code')),
            new Field('partName', 'i.name'),
            new Field('soNo', 'r.so_no', search: 'prefix'),
            new Field('soLine', 'r.so_line_no', Field::INTEGER),
            new Field('outstanding', 'trim_scale(r.outstanding)', sortable: true),
            new Field('fgAvailable', 'trim_scale(r.fg)'),
            // FG already allocated or staged for this line (part of fgAvailable; held for no other line)
            new Field('reserved', 'trim_scale(r.reserved)'),
            new Field('qcReleased', 'trim_scale(r.qc)'),
            new Field('pendingQc', 'trim_scale(r.pending)'),
            new Field('plannedOutput', 'trim_scale(r.planned)'),
            new Field('earlierDemand', 'trim_scale(r.earlier)'),
            new Field('projected', 'trim_scale(r.projected)'),
            new Field('gap', 'trim_scale(r.gap)', sortable: true),
            new Field('atRisk', '(r.gap > 0)', Field::BOOLEAN, filterable: true),
            // the "At risk ≤ 7 days" view: at risk and due within a week of the business date
            new Field('dueWithin7', '(r.requirement_date <= '.CtSql::TODAY.' + 7)', Field::BOOLEAN, filterable: true),
            new Field('noWo', '(r.open_wos = 0)', Field::BOOLEAN),
            new Field('materialShort', 'r.material_short', Field::BOOLEAN),
        ];
    }

    public function row(stdClass $row): array
    {
        $r = CtSql::numbers((array) $row, self::NUMBERS);
        $reasons = [];
        if ($r['atRisk']) {
            if ($r['noWo']) {
                $reasons[] = 'NO_WO';
            }
            if ($r['materialShort']) {
                $reasons[] = 'MATERIAL_SHORT';
            }
            if ($r['pendingQc'] > 0) {
                $reasons[] = 'QC_BACKLOG';
            }
        }
        unset($r['noWo'], $r['materialShort']);

        return [...$r, 'reasons' => $reasons];
    }

    public function title(): string
    {
        return 'Shortage and delivery risk';
    }

    public function exportColumns(): array
    {
        return [
            new ExportColumn('Due date', 'dueDate', ExportColumn::DATE),
            new ExportColumn('Schedule line', 'scheduleRef'),
            new ExportColumn('Customer', 'customer'),
            new ExportColumn('Part', 'part'),
            new ExportColumn('Outstanding', 'outstanding', ExportColumn::DECIMAL),
            new ExportColumn('FG available', 'fgAvailable', ExportColumn::DECIMAL),
            new ExportColumn('QC released', 'qcReleased', ExportColumn::DECIMAL),
            new ExportColumn('Planned output', 'plannedOutput', ExportColumn::DECIMAL),
            new ExportColumn('Earlier demand', 'earlierDemand', ExportColumn::DECIMAL),
            new ExportColumn('Projected', 'projected', ExportColumn::DECIMAL),
            new ExportColumn('Pending QC (not projected)', 'pendingQc', ExportColumn::DECIMAL),
            new ExportColumn('Gap', 'gap', ExportColumn::DECIMAL),
        ];
    }

    public function defaultSort(): array
    {
        return [['dueDate', false]];
    }
}
