<?php

declare(strict_types=1);

namespace App\Modules\Traceability\Variance;

use App\Modules\Traceability\Application\ReconCases;
use App\Platform\Database\EoraPostgresConnection;
use LogicException;
use stdClass;

/**
 * Reconciliation of a work order (M5 step 9a, doc 02 engine, ADR-0005, D-144 B-3/B-4/B-6, D-145 C-4/C-5, BR-REC-01/03).
 *
 * Sums the latest result of each POSTED production posting of the WO (T, pieces, good, UMV) into a new append-only
 * `variance_results` version of scope WORK_ORDER. FINAL when the WO is closed, none of its output is Pending QC and
 * nothing was consumed by difference; otherwise PROVISIONAL with the reasons. A FINAL indicator is held against the
 * tolerance — per item and plant, else the tenant default, else the strict default (D-061, D-075): GYV |v| ≥ 1 pc,
 * UMV |v| above the measurement floor (scale resolution × number of weighings) — and a breach opens one
 * VARIANCE_BREACH case per work order while it is not closed.
 */
final class WorkOrderReconciler
{
    public function __construct(
        private readonly ReconCases $cases,
        private readonly VarianceCalculator $postings,
    ) {}

    /**
     * Write the next WO result; returns its id. `$reopenedBy` (BR-REC-05): a reversal touched what the result stood on,
     * so this version stays PROVISIONAL with that reason whatever the rest says; a later reconciliation recalculates.
     */
    public function reconcile(EoraPostgresConnection $db, string $workOrder, ?string $reopenedBy = null): string
    {
        $wo = $db->selectOne(
            // the work order is locked first, as by its close and the manual reconcile: versions of one WO are written one
            // at a time, whichever path writes them (a reversal too)
            'select w.id, w.plant_id, w.status, w.item_id, w.wo_no, rv.standard_yield from work_orders w
               left join routing_versions rv on rv.id = w.routing_version_id where w.id = ? for update of w',
            [$workOrder],
        ) ?? throw new LogicException('Unknown work order.');
        // every POSTED posting counts: one without a result yet (posted before the indicators existed) is calculated now,
        // never left out of the total; one whose latest result is not calculable is calculated again, so engineering data
        // validated since (net weight, conversion profile in force on its production date) is taken (Codex on #109)
        foreach ($db->select(
            "select d.id, lv.no_scrap, lv.reason from inventory_documents d join production_runs r on r.id = d.source_id
               left join lateral (select v.inputs->>'noScrap' as no_scrap, v.over_report_reason as reason,
                                         -- what is worked out per work order is never found per process: it is no reason to calculate again
                                         exists (select 1 from jsonb_each(v.missing) k cross join lateral jsonb_array_elements_text(k.value) as r (reason) where r.reason <> ?) as stale
                                    from variance_results v where v.document_id = d.id and v.scope_type = 'POSTING' order by v.version_no desc limit 1) lv on true
              where d.doc_type = 'PRODUCTION_POSTING' and d.status = 'POSTED' and r.work_order_id = ? and (lv.stale is null or lv.stale)
              order by d.posted_at",
            [VarianceCalculator::PER_ORDER, $workOrder],
        ) as $redo) {
            $this->postings->recordPosting($db, (string) $redo->id, $redo->no_scrap === 'true', $redo->reason === null ? null : (string) $redo->reason);
        }
        $postings = $db->select(
            "select distinct on (v.document_id) v.*, v.missing::text as missing_text, v.inputs->>'piecesKg' as pieces_kg
               from variance_results v join inventory_documents d on d.id = v.document_id
              where v.work_order_id = ? and v.scope_type = 'POSTING' and d.status = 'POSTED'
              order by v.document_id, v.version_no desc",
            [$workOrder],
        );

        $missing = ['gyv' => [], 'pvs' => [], 'umv' => []];
        $sum = ['t' => '0', 'tRaw' => '0', 'accounted' => '0', 'good' => '0', 'umv' => '0', 'ckg' => '0', 'scrap' => '0'];
        $formula = null;
        foreach ($postings as $p) {
            foreach ((array) json_decode((string) $p->missing_text, true, 8, JSON_THROW_ON_ERROR) as $k => $list) {
                $missing[(string) $k] = [...($missing[(string) $k] ?? []), ...(array) $list];
            }
            $sum['accounted'] = bcadd($sum['accounted'], self::n($p->accounted), 6);
            $sum['good'] = bcadd($sum['good'], self::n($p->good), 6);
            if ($p->t !== null) {
                $sum['t'] = bcadd($sum['t'], self::n($p->t), 0);
                $sum['tRaw'] = bcadd($sum['tRaw'], self::n($p->t_raw), 6);
                $formula ??= (string) $p->formula_code;
            }
            if ($p->umv !== null) {
                $sum['umv'] = bcadd($sum['umv'], self::n($p->umv), 6);
                $sum['ckg'] = bcadd($sum['ckg'], self::n($p->ckg), 6);
                $sum['scrap'] = bcadd($sum['scrap'], self::n($p->scrap_kg), 6);
            }
        }
        if ($postings === []) {
            $missing = ['gyv' => ['production posted'], 'pvs' => ['production posted'], 'umv' => ['production posted']];
        }
        $stages = $db->selectOne('select 1 as ok from work_order_stages where work_order_id = ? limit 1', [$workOrder]) !== null;
        if ($stages) {
            [$sum, $missing] = $this->acrossProcesses($db, $wo, $postings, $sum, $missing);
        }
        $missing = array_filter(array_map(static fn (array $l) => array_values(array_unique($l)), $missing));
        if (isset($missing['gyv']) && ! isset($missing['pvs'])) {
            $missing['pvs'] = $missing['gyv'];
        }
        if (! isset($missing['gyv']) && $wo->standard_yield === null) {
            $missing['pvs'] = ['standard yield of the routing'];
        }

        // finality (B-6, ADR-0005): closed, nothing Pending QC, everything measured
        $notFinal = [];
        if ($wo->status !== 'CLOSED') {
            $notFinal[] = 'work order not closed';
        }
        $pendingQc = (string) $db->selectOne(
            // the output lots and every lot split off them (a split keeps the stock status, Codex on #109)
            "with recursive out_lots(id) as (
                select m.lot_id from inventory_movements m join inventory_documents d on d.id = m.document_id join production_runs r on r.id = d.source_id
                 where r.work_order_id = ? and d.status = 'POSTED' and m.movement_code = 'OUTPUT_GOOD' and m.lot_id is not null
                union
                select l.id from lots l join out_lots o on l.parent_lot_id = o.id)
             -- goods back from repair or from the customer wait for QC again on their own account (doc 54 W-4, W-8)
             select coalesce(trim_scale(sum(b.qty - p.returned - p.repaired)), 0)::text as q from stock_balances b
               cross join lateral eora_stock_pools(b.location_id, b.item_id, b.lot_id, b.stock_status) p
              where b.stock_status = 'PENDING_QC' and b.qty > 0 and b.lot_id in (select id from out_lots)",
            [$workOrder],
        )->q;
        if (bccomp(self::n($pendingQc), '0', 6) > 0) {
            $notFinal[] = "{$pendingQc} pcs still Pending QC";
        }
        // output without a lot cannot be told apart from other orders' at QC: while the plant holds any of that item
        // Pending QC, this work order's inspection cannot be shown complete (Codex on #109)
        foreach ($db->select(
            "select i.code, trim_scale(sum(b.qty - p.returned - p.repaired))::text as q from items i
               join stock_balances b on b.item_id = i.id and b.lot_id is null and b.stock_status = 'PENDING_QC' and b.qty > 0 and b.plant_id = ?
               cross join lateral eora_stock_pools(b.location_id, b.item_id, b.lot_id, b.stock_status) p
              where i.id in (select m.item_id from inventory_movements m join inventory_documents d on d.id = m.document_id join production_runs r on r.id = d.source_id
                              where r.work_order_id = ? and d.status = 'POSTED' and m.movement_code = 'OUTPUT_GOOD' and m.lot_id is null
                                and m.stock_status = 'PENDING_QC' and m.qty_signed > 0)
              group by i.code having sum(b.qty - p.returned - p.repaired) > 0 order by i.code",
            [$wo->plant_id, $workOrder],
        ) as $nl) {
            $notFinal[] = "{$nl->q} pcs of {$nl->code} (not lot-tracked) still Pending QC at the plant";
        }
        $byDifference = $db->selectOne(
            "select string_agg(distinct c.case_no, ', ') as cases from inventory_movements m join inventory_documents d on d.id = m.document_id
               join production_runs r on r.id = d.source_id left join recon_cases c on c.document_id = d.id and c.case_type = 'UNMEASURED_CONSUMPTION'
              where r.work_order_id = ? and d.status = 'POSTED' and m.measurement_method = 'UNMEASURED_BY_DIFFERENCE'",
            [$workOrder],
        )->cases;
        if ($byDifference !== null) {
            $notFinal[] = "consumption by difference ({$byDifference})";
        }
        // ADR-0005 finality: no pending reversal of a document the result stands on (its postings, the QC dispositions
        // of its output, also of lots split off it: a disposition lot is matched with its ancestors) — until it is
        // decided the numbers may still change (Codex on #109)
        $pendingReversals = $this->pendingReversals($db, $workOrder);
        if ($pendingReversals !== null) {
            $notFinal[] = "reversal requested for {$pendingReversals}, not decided yet";
        }
        if ($reopenedBy !== null) {
            $notFinal[] = $reopenedBy;
        }
        $final = $notFinal === [];

