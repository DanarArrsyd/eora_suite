<?php

declare(strict_types=1);

namespace App\Modules\Quality\Queries;

use App\Modules\Inventory\Queries\AdjustmentsQuery;
use App\Modules\Quality\Http\QualityController;
use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `quality.fg_recalls` — finished goods pulled from the FG warehouse back to repair (A17 PR-2, doc 54 W-11): requests
 * waiting for approval, posted, rejected and reversed. Read with `quality.fg_recall.view`, or by an approver with
 * `quality.fg_recall.approve`, inside the plants of those scopes.
 */
final class FgRecallsQuery extends QueryDefinition
{
    public const array REASON_LABELS = ['DIMENSION' => 'Dimension out of tolerance', 'VISUAL' => 'Visual (scratch, dent)', 'BURR' => 'Burr', 'CRACK' => 'Crack',
        'MATERIAL' => 'Material', 'OTHER' => 'Other'];

    private const string BASE = "inventory_documents d
                 cross join lateral (select d.request -> 'legs' -> 0 as leg, d.request -> 'legs' -> 1 as into_leg) x
                 join items i on i.tenant_id = d.tenant_id and i.id = (x.leg ->> 'itemId')::uuid
                 join plants p on p.tenant_id = d.tenant_id and p.id = d.plant_id and d.doc_type = 'FG_RECALL'";

    public function resource(): string
    {
        return 'quality.fg_recalls';
    }

    public function permission(): string
    {
        return 'quality.fg_recall.view';
    }

    public function permissions(): array
    {
        return ['quality.fg_recall.view', 'quality.fg_recall.approve'];
    }

    public function from(): string
    {
        return self::BASE."
                 join uoms u on u.tenant_id = i.tenant_id and u.id = i.base_uom_id
                 join locations l on l.tenant_id = d.tenant_id and l.id = (x.leg ->> 'locationId')::uuid
                 join locations lr on lr.tenant_id = d.tenant_id and lr.id = (x.into_leg ->> 'locationId')::uuid
                 left join lots lt on lt.tenant_id = d.tenant_id and lt.id = (x.leg ->> 'lotId')::uuid
                 left join customers c on c.tenant_id = d.tenant_id and c.id = lt.owner_customer_id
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
            new Field('reasonCode', 'd.reason_code', Field::ENUM, filterable: true, options: QualityController::REASONS),
            new Field('note', 'd.note'),
            new Field('itemId', 'i.id', Field::UUID, filterable: true),
            new Field('itemCode', 'i.code', sortable: true, search: 'prefix', searchSql: self::itemMatch("(x.leg ->> 'itemId')::uuid", 'code')),
            new Field('itemName', 'i.name', search: 'contains', searchSql: self::itemMatch("(x.leg ->> 'itemId')::uuid", 'name')),
            new Field('lotNo', 'lt.lot_no'),
            new Field('ownerCode', 'c.code'),
            new Field('locationCode', 'l.code'),
            new Field('repairLocationCode', 'lr.code'),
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
        return 'FG pulled back to repair';
    }

    /** D-092: every column of the list, with the screen's headings. */
    public function exportColumns(): array
    {
        return [
            new ExportColumn('Recall', 'code'),
            new ExportColumn('Status', 'status', labels: AdjustmentsQuery::STATUS_LABELS),
            new ExportColumn('Date', 'effectiveDate', ExportColumn::DATE),
            new ExportColumn('Plant', 'plantCode'),
            new ExportColumn('Part', 'itemCode'),
            new ExportColumn('Part name', 'itemName'),
            new ExportColumn('Lot', 'lotNo'),
            new ExportColumn('Owner', 'ownerCode'),
            new ExportColumn('From', 'locationCode'),
            new ExportColumn('Repair area', 'repairLocationCode'),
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
