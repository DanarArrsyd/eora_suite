<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Platform\Database\EoraPostgresConnection;
use stdClass;

/**
 * Plan vs actual of one SPK line (doc 38 §3 step 5, slice 3): what the runs started from the line — any revision of it,
 * by its line key — posted. Pieces count per part: the work order's own item and, for a paired WO, the second part (D-164
 * R-8). Planned is pieces of each part and one stroke makes both, so the line is as far as the part with more pieces; the
 * two are never added up. In a work order with several processes a line counts what its own process made (D-173); a process
 * that is not counted has no result and goes along with the line of the process that reports it, on the same SPK. Scrap counts the movements kept in KG only. Read from production postings: the SPK itself never holds stock.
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
        /** Only on a line of a process that is not counted: what the process that reports it made of this line's plan. */
        public ?string $reported = null,
        /** @var ?array{opSeq: int, processName: string} */
        public ?array $reportedBy = null,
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
               left join work_order_stages st on st.tenant_id = r.tenant_id and st.id = r.stage_id
               join inventory_documents d on d.tenant_id = r.tenant_id and d.source_id = r.id and d.doc_type = 'PRODUCTION_POSTING' and d.status = 'POSTED'
               join inventory_movements m on m.tenant_id = d.tenant_id and m.document_id = d.id and m.qty_signed > 0
              where x.line_key in ({$in})
                and ((m.movement_code in ('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT') and (m.item_id = coalesce(st.output_item_id, w.item_id) or m.item_id = v.paired_item_id))
                  or (m.movement_code = 'OUTPUT_SCRAP' and exists (select 1 from uoms u where u.tenant_id = m.tenant_id and u.id = m.uom_id and u.code = 'KG')))
              group by 1, 2",
            $keys,
        ) as $s) {
            $qty[(string) $s->line_key][(string) $s->movement_code] = (string) $s->qty;
        }
        $alongs = self::alongs($db, $keys);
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
                reported: $alongs[$key]['reported'] ?? null,
                reportedBy: $alongs[$key]['by'] ?? null,
            );
        }

        return $out;
    }

    /**
     * The lines among these whose process is not counted (D-173 (5)), with what the process that reports them made: of its lines
     * for the same work order on the same SPK, given to this process's lines in their order, never more than a line plans.
     *
     * @param  list<string>  $keys
     * @return array<string, array{reported: string, by: array{opSeq: int, processName: string}}>
     */
    private static function alongs(EoraPostgresConnection $db, array $keys): array
    {
        $rows = $db->select(
            'select x.line_key, trim_scale(x.planned_qty)::text as planned, st.op_seq, t.name as process_name,
                    (select coalesce(sum(y.planned_qty), 0) from spk_lines y where y.spk_id = x.spk_id and y.work_order_id = x.work_order_id
                        and y.routing_operation_id = x.routing_operation_id and (y.priority, y.line_no) < (x.priority, x.line_no))::text as before,
                    (select json_agg(y.line_key) from spk_lines y where y.spk_id = x.spk_id and y.work_order_id = x.work_order_id
                        and y.routing_operation_id = st.routing_operation_id)::text as counted
               from (select distinct on (l.line_key) l.* from spk_lines l join spk_headers h on h.id = l.spk_id and h.status <> \'CANCELLED\' where l.line_key in ('.implode(',', array_fill(0, count($keys), '?::uuid')).'
                        -- the SPK in force; a draft of its revision counts only where it is all there is
                        ) order by l.line_key, h.status = \'DRAFT\', l.id desc) x
               join routing_operations o on o.id = x.routing_operation_id
               join lateral (select s.op_seq, s.routing_operation_id from work_order_stages s where s.work_order_id = x.work_order_id and s.op_seq >= o.op_seq order by s.op_seq limit 1) st
                 on st.routing_operation_id <> x.routing_operation_id
               join routing_operations so on so.id = st.routing_operation_id join process_types t on t.id = so.process_type_id',
            $keys,
        );
        $of = [];
        foreach ($rows as $r) {
            $of[(string) $r->line_key] = $r->counted === null ? [] : array_map(strval(...), (array) json_decode((string) $r->counted, true, 4, JSON_THROW_ON_ERROR));
        }
        $counted = self::of($db, array_values(array_unique(array_merge(...array_values($of)))));
        $out = [];
        foreach ($rows as $r) {
            $done = '0';
            foreach ($of[(string) $r->line_key] as $key) {
                $done = bcadd($done, SpkHours::num($counted[$key]->done()), 6);
            }
            $mine = bcsub($done, SpkHours::num($r->before), 6);
            $planned = SpkHours::num($r->planned);
            $mine = match (true) {
                bccomp($mine, '0', 6) <= 0 => '0',
                bccomp($mine, $planned, 6) > 0 => $planned,
                default => $mine,
            };
            $out[(string) $r->line_key] = ['reported' => SpkHours::plain($mine), 'by' => ['opSeq' => (int) $r->op_seq, 'processName' => (string) $r->process_name]];
        }

        return $out;
    }

    /** Good + NG pieces posted on the line itself: what its plan may never go below. None on a process that is not counted. */
    public function posted(): string
    {
        return $this->reported === null ? $this->done() : '0';
    }

    /** Good + NG pieces posted, of the part with more of them when the line makes two (doc 38 §3, §10 #4). */
    public function done(): string
    {
        if ($this->reported !== null) {
            return $this->reported;
        }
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

    /** @return array{goodQty: string, pairedGoodQty: string, pairedNgReworkQty: string, pairedNgRejectQty: string, ngReworkQty: string, ngRejectQty: string, scrapKg: string, doneQty: string, remainingQty: string, runs: int, openRuns: int, openRunId: ?string, openRunCode: ?string, started: bool, counted: bool, reportedBy: ?array{opSeq: int, processName: string}} */
    public function toArray(string $planned): array
    {
        return [
            'goodQty' => $this->good, 'ngReworkQty' => $this->ngRework, 'ngRejectQty' => $this->ngReject, 'scrapKg' => $this->scrapKg,
            'pairedGoodQty' => $this->pairedGood ?? '0', 'pairedNgReworkQty' => $this->pairedNgRework ?? '0', 'pairedNgRejectQty' => $this->pairedNgReject ?? '0',
            'doneQty' => $this->done(), 'remainingQty' => $this->remaining($planned),
            'runs' => $this->runs, 'openRuns' => $this->openRuns, 'openRunId' => $this->openRunId, 'openRunCode' => $this->openRunCode,
            'started' => $this->started !== null, 'counted' => $this->reported === null, 'reportedBy' => $this->reportedBy,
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