        $r = ['t' => null, 'tRaw' => null, 'gyv' => null, 'gyvPct' => null, 'eRaw' => null, 'e' => null, 'pvs' => null, 'pvsPct' => null, 'umv' => null, 'umvPct' => null];
        if (! isset($missing['gyv'])) {
            $r['t'] = $sum['t'];
            $r['tRaw'] = $sum['tRaw'];
            [$r['gyv'], $r['gyvPct']] = VarianceFormulas::gyv($sum['t'], $sum['accounted']);
            if (! isset($missing['pvs'])) {
                [$r['eRaw'], $r['e'], $r['pvs'], $r['pvsPct']] = VarianceFormulas::pvs($sum['t'], self::n($wo->standard_yield), $sum['good']);
            }
        }
        if (! isset($missing['umv'])) {
            $r['umv'] = $sum['umv'];
            $r['umvPct'] = VarianceFormulas::pct($sum['umv'], $sum['ckg']);
        }
        $status = static fn (string $k) => isset($missing[$k]) ? 'NOT_CALCULABLE' : ($final ? 'FINAL' : 'PROVISIONAL');

        // tolerance (B-3, B-4): per item and plant, else tenant default, else strict; the UMV floor never goes below the scales
        $item = $db->selectOne('select gyv_tol_abs_pcs::text as ga, gyv_tol_pct::text as gp, umv_tol_abs_kg::text as ua, umv_tol_pct::text as up
                                  from item_plan_parameters where plant_id = ? and item_id = ?', [$wo->plant_id, $wo->item_id]);
        $tenant = $db->selectOne('select gyv_abs_pcs::text as ga, gyv_pct::text as gp, umv_abs_kg::text as ua, umv_pct::text as up, scale_resolution_kg::text as scale
                                    from recon_settings');
        $gyvTol = $item?->ga !== null ? ['abs' => $item->ga, 'pct' => $item->gp, 'from' => 'item'] : ($tenant?->ga !== null ? ['abs' => $tenant->ga, 'pct' => $tenant->gp, 'from' => 'tenant'] : null);
        $umvTol = $item?->ua !== null ? ['abs' => $item->ua, 'pct' => $item->up, 'from' => 'item'] : ($tenant?->ua !== null ? ['abs' => $tenant->ua, 'pct' => $tenant->up, 'from' => 'tenant'] : null);
        $scale = self::n($tenant->scale ?? '0.1');
        $weighings = (int) $db->selectOne(
            "select count(*) as n from inventory_movements m join inventory_documents d on d.id = m.document_id join production_runs r on r.id = d.source_id
               join locations l on l.id = m.location_id
              where r.work_order_id = ? and d.status = 'POSTED' and m.qty_signed < 0 and l.location_type = 'MAT_AT_PROD'
                and m.measurement_method in ('WEIGHED_REMAINING', 'WEIGHED_CONSUMED')",
            [$workOrder],
        )->n + (int) $db->selectOne(
            "select count(*) as n from inventory_movements m join inventory_documents d on d.id = m.document_id join production_runs r on r.id = d.source_id
               join locations l on l.id = m.location_id
              where r.work_order_id = ? and d.status = 'POSTED' and m.movement_code = 'OUTPUT_SCRAP' and m.qty_signed > 0 and l.location_type = 'SCRAP_YARD'",
            [$workOrder],
        )->n;
        $floor = bcmul($scale, (string) $weighings, 6);
        // the percentage is compared unrounded (the stored one is rounded for display)
        $gyvBreach = $status('gyv') === 'FINAL' && $r['gyv'] !== null ? self::breach($r['gyv'], $sum['t'], $gyvTol, '0', true) : null;
        $umvBreach = $status('umv') === 'FINAL' && $r['umv'] !== null ? self::breach($r['umv'], $sum['ckg'], $umvTol, $floor, false) : null;

        $inputs = ['postings' => count($postings), 'accounted' => $sum['accounted'], 'good' => $sum['good'], 'ckg' => $sum['ckg'], 'scrapKg' => $sum['scrap'],
            'standardYield' => $wo->standard_yield, 'notFinalBecause' => $notFinal, 'gyvTolerance' => $gyvTol, 'umvTolerance' => $umvTol,
            'scaleResolutionKg' => $scale, 'weighings' => $weighings, 'umvFloorKg' => $floor];
        $id = (string) $db->selectOne(
            "insert into variance_results (tenant_id, plant_id, scope_type, work_order_id, version_no, formula_code, inputs, t_raw, t, accounted, good,
                    gyv, gyv_pct, e_raw, e, pvs, pvs_pct, ckg, scrap_kg, umv, umv_pct, gyv_status, pvs_status, umv_status, missing, gyv_breach, umv_breach)
             values ((select c.tenant from ctx_api.context() c), ?, 'WORK_ORDER', ?,
                     (select coalesce(max(version_no), 0) + 1 from variance_results where work_order_id = ? and scope_type = 'WORK_ORDER'), ?, ?::jsonb,
                     ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?) returning id",
            [$wo->plant_id, $workOrder, $workOrder, $r['t'] === null ? null : $formula, json_encode($inputs, JSON_THROW_ON_ERROR),
                $r['tRaw'], $r['t'], $sum['accounted'], $sum['good'], $r['gyv'], $r['gyvPct'], $r['eRaw'], $r['e'], $r['pvs'], $r['pvsPct'],
                $r['umv'] === null ? null : $sum['ckg'], $r['umv'] === null ? null : $sum['scrap'], $r['umv'], $r['umvPct'],
                $status('gyv'), $status('pvs'), $status('umv'), json_encode((object) $missing, JSON_THROW_ON_ERROR), $gyvBreach, $umvBreach],
        )->id;

        if (($gyvBreach || $umvBreach) && $db->selectOne(
            "select 1 as ok from recon_cases where work_order_id = ? and case_type = 'VARIANCE_BREACH' and status <> 'CLOSED'", [$workOrder]) === null) {
            $parts = [];
            if ($gyvBreach) {
                $parts[] = "GYV {$r['gyv']} pcs".($r['gyvPct'] === null ? '' : " ({$r['gyvPct']} %)").' beyond '.self::describe($gyvTol, 'pcs', null);
            }
            if ($umvBreach) {
                $parts[] = 'UMV '.rtrim(rtrim((string) $r['umv'], '0'), '.').' kg'.($r['umvPct'] === null ? '' : " ({$r['umvPct']} %)").' beyond '.self::describe($umvTol, 'kg', $floor);
            }
            $this->cases->openBreach($db, (string) $wo->plant_id, $workOrder, $id, "{$wo->wo_no}: ".implode('; ', $parts));
        }

        return $id;
    }

