<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Queries;

use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `inventory.opening_balance_lines` — the lines of opening balance requests (doc 41, D-143), one row per line as it was
 * asked, with the lot it got once posted (the line's leg into stock). Read like the documents themselves.
 */
final class OpeningBalanceLinesQuery extends QueryDefinition
{
    public function resource(): string
    {
        return 'inventory.opening_balance_lines';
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
        // line n posts legs 2n-1 (out of V_OPENING) and 2n (into its location)
        return "inventory_documents d
                 cross join lateral jsonb_array_elements(d.request -> 'lines') with ordinality as ln (line, ord)
                 join plants p on p.tenant_id = d.tenant_id and p.id = d.plant_id and d.doc_type = 'OPENING_BALANCE'
                 join items i on i.tenant_id = d.tenant_id and i.id = (ln.line ->> 'itemId')::uuid
                 join uoms u on u.tenant_id = i.tenant_id and u.id = i.base_uom_id
                 join locations l on l.tenant_id = d.tenant_id and l.id = (ln.line ->> 'locationId')::uuid
                 left join customers c on c.tenant_id = d.tenant_id and c.id = (ln.line ->> 'ownerCustomerId')::uuid
                 left join inventory_movements m on m.tenant_id = d.tenant_id and m.document_id = d.id and m.leg_no = ln.ord * 2
                 left join lots lt on lt.tenant_id = d.tenant_id and lt.id = m.lot_id";
    }

    public function filterFrom(): string
    {
        return "inventory_documents d
                 cross join lateral jsonb_array_elements(d.request -> 'lines') with ordinality as ln (line, ord)
                 join plants p on p.tenant_id = d.tenant_id and p.id = d.plant_id and d.doc_type = 'OPENING_BALANCE'
                 join items i on i.tenant_id = d.tenant_id and i.id = (ln.line ->> 'itemId')::uuid";
    }

    public function idColumn(): string
    {
        return "md5(d.id::text || ':' || ln.ord::text)::uuid";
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
            new Field('id', "md5(d.id::text || ':' || ln.ord::text)::uuid", Field::UUID),
            new Field('documentId', 'd.id', Field::UUID, filterable: true),
            new Field('documentCode', 'd.doc_no'),
            new Field('lineNo', 'ln.ord::int', Field::INTEGER, sortable: true),
            new Field('itemId', 'i.id', Field::UUID, filterable: true),
            new Field('itemCode', 'i.code', sortable: true, search: 'prefix', searchSql: self::itemMatch("(ln.line ->> 'itemId')::uuid", 'code')),
            new Field('itemName', 'i.name', search: 'contains', searchSql: self::itemMatch("(ln.line ->> 'itemId')::uuid", 'name')),
            new Field('itemType', 'i.item_type'),
            new Field('locationCode', 'l.code'),
            new Field('stockStatus', "ln.line ->> 'stockStatus'", Field::ENUM, options: StockQuery::STATUSES),
            new Field('qty', "trim_scale((ln.line ->> 'qty')::numeric)::text"),
            new Field('uomCode', 'u.code'),
            new Field('ownerCode', 'c.code'),
            new Field('oldLotNo', "ln.line ->> 'oldLotNo'"),
            new Field('oldLotDate', "ln.line ->> 'oldLotDate'"),
            new Field('lotNo', 'lt.lot_no'),
        ];
    }

    public function title(): string
    {
        return 'Opening balance lines';
    }

    /** D-092: every column of the list, with the screen's headings. */
    public function exportColumns(): array
    {
        return [
            new ExportColumn('Opening balance', 'documentCode'),
            new ExportColumn('Line', 'lineNo', ExportColumn::INTEGER),
            new ExportColumn('Item', 'itemCode'),
            new ExportColumn('Item name', 'itemName'),
            new ExportColumn('Location', 'locationCode'),
            new ExportColumn('Stock status', 'stockStatus', labels: StockQuery::STATUS_LABELS),
            new ExportColumn('Quantity', 'qty', ExportColumn::DECIMAL),
            new ExportColumn('Unit', 'uomCode'),
            new ExportColumn('Owner', 'ownerCode'),
            new ExportColumn('Old lot', 'oldLotNo'),
            new ExportColumn('Old lot date', 'oldLotDate', ExportColumn::DATE),
            new ExportColumn('Lot', 'lotNo'),
        ];
    }

    public function defaultSort(): array
    {
        return [['lineNo', false]];
    }
}
