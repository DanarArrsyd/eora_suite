<?php

declare(strict_types=1);

namespace App\Platform\Access;

use App\Platform\Export\ExportColumn;
use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * `core.self_approvals` — what the Supervisor decided on their own work in single-operator mode (A19, doc 55 S-3/S-6,
 * D-167): one row per decision with the record it decided, its status now, who and when. Read with `core.audit.view`
 * inside its scopes: a record of a plant in that plant's scopes, tenant-wide master data with a tenant scope.
 */
final class SelfApprovalsQuery extends QueryDefinition
{
    public const array SUBJECTS = [
        'bom_version', 'routing_version', 'bom_routing_map', 'conversion_profile_version', 'item_weight', 'inventory_document', 'inventory_period',
        'mps_version', 'work_order', 'recon_case', 'replacement_obligation', 'unplanned_output_report',
    ];

    public const array SUBJECT_LABELS = [
        'bom_version' => 'BOM version', 'routing_version' => 'Routing version', 'bom_routing_map' => 'BOM–routing map',
        'conversion_profile_version' => 'Conversion profile', 'item_weight' => 'Net weight', 'inventory_document' => 'Inventory document',
        'inventory_period' => 'Inventory period', 'mps_version' => 'MPS', 'work_order' => 'Work order', 'recon_case' => 'Reconciliation case',
        'replacement_obligation' => 'Replacement obligation', 'unplanned_output_report' => 'Output without a work order',
    ];

    public function resource(): string
    {
        return 'core.self_approvals';
    }

    public function permission(): string
    {
        return 'core.audit.view';
    }

