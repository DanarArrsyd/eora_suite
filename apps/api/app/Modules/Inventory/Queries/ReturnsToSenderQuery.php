<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Queries;

use App\Modules\Inventory\Http\ReturnToSenderController;
use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `materials.returns_to_sender` — raw material sent back to its supplier or owner customer (A10 PR-4, doc 45 §3.5): requests
 * waiting for approval, posted, rejected and reversed. Read with `materials.return_to_sender.view`, or by an approver with
 * `materials.return_to_sender.approve`, inside the plants of those scopes.
 */
final class ReturnsToSenderQuery extends QueryDefinition
{
    public const array REASON_LABELS = ['RUST' => 'Rust', 'DENT' => 'Dent / deformed', 'DIMENSION' => 'Dimension / spec', 'SURFACE' => 'Surface defect',
        'WRONG_ITEM' => 'Wrong item', 'QTY_DIFF' => 'Quantity difference', 'OTHER' => 'Other'];

    private const string BASE = "inventory_documents d
                 cross join lateral (select d.request -> 'legs' -> 0 as leg) x
                 join items i on i.tenant_id = d.tenant_id and i.id = (x.leg ->> 'itemId')::uuid
                 join plants p on p.tenant_id = d.tenant_id and p.id = d.plant_id and d.doc_type = 'RETURN_TO_SENDER'";

    public function resource(): string
    {
        return 'materials.returns_to_sender';
    }

    public function permission(): string
    {
        return 'materials.return_to_sender.view';
    }

    public function permissions(): array
    {
        return ['materials.return_to_sender.view', 'materials.return_to_sender.approve'];
    }

    public function from(): string
    {
        return self::BASE."
                 join uoms u on u.tenant_id = i.tenant_id and u.id = i.base_uom_id
                 join locations l on l.tenant_id = d.tenant_id and l.id = (x.leg ->> 'locationId')::uuid
                 left join lots lt on lt.tenant_id = d.tenant_id and lt.id = (x.leg ->> 'lotId')::uuid
                 left join customers c on d.source_type = 'customer' and c.tenant_id = d.tenant_id and c.id = d.source_id
                 left join suppliers s on d.source_type = 'supplier' and s.tenant_id = d.tenant_id and s.id = d.source_id
                 left join users ur on ur.id = d.requested_by
                 left join users ud on ud.id = d.decided_by";
    }

    public function filterFrom(): string
    {
        return self::BASE;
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
            new Field('id', 'd.id', Field::UUID, filterable: true),
            new Field('code', 'd.doc_no', sortable: true, search: 'prefix'),
            new Field('status', 'd.status', Field::ENUM, sortable: true, filterable: true, options: AdjustmentsQuery::STATUSES),
            new Field('plantId', 'd.plant_id', Field::UUID, filterable: true),
            new Field('plantCode', 'p.code', sortable: true),
            new Field('effectiveDate', 'd.effective_date::text', sortable: true),
            new Field('senderKind', 'd.source_type', Field::ENUM, filterable: true, options: ['supplier', 'customer']),
            new Field('senderCode', 'coalesce(c.code, s.code)'),
            new Field('senderName', 'coalesce(c.name, s.name)'),
            new Field('receiptCode', "d.request ->> 'receiptDocNo'"),
            new Field('reasonCode', 'd.reason_code', Field::ENUM, filterable: true, options: ReturnToSenderController::REASONS),
            new Field('note', 'd.note'),
            new Field('itemId', 'i.id', Field::UUID, filterable: true),
            new Field('itemCode', 'i.code', sortable: true, search: 'prefix', searchSql: self::itemMatch("(x.leg ->> 'itemId')::uuid", 'code')),
            new Field('itemName', 'i.name', search: 'contains', searchSql: self::itemMatch("(x.leg ->> 'itemId')::uuid", 'name')),
            new Field('lotNo', 'lt.lot_no'),
            new Field('supplierLotNo', 'lt.supplier_lot_no'),
            new Field('locationCode', 'l.code'),
            new Field('stockStatus', "x.leg ->> 'stockStatus'", Field::ENUM, options: StockQuery::STATUSES),
            new Field('qty', "trim_scale(abs((x.leg ->> 'qty')::numeric))::text"),
            new Field('uomCode', 'u.code'),
            new Field('requestedById', 'd.requested_by', Field::UUID),
            new Field('requestedByName', 'ur.display_name'),
            new Field('submittedAt', 'd.submitted_at', Field::INSTANT, sortable: true),
            new Field('decidedByName', 'ud.display_name'),
            new Field('decidedAt', 'd.decided_at', Field::INSTANT),
            new Field('rejectReason', 'd.reject_reason'),
            new Field('version', 'd.version', Field::INTEGER),
        ];
    }

    public function title(): string
    {
        return 'Returns to sender';
    }

    public function exportColumns(): array
    {
        return [
            new ExportColumn('Return', 'code'),
            new ExportColumn('Status', 'status', labels: AdjustmentsQuery::STATUS_LABELS),
            new ExportColumn('Date', 'effectiveDate', ExportColumn::DATE),
            new ExportColumn('Plant', 'plantCode'),
            new ExportColumn('Returned to', 'senderCode'),
            new ExportColumn('Returned to (name)', 'senderName'),
            new ExportColumn('Receipt', 'receiptCode'),
            new ExportColumn('Item name', 'itemName'),
            new ExportColumn('Item code', 'itemCode'),
            new ExportColumn('Lot', 'lotNo'),
            new ExportColumn('Supplier lot', 'supplierLotNo'),
            new ExportColumn('Location', 'locationCode'),
            new ExportColumn('Stock status', 'stockStatus', labels: StockQuery::STATUS_LABELS),
            new ExportColumn('Quantity', 'qty', ExportColumn::DECIMAL),
            new ExportColumn('Unit', 'uomCode'),
            new ExportColumn('Reason', 'reasonCode', labels: self::REASON_LABELS),
            new ExportColumn('Note', 'note'),
            new ExportColumn('Requested by', 'requestedByName'),
            new ExportColumn('Decided by', 'decidedByName'),
            new ExportColumn('Rejection reason', 'rejectReason'),
        ];
    }

    public function defaultSort(): array
    {
        return [['submittedAt', true]];
    }
}