    /**
     * The work order as a whole when it has several processes (D-173, doc 58 P-11): the pieces that came into it — what its
     * material allows and what it took from a rack, less what it sent back — against the last process's Good and every NG.
     * What one process used and the next did not find is counted once; kilograms leave out the pieces in between.
     *
     * @param  array<stdClass>  $postings
     * @param  array<string, numeric-string>  $sum
     * @param  array<string, array<mixed>>  $missing
     * @return array{array<string, numeric-string>, array<string, array<mixed>>}
     */
    private function acrossProcesses(EoraPostgresConnection $db, stdClass $wo, array $postings, array $sum, array $missing): array
    {
        $own = static fn (array $list): array => array_values(array_filter($list, static fn (mixed $m): bool => $m !== VarianceCalculator::PER_ORDER));
        $missing['pvs'] = $own($missing['pvs']);
        $missing['umv'] = $own($missing['umv']);
        $first = $db->selectOne(
            "select coalesce(sum(coalesce(v.t, 0)) filter (where v.formula_code <> 'STAGE_V1'), 0)::text as t, coalesce(sum(coalesce(v.t_raw, 0)) filter (where v.formula_code <> 'STAGE_V1'), 0)::text as t_raw,
                    coalesce(sum(coalesce(v.t, 0) - v.accounted), 0)::text as gone
               from unnest(?::uuid[]) as p (id) join variance_results v on v.id = p.id",
            ['{'.implode(',', array_map(static fn (stdClass $p): string => (string) $p->id, $postings)).'}'],
        );
        // pieces of a process that came to the line or left it other than by a result: from a rack and back, scrapped with the
        // close, found by a count (more or less than the data), and repaired. Repaired ones are in the pieces already (their
        // NG left, the next process uses them) and come back in kilograms only
        $moved = '0';
        $movedKg = '0';
        foreach ($db->select(
            "select m.item_id, i.code, trim_scale(coalesce(sum(m.qty_signed) filter (where m.movement_code in ('ISSUE_TO_PROD', 'RETURN_FROM_PROD', 'WO_CLOSE_SCRAP', 'ADJ_PLUS')), 0))::text as net,
                    trim_scale(coalesce(sum(m.qty_signed) filter (where m.movement_code in ('COUNT_DIFFERENCE', 'ADJ_MINUS')), 0))::text as gone,
                    trim_scale(coalesce(sum(m.qty_signed) filter (where m.movement_code = 'REWORK_IN'), 0))::text as repaired
               from inventory_movements m join locations l on l.id = m.location_id and l.location_type = 'MAT_AT_PROD' join items i on i.id = m.item_id
              where m.wo_id = ? and m.movement_code in ('ISSUE_TO_PROD', 'RETURN_FROM_PROD', 'WO_CLOSE_SCRAP', 'ADJ_PLUS', 'ADJ_MINUS', 'COUNT_DIFFERENCE', 'REWORK_IN')
                and m.item_id in (select s.output_item_id from work_order_stages s where s.work_order_id = ?) group by m.item_id, i.code",
            [$wo->id, $wo->id],
        ) as $x) {
            $net = self::n($x->net);
            $weighed = bcadd($net, self::n($x->repaired), 6);
            $moved = bcadd($moved, $net, 6);
            $first->gone = bcsub(self::n($first->gone), self::n($x->gone), 6);
            if (bccomp($weighed, '0', 6) !== 0) {
                $kg = $this->postings->weight($db, (string) $x->item_id, $this->today($db, (string) $wo->plant_id))?->kg;
                if ($kg === null) {
                    $missing['umv'][] = "net weight of {$x->code}";
                } else {
                    $movedKg = bcadd($movedKg, bcmul($weighed, self::n($kg), 6), 6);
                }
            }
        }
        $sum['t'] = bcadd(self::n($first->t), $moved, 0);
        $sum['tRaw'] = bcadd(self::n($first->t_raw), $moved, 6);
        $sum['accounted'] = bcsub($sum['t'], self::n($first->gone), 6);
        $sum['good'] = self::n($db->selectOne(
            "select coalesce(sum(m.qty_signed), 0)::text as q from inventory_movements m join inventory_documents d on d.id = m.document_id and d.status = 'POSTED'
               join production_runs r on r.id = d.source_id join locations l on l.id = m.location_id and l.location_type not like 'V\\_%'
              where r.work_order_id = ? and d.doc_type = 'PRODUCTION_POSTING' and m.movement_code = 'OUTPUT_GOOD' and m.qty_signed > 0 and m.item_id = ?",
            [$wo->id, $wo->item_id],
        )->q);
        if ($missing['umv'] === []) {
            $pieces = '0';
            $sum['ckg'] = $movedKg;
            $sum['scrap'] = '0';
            foreach ($postings as $p) {
                $sum['ckg'] = bcadd($sum['ckg'], self::n($p->ckg), 6);
                $sum['scrap'] = bcadd($sum['scrap'], self::n($p->scrap_kg), 6);
                $pieces = bcadd($pieces, self::n($p->pieces_kg), 6);
            }
            $sum['umv'] = bcsub(bcsub($sum['ckg'], $pieces, 6), $sum['scrap'], 6);
        }

        return [$sum, $missing];
    }

