<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Queries;

use App\Modules\Delivery\Http\CustomerReturnController;
use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `delivery.customer_returns` — goods back from customers (A10, doc 45 §3.1), one row per return with its shipment, item,
 * quantity, reason and what its replacement obligation stands at. Read with `delivery.customer_return.view` inside the
 * plants of its scopes.
 */
final class CustomerReturnsQuery extends QueryDefinition
{
    public const array STATUSES = ['POSTED', 'REVERSED'];

    public const array STATUS_LABELS = ['POSTED' => 'Posted', 'REVERSED' => 'Reversed'];

    public const array REASON_LABELS = ['RUST' => 'Rust', 'DENT' => 'Dent / deformed', 'DIMENSION' => 'Dimension / spec', 'SURFACE' => 'Surface defect',
        'WRONG_ITEM' => 'Wrong item', 'QTY_DIFF' => 'Quantity difference', 'OTHER' => 'Other'];

    public const array OBLIGATION_LABELS = ['OPEN' => 'Open', 'PARTIALLY_REPLACED' => 'Partially replaced', 'REPLACED' => 'Replaced',
        'CANCELLED' => 'Cancelled', 'VOIDED' => 'Voided'];

    public function resource(): string
    {
        return 'delivery.customer_returns';
    }

    public function permission(): string
    {
        return 'delivery.customer_return.view';
    }

    public function from(): string
    {
        return 'customer_returns r
                 join inventory_documents d on d.tenant_id = r.tenant_id and d.id = r.document_id
                 join plants p on p.tenant_id = r.tenant_id and p.id = r.plant_id
                 join customers c on c.tenant_id = r.tenant_id and c.id = r.customer_id
                 join inventory_documents s on s.tenant_id = r.tenant_id and s.id = r.shipment_document_id
                 join items i on i.tenant_id = r.tenant_id and i.id = r.item_id
                 join uoms u on u.tenant_id = i.tenant_id and u.id = i.base_uom_id
                 left join replacement_obligations o on o.tenant_id = r.tenant_id and o.return_document_id = r.document_id
                 cross join lateral (select coalesce(sum(m.qty_signed), 0) as qty from inventory_movements m
                                      where m.tenant_id = d.tenant_id and m.document_id = d.id and m.qty_signed > 0) x
                 left join users up on up.id = d.posted_by';
    }

    public function filterFrom(): string
    {
        return 'customer_returns r
                 join inventory_documents d on d.tenant_id = r.tenant_id and d.id = r.document_id
                 join plants p on p.tenant_id = r.tenant_id and p.id = r.plant_id
                 left join replacement_obligations o on o.tenant_id = r.tenant_id and o.return_document_id = r.document_id';
    }

    public function idColumn(): string
    {
        return 'r.document_id';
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
            new Field('id', 'r.document_id', Field::UUID, filterable: true),
            new Field('code', 'd.doc_no', sortable: true, search: 'prefix'),
            new Field('status', 'd.status', Field::ENUM, filterable: true, options: self::STATUSES),
            new Field('plantId', 'r.plant_id', Field::UUID, filterable: true),
            new Field('plantCode', 'p.code'),
            new Field('customerId', 'r.customer_id', Field::UUID, filterable: true),
            new Field('customerCode', 'c.code'),
            new Field('customerName', 'c.name'),
            new Field('shipmentId', 'r.shipment_document_id', Field::UUID, filterable: true),
            new Field('shipmentCode', 's.doc_no'),
            new Field('itemId', 'r.item_id', Field::UUID, filterable: true),
            new Field('itemCode', 'i.code', sortable: true, search: 'prefix'),
            new Field('itemName', 'i.name', search: 'contains'),
            new Field('qty', 'trim_scale(x.qty)::text'),
            new Field('uomCode', 'u.code'),
            new Field('reasonCode', 'r.reason_code', Field::ENUM, filterable: true, options: CustomerReturnController::REASONS),
            new Field('reasonNote', 'r.reason_note'),
            new Field('customerDocNo', 'r.customer_doc_no'),
            new Field('obligationId', 'o.id', Field::UUID),
            new Field('obligationStatus', 'o.status', Field::ENUM, filterable: true, options: array_keys(self::OBLIGATION_LABELS)),
            new Field('needDate', 'o.need_date::text', sortable: true),
            new Field('postedByName', 'up.display_name'),
            new Field('postedAt', 'd.posted_at', Field::INSTANT, sortable: true),
            new Field('version', 'd.version', Field::INTEGER),
        ];
    }

    public function title(): string
    {
        return 'Customer returns';
    }

    public function exportColumns(): array
    {
        return [
            new ExportColumn('Return', 'code'),
            new ExportColumn('Status', 'status', labels: self::STATUS_LABELS),
            new ExportColumn('Plant', 'plantCode'),
            new ExportColumn('Customer', 'customerCode'),
            new ExportColumn('Shipment', 'shipmentCode'),
            new ExportColumn('Item', 'itemCode'),
            new ExportColumn('Item name', 'itemName'),
            new ExportColumn('Returned', 'qty'),
            new ExportColumn('Unit', 'uomCode'),
            new ExportColumn('Reason', 'reasonCode', labels: self::REASON_LABELS),
            new ExportColumn('Reason note', 'reasonNote'),
            new ExportColumn('Customer document', 'customerDocNo'),
            new ExportColumn('Replacement', 'obligationStatus', labels: self::OBLIGATION_LABELS),
            new ExportColumn('Replacement needed', 'needDate'),
            new ExportColumn('Posted by', 'postedByName'),
        ];
    }

    public function defaultSort(): array
    {
        return [['postedAt', true]];
    }
}
