<?php

declare(strict_types=1);

namespace App\Modules\Production\Queries;

use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `production.rework_orders` — rework orders (A17, doc 54, D-165): goods to repair before the final QC, with what was
 * repaired so far. Read with `production.rework.view` inside the plants of its scopes.
 */
final class ReworkOrdersQuery extends QueryDefinition
{
    public const array STATUSES = ['OPEN', 'COMPLETED', 'CANCELLED'];

    public const array STATUS_LABELS = ['OPEN' => 'Open', 'COMPLETED' => 'Completed', 'CANCELLED' => 'Cancelled'];

    /** Pieces of the order's posted (not reversed) results by the status they went to. */
    private const string RESULT = "(select coalesce(sum(m.qty_signed), 0) from inventory_documents d join inventory_movements m on m.tenant_id = d.tenant_id and m.document_id = d.id
                                    where d.tenant_id = o.tenant_id and d.source_type = 'rework_order' and d.source_id = o.id and d.doc_type = 'REWORK_POSTING' and d.status = 'POSTED'
                                      and m.movement_code = 'REWORK_IN' and m.stock_status in (%s))";

    public function resource(): string
    {
        return 'production.rework_orders';
    }

    public function permission(): string
    {
        return 'production.rework.view';
    }

    public function from(): string
    {
        return 'rework_orders o
                 join plants p on p.tenant_id = o.tenant_id and p.id = o.plant_id
                 join items i on i.tenant_id = o.tenant_id and i.id = o.item_id
                 join uoms u on u.tenant_id = i.tenant_id and u.id = i.base_uom_id
                 join locations l on l.tenant_id = o.tenant_id and l.id = o.location_id
                 left join lots lt on lt.tenant_id = o.tenant_id and lt.id = o.lot_id
                 left join users uc on uc.id = o.created_by';
    }

    public function filterFrom(): string
    {
        // every sortable or searched field's join (paging sorts inside this FROM)
        return 'rework_orders o
                 join plants p on p.tenant_id = o.tenant_id and p.id = o.plant_id
                 join items i on i.tenant_id = o.tenant_id and i.id = o.item_id
                 left join lots lt on lt.tenant_id = o.tenant_id and lt.id = o.lot_id';
    }

    public function idColumn(): string
    {
        return 'o.id';
    }

    public function plantColumn(): string
    {
        return 'o.plant_id';
    }

    public function companyColumn(): string
    {
        return 'p.company_id';
    }

    public function fields(): array
    {
        return [
            new Field('id', 'o.id', Field::UUID, filterable: true),
            new Field('code', 'o.rwo_no', sortable: true, search: 'prefix'),
            new Field('status', 'o.status', Field::ENUM, sortable: true, filterable: true, options: self::STATUSES),
            new Field('plantId', 'o.plant_id', Field::UUID, filterable: true),
            new Field('plantCode', 'p.code', sortable: true),
            new Field('itemId', 'o.item_id', Field::UUID, filterable: true),
            new Field('itemCode', 'i.code', sortable: true, search: 'prefix'),
            new Field('itemName', 'i.name'),
            new Field('lotId', 'o.lot_id', Field::UUID, filterable: true),
            new Field('lotNo', 'lt.lot_no', search: 'prefix'),
            new Field('locationCode', 'l.code'),
            // W-6: goods back from the customer, released after their repair only by a second person
            new Field('customerReturn', 'o.customer_return', Field::BOOLEAN, filterable: true),
            new Field('qty', 'trim_scale(o.qty)::text'),
            new Field('goodQty', 'trim_scale('.sprintf(self::RESULT, "'PENDING_QC', 'UNRESTRICTED'").')::text'),
            new Field('rejectQty', 'trim_scale('.sprintf(self::RESULT, "'REJECTED'").')::text'),
            new Field('remainingQty', "case when o.status = 'OPEN' then trim_scale(o.qty - eora_rework_posted(o.id))::text else '0' end"),
            new Field('uomCode', 'u.code'),
            new Field('uomDecimals', 'u.decimals', Field::INTEGER),
            new Field('note', 'o.note'),
            new Field('cancelReason', 'o.cancel_reason'),
            new Field('createdByName', 'uc.display_name'),
            new Field('createdAt', 'o.created_at', Field::INSTANT, sortable: true),
            new Field('version', 'o.version', Field::INTEGER),
        ];
    }

    public function title(): string
    {
        return 'Rework orders';
    }

    /** D-092: every column of the list, with the screen's headings. */
    public function exportColumns(): array
    {
        return [
            new ExportColumn('Rework order', 'code'),
            new ExportColumn('Status', 'status', labels: self::STATUS_LABELS),
            new ExportColumn('Plant', 'plantCode'),
            new ExportColumn('Part', 'itemCode'),
            new ExportColumn('Part name', 'itemName'),
            new ExportColumn('Lot', 'lotNo'),
            new ExportColumn('Location', 'locationCode'),
            new ExportColumn('Ordered', 'qty', ExportColumn::DECIMAL),
            new ExportColumn('Good', 'goodQty', ExportColumn::DECIMAL),
            new ExportColumn('Rejected', 'rejectQty', ExportColumn::DECIMAL),
            new ExportColumn('Remaining', 'remainingQty', ExportColumn::DECIMAL),
            new ExportColumn('Unit', 'uomCode'),
            new ExportColumn('Created by', 'createdByName'),
        ];
    }

    public function defaultSort(): array
    {
        return [['createdAt', true]];
    }
}
