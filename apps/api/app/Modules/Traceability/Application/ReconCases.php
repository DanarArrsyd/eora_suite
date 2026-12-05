<?php

declare(strict_types=1);

namespace App\Modules\Traceability\Application;

use App\Platform\Audit\AuditRecorder;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Outbox\OutboxPublisher;
use DateTimeImmutable;

/**
 * Reconciliation cases (doc 02 investigation workflow, doc 16 §7, `recon_cases`): opened by the service that finds the
 * reason, inside its transaction, as REQUIRED: `UNMEASURED_CONSUMPTION` for a production posting that consumed by
 * difference (step 7, ADR-0003 §3, D-144 B-1), `OVER_REPORT` for one that reported more than T (step 8, BR-OUT-07,
 * D-144 B-2), `VARIANCE_BREACH` for a FINAL work order result beyond its tolerance (step 9a, D-145 C-5); explaining
 * and resolving arrive with step 9b.
 */
final class ReconCases
{
    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly BusinessCalendar $calendar,
        private readonly OutboxPublisher $outbox,
    ) {}

    /** The case of a posting that consumed by difference; its summary names each lot and quantity consumed that way. */
    public function openUnmeasured(EoraPostgresConnection $db, string $plant, string $workOrder, string $run, string $document): string
    {
        $summary = (string) $db->selectOne(
            "select 'Consumed by difference (not measured): ' || string_agg(i.code || coalesce(' lot ' || l.lot_no, '') || ' ' || trim_scale(-m.qty_signed)::text || ' ' || u.code
                      || ' — ' || m.measurement_evidence, '; ' order by i.code, l.lot_no) as s
               from inventory_movements m join items i on i.id = m.item_id join uoms u on u.id = m.uom_id left join lots l on l.id = m.lot_id
              where m.document_id = ? and m.measurement_method = 'UNMEASURED_BY_DIFFERENCE'",
            [$document],
        )->s;

        return $this->open($db, $plant, 'UNMEASURED_CONSUMPTION', $workOrder, $run, $document, mb_substr($summary, 0, 1000));
    }

    /** BR-OUT-07 (D-144 B-2): reported pieces above the theoretical output of the consumed material, with the poster's reason. */
    public function openOverReport(EoraPostgresConnection $db, string $plant, string $workOrder, string $run, string $document, string $t, string $reported, string $reason): string
    {
        return $this->open($db, $plant, 'OVER_REPORT', $workOrder, $run, $document,
            mb_substr("Reported {$reported} pcs, the consumed material allows {$t} pcs (theoretical output). Reason: {$reason}", 0, 1000));
    }

    /** D-145 C-5: a FINAL work order result beyond its tolerance (one open breach case per work order). */
    public function openBreach(EoraPostgresConnection $db, string $plant, string $workOrder, string $result, string $summary): string
    {
        return $this->open($db, $plant, 'VARIANCE_BREACH', $workOrder, null, null, mb_substr($summary, 0, 1000), $result);
    }

    private function open(EoraPostgresConnection $db, string $plant, string $type, string $workOrder, ?string $run, ?string $document, string $summary, ?string $result = null): string
    {
        $code = (string) $db->selectOne('select code from plants where id = ?', [$plant])->code;
        $year = (int) substr($this->calendar->resolve($db, $plant, new DateTimeImmutable)->calendarDate, 0, 4);
        $number = (int) $db->selectOne(
            "insert into document_counters (tenant_id, plant_id, doc_type, year, last_no) values ((select c.tenant from ctx_api.context() c), ?, 'RECON_CASE', ?, 1)
             on conflict (tenant_id, plant_id, doc_type, year) do update set last_no = document_counters.last_no + 1 returning last_no",
            [$plant, $year],
        )->last_no;
        $id = (string) $db->selectOne(
            'insert into recon_cases (tenant_id, plant_id, case_no, case_type, work_order_id, run_id, document_id, summary, variance_result_id)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?) returning id',
            [$plant, sprintf('RC-%s-%d-%04d', $code, $year, $number), $type, $workOrder, $run, $document, $summary, $result],
        )->id;
        $this->audit->record($db, 'recon_case.opened', 'recon_case', $id, null, (array) $db->selectOne('select * from recon_cases where id = ?', [$id]), ['caseType' => $type], $plant);
        $this->outbox->publish($db, 'recon.case_opened', 'recon_case', $id, ['plantId' => $plant, 'caseType' => $type, 'workOrderId' => $workOrder, 'documentId' => $document]);

        return $id;
    }
}