    private function today(EoraPostgresConnection $db, string $plant): string
    {
        return (string) $db->selectOne('select eora_plant_calendar_date(?)::text as d', [$plant])->d;
    }

    /**
     * BR-REC-05: after a reversal is posted, every work order whose latest result is FINAL and stood on what it undid —
     * a production posting of the WO, or Pending QC stock it moved back (by lot; an item without lots by plant) — gets a
     * new PROVISIONAL version naming the reversal. The FINAL one stays as history.
     *
     * @return list<string> the work orders reopened
     */
    public function reopenAfterReversal(EoraPostgresConnection $db, string $reversal): array
    {
        $r = $db->selectOne(
            'select r.doc_no, r.plant_id, o.id as original, o.doc_type, o.doc_no as original_no from inventory_documents r
               join inventory_documents o on o.id = r.reverses_document_id where r.id = ?',
            [$reversal],
        );
        if ($r === null || ! in_array($r->doc_type, ['PRODUCTION_POSTING', 'QC_DISPOSITION'], true)) {
            return [];
        }
        // R-10 (doc 45 §3.4), doc 54 W-8: a QC decision on goods back from the customer or from repair never reopens the
        // work orders that made them
        if ($db->selectOne('select 1 as ok from customer_return_dispositions where document_id = ? union all select 1 from repaired_stock_documents where document_id = ?',
            [$r->original, $r->original]) !== null) {
            return [];
        }
        if ($r->doc_type === 'PRODUCTION_POSTING') {
            // the run's work order is locked first, as reconcile() does: posting results are written one at a time (Codex on #109)
            $db->selectOne('select w.id from work_orders w join production_runs pr on pr.work_order_id = w.id join inventory_documents d on d.source_id = pr.id
                             where d.id = ? for update of w', [$r->original]);
            $this->recalculateRun($db, (string) $r->original);
        }
        $affected = $r->doc_type === 'PRODUCTION_POSTING'
            ? $db->select('select pr.work_order_id as id from inventory_documents d join production_runs pr on pr.id = d.source_id where d.id = ?', [$r->original])
            : $db->select(
                "select distinct pr.work_order_id as id from inventory_movements q
                   join inventory_movements m on m.movement_code = 'OUTPUT_GOOD' and m.qty_signed > 0 and m.item_id = q.item_id
                    and (m.lot_id in (with recursive anc(id) as (select q.lot_id union select l.parent_lot_id from lots l join anc on l.id = anc.id where l.parent_lot_id is not null)
                                      select id from anc) or (q.lot_id is null and m.lot_id is null))
                   join inventory_documents d on d.id = m.document_id and d.status = 'POSTED' and d.plant_id = ?
                   join production_runs pr on pr.id = d.source_id
                  where q.document_id = ?",
                [$r->plant_id, $r->original],
            );
        $reopened = [];
        foreach ($affected as $wo) {
            // locked before the latest result is read (Codex on #109)
            $db->selectOne('select id from work_orders where id = ? for update', [$wo->id]);
            $latest = $db->selectOne(
                "select gyv_status, pvs_status, umv_status from variance_results where work_order_id = ? and scope_type = 'WORK_ORDER'
                  order by version_no desc limit 1",
                [$wo->id],
            );
            if ($latest !== null && in_array('FINAL', [$latest->gyv_status, $latest->pvs_status, $latest->umv_status], true)) {
                $this->reconcile($db, (string) $wo->id, "reversal {$r->doc_no} of {$r->original_no}");
                $reopened[] = (string) $wo->id;
            }
        }

        return $reopened;
    }

    /**
     * The documents a work order result stands on with a reversal requested and not decided yet (its postings, the QC
     * dispositions of its output and of lots split off it, never those of goods back from the customer or from repair,
     * R-10, doc 54 W-8),
     * comma-separated; null when none. ADR-0005: such a result is
     * not final, whatever status was stored before the request (Codex on #110).
     */
    public function pendingReversals(EoraPostgresConnection $db, string $workOrder): ?string
    {
        return $db->selectOne(
            "select string_agg(distinct o.doc_no, ', ') as docs from inventory_documents rv join inventory_documents o on o.id = rv.reverses_document_id
              where rv.doc_type = 'REVERSAL' and rv.status = 'SUBMITTED' and (
                    o.id in (select d.id from inventory_documents d join production_runs r on r.id = d.source_id
                              where d.doc_type = 'PRODUCTION_POSTING' and r.work_order_id = ?)
                 or (o.doc_type = 'QC_DISPOSITION' and not exists (select 1 from customer_return_dispositions x where x.document_id = o.id)
                     and not exists (select 1 from repaired_stock_documents x where x.document_id = o.id) and exists (
                      select 1 from inventory_movements q join inventory_movements m on m.movement_code = 'OUTPUT_GOOD' and m.qty_signed > 0
                         and m.item_id = q.item_id and (m.lot_id in (with recursive anc(id) as (select q.lot_id union select l.parent_lot_id from lots l join anc on l.id = anc.id where l.parent_lot_id is not null)
                                      select id from anc) or (q.lot_id is null and m.lot_id is null))
                        join inventory_documents d on d.id = m.document_id and d.status = 'POSTED' and d.plant_id = o.plant_id
                        join production_runs r on r.id = d.source_id
                       where q.document_id = o.id and r.work_order_id = ?)))",
            [$workOrder, $workOrder],
        )->docs;
    }

    /**
     * A reversed posting of a run may have carried the run's setup allowance (per run, FormulaCatalog): every other POSTED
     * posting of that run gets a new result version on today's rules, keeping its "No scrap" and over-report reason; the
     * earlier versions stay (Codex on #109).
     */
    private function recalculateRun(EoraPostgresConnection $db, string $reversedPosting): void
    {
        foreach ($db->select(
            "select d.id, (select v.inputs->>'noScrap' from variance_results v where v.document_id = d.id and v.scope_type = 'POSTING' order by v.version_no desc limit 1) as no_scrap,
                    (select v.over_report_reason from variance_results v where v.document_id = d.id and v.scope_type = 'POSTING' order by v.version_no desc limit 1) as reason
               from inventory_documents d
              where d.doc_type = 'PRODUCTION_POSTING' and d.status = 'POSTED' and d.id <> ?
                and d.source_id = (select x.source_id from inventory_documents x where x.id = ?)
              order by d.posted_at",
            [$reversedPosting, $reversedPosting],
        ) as $p) {
            $this->postings->recordPosting($db, (string) $p->id, $p->no_scrap === 'true', $p->reason === null ? null : (string) $p->reason);
        }
    }

    /**
     * ADR-0005: breach = |v| > abs AND |v| ÷ base > pct (unrounded); strict default (nothing configured): pieces |v| ≥ 1,
     * mass |v| > floor. Without a base (0) only the amount counts.
     *
     * @param  array{abs: string, pct: string, from: string}|null  $tol
     */
    public static function breach(string $value, string $base, ?array $tol, string $floor, bool $pieces): bool
    {
        $abs = self::abs(self::n($value));
        if ($tol === null) {
            return $pieces ? bccomp($abs, '1', 6) >= 0 : bccomp($abs, self::n($floor), 6) > 0;
        }
        $limit = bccomp(self::n($tol['abs']), self::n($floor), 6) >= 0 ? self::n($tol['abs']) : self::n($floor);

        $base = self::n($base);
        if (bccomp($base, '0', 6) === 0) {
            return bccomp($abs, $limit, 6) > 0;
        }

        return bccomp($abs, $limit, 6) > 0 && bccomp(bcdiv(bcmul($abs, '100', 12), self::abs($base), 12), self::n($tol['pct']), 12) > 0;
    }

    /** @param  array{abs: string, pct: string, from: string}|null  $tol */
    private static function describe(?array $tol, string $unit, ?string $floor): string
    {
        if ($tol === null) {
            return $floor === null ? 'the strict default (any piece)' : 'the strict default (measurement floor '.rtrim(rtrim($floor, '0'), '.')." {$unit})";
        }

        return "the {$tol['from']} tolerance ({$tol['abs']} {$unit} and {$tol['pct']} %)";
    }

    /**
     * @param  numeric-string  $v
     * @return numeric-string
     */
    private static function abs(string $v): string
    {
        return str_starts_with($v, '-') ? bcmul($v, '-1', 6) : $v;
    }

    /** @return numeric-string */
    private static function n(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        if (! is_numeric($text)) {
            throw new LogicException('Expected a number.');
        }

        return $text;
    }
}
