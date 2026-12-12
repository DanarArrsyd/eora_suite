<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Queries;

use App\Modules\Delivery\Http\CustomerReturnController;
use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `delivery.customer_findings` — what customers sent back (A10 PR-3, doc 45 §3.4 "Temuan customer"): one row per plant,
 * customer, part, month and reason, over the posted returns (a reversed return is not a finding). Month = the production day
 * the goods came back. Beside the returned quantity: what was replaced, what is still owed and what the customer waived.
 * QC decisions on these goods stay out of production NG (R-10). Read with `delivery.customer_return.view`.
 */
final class CustomerFindingsQuery extends QueryDefinition
{
    public const array REPLACEMENT = ['OPEN', 'DONE'];

    public const array REPLACEMENT_LABELS = ['OPEN' => 'Still owed', 'DONE' => 'Settled'];

    public function resource(): string
    {
        return 'delivery.customer_findings';
    }

    public function permission(): string
    {
        return 'delivery.customer_return.view';
    }

    public function from(): string
    {
        $findings = "select r.tenant_id, r.plant_id, r.customer_id, r.item_id, r.reason_code, date_trunc('month', d.production_date)::date as month,
                            md5(concat_ws('|', r.plant_id, r.customer_id, r.item_id, r.reason_code, date_trunc('month', d.production_date)::date))::uuid as id,
                            count(*) as returns, sum(o.qty) as qty, sum(sh.qty) as replaced,
                            sum(case when o.status in ('OPEN', 'PARTIALLY_REPLACED') then o.qty - sh.qty else 0 end) as owed,
                            sum(case when o.status = 'CANCELLED' then o.qty else 0 end) as waived
                       from customer_returns r
                       join inventory_documents d on d.tenant_id = r.tenant_id and d.id = r.document_id and d.status = 'POSTED'
                       join replacement_obligations o on o.tenant_id = r.tenant_id and o.return_document_id = r.document_id
                       cross join lateral (select coalesce(sum(m.qty_signed), 0) as qty from inventory_movements m
                                             join locations l on l.tenant_id = m.tenant_id and l.id = m.location_id and l.location_type = 'V_CUSTOMER'
                                            where m.tenant_id = o.tenant_id and m.replacement_obligation_id = o.id) sh
                      group by 1, 2, 3, 4, 5, 6, 7";

        return "({$findings}) f
                 join plants p on p.tenant_id = f.tenant_id and p.id = f.plant_id
                 join customers c on c.tenant_id = f.tenant_id and c.id = f.customer_id
                 join items i on i.tenant_id = f.tenant_id and i.id = f.item_id
                 join uoms u on u.tenant_id = i.tenant_id and u.id = i.base_uom_id";
    }

    public function idColumn(): string
    {
        return 'f.id';
    }

    public function plantColumn(): string
    {
        return 'f.plant_id';
    }

    public function companyColumn(): string
    {
        return 'p.company_id';
    }

    public function fields(): array
    {
        return [
            new Field('id', 'f.id', Field::UUID, filterable: true),
            // the first day of the month
            new Field('month', 'f.month::text', Field::DATE, sortable: true, filterable: true),
            new Field('plantId', 'f.plant_id', Field::UUID, filterable: true),
            new Field('plantCode', 'p.code'),
            new Field('customerId', 'f.customer_id', Field::UUID, filterable: true),
            new Field('customerCode', 'c.code', sortable: true),
            new Field('customerName', 'c.name'),
            new Field('itemId', 'f.item_id', Field::UUID, filterable: true),
            new Field('itemCode', 'i.code', sortable: true, search: 'prefix'),
            new Field('itemName', 'i.name', search: 'contains'),
            new Field('reasonCode', 'f.reason_code', Field::ENUM, filterable: true, options: CustomerReturnController::REASONS),
            new Field('returns', 'f.returns', Field::INTEGER),
            new Field('returnedQty', 'trim_scale(f.qty)::text'),
            new Field('replacedQty', 'trim_scale(f.replaced)::text'),
            new Field('owedQty', 'trim_scale(f.owed)::text'),
            new Field('waivedQty', 'trim_scale(f.waived)::text'),
            new Field('replacement', "case when f.owed > 0 then 'OPEN' else 'DONE' end", Field::ENUM, filterable: true, options: self::REPLACEMENT),
            new Field('uomCode', 'u.code'),
        ];
    }

    public function title(): string
    {
        return 'Customer findings';
    }

    public function exportColumns(): array
    {
        return [
            new ExportColumn('Month', static fn (array $r): string => substr((string) $r['month'], 0, 7)),
            new ExportColumn('Plant', 'plantCode'),
            new ExportColumn('Customer', 'customerCode'),
            new ExportColumn('Part name', 'itemName'),
            new ExportColumn('Part no.', 'itemCode'),
            new ExportColumn('Reason', 'reasonCode', labels: CustomerReturnsQuery::REASON_LABELS),
            new ExportColumn('Returns', 'returns', ExportColumn::INTEGER),
            new ExportColumn('Returned', 'returnedQty', ExportColumn::DECIMAL),
            new ExportColumn('Replaced', 'replacedQty', ExportColumn::DECIMAL),
            new ExportColumn('Still owed', 'owedQty', ExportColumn::DECIMAL),
            new ExportColumn('Waived', 'waivedQty', ExportColumn::DECIMAL),
            new ExportColumn('Unit', 'uomCode'),
            new ExportColumn('Replacement', 'replacement', labels: self::REPLACEMENT_LABELS),
        ];
    }

    public function defaultSort(): array
    {
        return [['month', true], ['customerCode', false], ['itemCode', false]];
    }
}