    public function from(): string
    {
        // one lateral lookup per kind: the record's own number and its status now (a rejection is listed too, doc 55 §7)
        return "(select x.* from self_approvals x
                   -- one decision, listed once: the FG receipt undone with a QC release has no row of its own (D-171)
                   where not exists (select 1 from inventory_documents h where x.subject_type = 'inventory_document' and h.id = x.subject_id and h.doc_type = 'REVERSAL' and h.source_type = 'reversal')) s
                 left join users u on u.id = s.actor
                 left join lateral (
                   select coalesce(d.doc_no, d.doc_type) as label, d.status, d.doc_type as detail,
                          case d.doc_type when 'STOCK_ADJUSTMENT' then '/inventory/adjustments?request=' || d.id
                                          when 'OPENING_BALANCE' then '/inventory/opening-balances?request=' || d.id
                                          when 'REVERSAL' then '/inventory/reversals?request=' || d.id
                                          when 'RETURN_TO_SENDER' then '/materials/return-to-sender?request=' || d.id
                                          when 'FG_RECALL' then '/quality/fg-recalls?request=' || d.id
                                          when 'QC_DISPOSITION' then '/quality/inspection-lots?request=' || d.id
                                          when 'WO_CLOSE_EXCEPTION' then '/ppic/wo-close-exceptions'
                                          when 'MAT_RETURN' then '/materials/material-return?request=' || d.id end as link, d.plant_id
                     from inventory_documents d
                    where s.subject_type = 'inventory_document' and d.id = s.subject_id
                   union all
                   select i.code || ' BOM v' || v.version_no, v.status, null, '/master/boms?item=' || v.item_id, null::uuid from bom_versions v join items i on i.id = v.item_id
                    where s.subject_type = 'bom_version' and v.id = s.subject_id
                   union all
                   select i.code || ' ' || r.routing_code || ' v' || v.version_no, v.status, null, '/master/routings?routing=' || r.id, v.plant_id
                     from routing_versions v join routings r on r.id = v.routing_id join items i on i.id = r.item_id
                    where s.subject_type = 'routing_version' and v.id = s.subject_id
                   union all
                   select i.code || ' map r' || m.map_revision, m.status, null, '/master/boms?item=' || m.item_id, m.plant_id from bom_routing_maps m join items i on i.id = m.item_id
                    where s.subject_type = 'bom_routing_map' and m.id = s.subject_id
                   union all
                   select i.code || ' conversion v' || v.version_no, v.status, null, '/master/conversion-data?profile=' || v.profile_id, null::uuid
                     from conversion_profile_versions v join conversion_profiles c on c.id = v.profile_id join items i on i.id = c.item_id
                    where s.subject_type = 'conversion_profile_version' and v.id = s.subject_id
                   union all
                   select i.code || ' net weight v' || w.version_no, w.status, null, '/master/conversion-data?weight=' || w.item_id, null::uuid from item_weights w join items i on i.id = w.item_id
                    where s.subject_type = 'item_weight' and w.id = s.subject_id
                   union all
                   select pl.code || ' ' || to_char(p.period, 'YYYY-MM'), p.status, null, '/inventory/period-close?period=' || p.id, p.plant_id from inventory_periods p join plants pl on pl.id = p.plant_id
                    where s.subject_type = 'inventory_period' and p.id = s.subject_id
                   union all
                   select v.mps_no, v.status, null, '/ppic/mps?version=' || v.id, v.plant_id from mps_versions v where s.subject_type = 'mps_version' and v.id = s.subject_id
                   union all
                   select w.wo_no, w.status, null, '/ppic/work-orders?order=' || w.id, w.plant_id from work_orders w where s.subject_type = 'work_order' and w.id = s.subject_id
                   union all
                   select c.case_no, c.status, c.case_type, '/traceability/reconciliation-cases?case=' || c.id, c.plant_id from recon_cases c where s.subject_type = 'recon_case' and c.id = s.subject_id
                   union all
                   select i.code, o.status, null, null, o.plant_id from replacement_obligations o join items i on i.id = o.item_id
                    where s.subject_type = 'replacement_obligation' and o.id = s.subject_id
                   union all
                   select r.report_no, r.review_status, null, null, r.plant_id from unplanned_output_reports r
                    where s.subject_type = 'unplanned_output_report' and r.id = s.subject_id
                 ) x on true
                 left join plants xp on xp.id = x.plant_id";
    }

    public function filterFrom(): string
    {
        // the plant (scope) and the number (search) come from the record
        return $this->from();
    }

    /** Records of a plant are read inside the plant scopes; tenant-wide master data needs a tenant scope. */
    public function plantColumn(): string
    {
        return 'x.plant_id';
    }

    public function companyColumn(): string
    {
        return 'xp.company_id';
    }

    public function idColumn(): string
    {
        return 's.id';
    }

    public function fields(): array
    {
        return [
            new Field('id', 's.id', Field::UUID, filterable: true),
            new Field('subjectType', 's.subject_type', Field::ENUM, sortable: true, filterable: true, options: self::SUBJECTS),
            new Field('subjectId', 's.subject_id', Field::UUID, filterable: true),
            new Field('code', 'coalesce(x.label, s.subject_type)'),
            new Field('subjectLabel', 'x.label', search: 'prefix'),
            new Field('subjectDetail', 'x.detail'),
            new Field('subjectStatus', 'x.status'),
            new Field('link', 'x.link'),
            new Field('actorId', 's.actor', Field::UUID, filterable: true),
            new Field('actorName', 'u.display_name'),
            new Field('at', 's.recorded_at', Field::INSTANT, sortable: true),
            // append-only: every row is its first version
            new Field('version', '1', Field::INTEGER),
        ];
    }

    public function defaultSort(): array
    {
        return [['at', true]];
    }

    public function title(): string
    {
        return 'Self-approvals';
    }

    /** D-092: every column of the list, with the screen's headings. */
    public function exportColumns(): array
    {
        return [
            new ExportColumn('When', 'at'),
            new ExportColumn('Record', 'subjectType', labels: self::SUBJECT_LABELS),
            new ExportColumn('Document type', 'subjectDetail'),
            new ExportColumn('Number', 'subjectLabel'),
            new ExportColumn('Status now', 'subjectStatus'),
            new ExportColumn('Decided by', 'actorName'),
        ];
    }
}
