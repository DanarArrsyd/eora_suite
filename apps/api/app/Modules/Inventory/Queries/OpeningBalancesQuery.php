<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Queries;

use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `inventory.opening_balances` — opening balance requests and their decisions (doc 41, D-143), one row per document with
 * its number of lines and items. Read with `inventory.opening.view`, or by an approver with `inventory.opening.approve`,
 * inside the plants of those scopes.
 */
final class OpeningBalancesQuery extends QueryDefinition
{
    public const array STATUSES = ['SUBMITTED', 'REJECTED', 'POSTED', 'REVERSED'];

    public const array STATUS_LABELS = ['SUBMITTED' => 'Waiting for approval', 'REJECTED' => 'Rejected', 'POSTED' => 'Posted', 'REVERSED' => 'Reversed'];

    public function resource(): string
    {
        return 'inventory.opening_balances';
    }

    public function permission(): string
    {
        return 'inventory.opening.view';
    }

    public function permissions(): array
    {
        return ['inventory.opening.view', 'inventory.opening.approve'];
    }

    public function from(): string
    {
        return "inventory_documents d
                 join plants p on p.tenant_id = d.tenant_id and p.id = d.plant_id and d.doc_type = 'OPENING_BALANCE'
                 left join users ur on ur.id = d.requested_by
                 left join users ud on ud.id = d.decided_by";
    }

    public function filterFrom(): string
    {
        return "inventory_documents d join plants p on p.tenant_id = d.tenant_id and p.id = d.plant_id and d.doc_type = 'OPENING_BALANCE'";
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
            new Field('status', 'd.status', Field::ENUM, sortable: true, filterable: true, options: self::STATUSES),
            new Field('plantId', 'd.plant_id', Field::UUID, filterable: true),
            new Field('plantCode', 'p.code', sortable: true),
            new Field('effectiveDate', 'd.effective_date::text', sortable: true),
            new Field('note', 'd.note'),
            new Field('lineCount', "jsonb_array_length(d.request -> 'lines')", Field::INTEGER),
            new Field('itemCount', "(select count(distinct l ->> 'itemId') from jsonb_array_elements(d.request -> 'lines') l)", Field::INTEGER),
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
        return 'Opening balances';
    }

    /** D-092: every column of the list, with the screen's headings. */
    public function exportColumns(): array
    {
        return [
            new ExportColumn('Opening balance', 'code'),
            new ExportColumn('Status', 'status', labels: self::STATUS_LABELS),
            new ExportColumn('Cut-over date', 'effectiveDate', ExportColumn::DATE),
            new ExportColumn('Plant', 'plantCode'),
            new ExportColumn('Lines', 'lineCount', ExportColumn::INTEGER),
            new ExportColumn('Items', 'itemCount', ExportColumn::INTEGER),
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
