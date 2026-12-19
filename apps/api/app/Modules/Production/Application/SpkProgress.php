<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Platform\Database\EoraPostgresConnection;
use stdClass;

/**
 * Plan vs actual of one SPK line (doc 38 §3 step 5, slice 3): what the runs started from the line — any revision of it,
 * by its line key — posted. Pieces count per part: the work order's own item and, for a paired WO, the second part (D-164
 * R-8). Planned is pieces of each part and one stroke makes both, so the line is as far as the part with more pieces; the
 * two are never added up. Scrap counts the movements kept in KG only. Read from production postings: the SPK itself never holds stock.
 */
final readonly class SpkProgress
{
    /** @param  ?array{workOrderId: string, routingOperationId: string, machineId: string, setupMinutes: string, qcSampleMinutes: string}  $started  the line as its latest run started it */
    public function __construct(
        public string $good = '0',
        public string $ngRework = '0',
        public string $ngReject = '0',
        public string $scrapKg = '0',
        public int $runs = 0,
        public int $openRuns = 0,
        public ?string $openRunId = null,
        public ?string $openRunCode = null,
        public ?array $started = null,
        public ?string $pairedGood = null,
        public ?string $pairedNgRework = null,
        public ?string $pairedNgReject = null,
    ) {}

    /**
     * @param  list<string>  $keys  line keys
     * @return array<string, self>
     */
    public static function of(EoraPostgresConnection $db, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($keys), '?::uuid'));
        /** @var array<string, list<stdClass>> $runs */
        $runs = [];
        foreach ($db->select(
            "select x.line_key, r.id, r.run_no, r.status, x.work_order_id, x.routing_operation_id, x.machine_id, x.setup_minutes, x.qc_sample_minutes
               from spk_lines x join production_runs r on r.tenant_id = x.tenant_id and r.spk_line_id = x.id
              where x.line_key in ({$in}) and r.status <> 'CANCELLED' order by r.opened_at desc",
            $keys,
        ) as $r) {
            $runs[(string) $r->line_key][] = $r;
        }
        /** @var array<string, array<string, string>> $qty */
        $qty = [];
        foreach ($db->select(
            "select x.line_key, case when m.movement_code <> 'OUTPUT_SCRAP' and m.item_id = v.paired_item_id then 'PAIRED_' else '' end || m.movement_code as movement_code,
                    trim_scale(sum(m.qty_signed))::text as qty
               from spk_lines x join production_runs r on r.tenant_id = x.tenant_id and r.spk_line_id = x.id
               join work_orders w on w.tenant_id = r.tenant_id and w.id = r.work_order_id
               left join routing_versions v on v.tenant_id = w.tenant_id and v.id = w.routing_version_id
               join inventory_documents d on d.tenant_id = r.tenant_id and d.source_id = r.id and d.doc_type = 'PRODUCTION_POSTING' and d.status = 'POSTED'
               join inventory_movements m on m.tenant_id = d.tenant_id and m.document_id = d.id and m.qty_signed > 0
              where x.line_key in ({$in})
                and ((m.movement_code in ('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT') and (m.item_id = w.item_id or m.item_id = v.paired_item_id))
                  or (m.movement_code = 'OUTPUT_SCRAP' and exists (select 1 from uoms u where u.tenant_id = m.tenant_id and u.id = m.uom_id and u.code = 'KG')))
              group by 1, 2",
            $keys,
        ) as $s) {
            $qty[(string) $s->line_key][(string) $s->movement_code] = (string) $s->qty;
        }
        $out = [];
        foreach ($keys as $key) {
            $lineRuns = $runs[$key] ?? [];
            $open = array_values(array_filter($lineRuns, static fn (stdClass $r) => $r->status === 'OPEN'));
            $first = $lineRuns[0] ?? null;
            $q = $qty[$key] ?? [];
            $out[$key] = new self(
                good: $q['OUTPUT_GOOD'] ?? '0',
                ngRework: $q['OUTPUT_NG_REWORK'] ?? '0',
                ngReject: $q['OUTPUT_NG_REJECT'] ?? '0',
                scrapKg: $q['OUTPUT_SCRAP'] ?? '0',
                runs: count($lineRuns),
                openRuns: count($open),
                openRunId: $open === [] ? null : (string) $open[0]->id,
                openRunCode: $open === [] ? null : (string) $open[0]->run_no,
                started: $first === null ? null : ['workOrderId' => (string) $first->work_order_id, 'routingOperationId' => (string) $first->routing_operation_id, 'machineId' => (string) $first->machine_id,
                    'setupMinutes' => (string) $first->setup_minutes, 'qcSampleMinutes' => (string) $first->qc_sample_minutes],
                pairedGood: $q['PAIRED_OUTPUT_GOOD'] ?? null,
                pairedNgRework: $q['PAIRED_OUTPUT_NG_REWORK'] ?? null,
                pairedNgReject: $q['PAIRED_OUTPUT_NG_REJECT'] ?? null,
            );
        }

        return $out;
    }

    /** Good + NG pieces posted, of the part with more of them when the line makes two: what the line's planned quantity may never go below (doc 38 §3, §10 #4). */
    public function done(): string
    {
        $sum = static fn (?string ...$parts): string => array_reduce($parts, static fn (string $t, ?string $q): string => bcadd($t, SpkHours::num($q ?? '0'), 6), '0');
        $own = $sum($this->good, $this->ngRework, $this->ngReject);
        $paired = $sum($this->pairedGood, $this->pairedNgRework, $this->pairedNgReject);

        return SpkHours::plain(bccomp($paired, $own, 6) > 0 ? $paired : $own);
    }

    /** What is left to make: planned − (good + NG), never below zero (doc 38 §10 #6; scrap is KG, never pieces). */
    public function remaining(string $planned): string
    {
        $left = bcsub(SpkHours::num($planned), SpkHours::num($this->done()), 6);

        return bccomp($left, '0', 6) <= 0 ? '0' : SpkHours::plain($left);
    }

    /** @return array{goodQty: string, pairedGoodQty: string, pairedNgReworkQty: string, pairedNgRejectQty: string, ngReworkQty: string, ngRejectQty: string, scrapKg: string, doneQty: string, remainingQty: string, runs: int, openRuns: int, openRunId: ?string, openRunCode: ?string, started: bool} */
    public function toArray(string $planned): array
    {
        return [
            'goodQty' => $this->good, 'ngReworkQty' => $this->ngRework, 'ngRejectQty' => $this->ngReject, 'scrapKg' => $this->scrapKg,
            'pairedGoodQty' => $this->pairedGood ?? '0', 'pairedNgReworkQty' => $this->pairedNgRework ?? '0', 'pairedNgRejectQty' => $this->pairedNgReject ?? '0',
            'doneQty' => $this->done(), 'remainingQty' => $this->remaining($planned),
            'runs' => $this->runs, 'openRuns' => $this->openRuns, 'openRunId' => $this->openRunId, 'openRunCode' => $this->openRunCode,
            'started' => $this->started !== null,
        ];
    }

    /**
     * @param  array<stdClass>  $lines  rows with `line_key`
     * @return list<string>
     */
    public static function keys(array $lines): array
    {
        return array_values(array_unique(array_map(static fn (stdClass $l) => (string) $l->line_key, $lines)));
    }
}
