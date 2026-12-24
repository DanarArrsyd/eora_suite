<?php

declare(strict_types=1);

namespace App\Modules\Traceability\Variance;

use App\Modules\Production\Application\WorkOrderStages;
use App\Platform\Database\EoraPostgresConnection;
use LogicException;
use stdClass;

/**
 * Theoretical output and variance indicators of a production posting (M5 step 8, doc 02, ADR-0005, D-144 B-5/B-8).
 *
 * Inputs come from the ledger and the versioned engineering data in force on the posting's production date: consumed C
 * per material (consume legs), the conversion profile version VALIDATED for (WO item ← material), the standard yield of
 * the WO's routing version, the net weight the WO snapshotted (else the one in force), outputs G / NR / NJ, scrap S in kg.
 * Anything missing makes that indicator NOT_CALCULABLE with the missing inputs named — never a guess, and never a reason
 * to refuse the posting. Results are PROVISIONAL here; FINAL arrives with the WO close (step 9, B-6).
 */
final class VarianceCalculator
{
    /** A result of one process says nothing of these two: yield and kilograms are of the whole part (D-173, doc 58 P-11). */
    public const string PER_ORDER = 'worked out for the whole work order, as the part has several processes';

    /** Pieces of a process: as many come out as went in. */
    private const string PIECES = 'STAGE_V1';

    /**
     * T of consumed materials for the WO item on a date. Lines without a profile are other components (e.g. weld nuts):
     * they do not count; with no profile at all T is not calculable. Each profiled material is a required component of
     * the same piece, so the piece count is the smallest of their yields, never their sum. A setup allowance is per run:
     * only the run's first posting that consumes a material deducts it (`$run`; `$document` = the posting itself, when
     * it is already posted).
     *
     * @param  list<array{item: string, qty: string}>  $lines
     * @return array{t: ?numeric-string, tRaw: ?numeric-string, formula: ?string, profileVersionId: ?string, materials: list<array<string, mixed>>, missing: list<string>}
     */
    public function theoretical(EoraPostgresConnection $db, string $workOrder, string $date, array $lines, ?string $run = null, ?string $document = null): array
    {
        // paired blanking (D-130): every stroke makes one piece of each side, so the pieces it allows count both sides
        $wo = $db->selectOne('select w.item_id, i.code, rv.paired_item_id from work_orders w join items i on i.id = w.item_id
                                left join routing_versions rv on rv.id = w.routing_version_id where w.id = ?', [$workOrder]);
        $sides = $wo->paired_item_id === null ? '1' : '2';
        $t = null;
        $tRaw = null;
        $formula = null;
        $profileVersion = null;
        $materials = [];
        $missing = [];
        $without = [];
        $used = null;
        foreach ($lines as $line) {
            $m = $db->selectOne('select i.code, u.code as uom from items i join uoms u on u.id = i.base_uom_id where i.id = ?', [$line['item']]);
            if (self::madeByProcess($db, $workOrder, $line['item'])) {
                $pieces = self::n($line['qty']);
                $whole = bcadd($pieces, '0', 0);
                $used = $pieces;
                $materials[] = ['itemCode' => $m->code, 'qty' => $pieces, 'uom' => $m->uom, 'formula' => self::PIECES, 'profileVersion' => null, 'inputs' => [], 'sides' => 1, 'setupTakenEarlier' => false, 't' => $whole];

                continue;
            }
            $v = $this->profile($db, $workOrder, (string) $wo->item_id, $line['item'], $date);
            if ($v === null) {
                $without[] = (string) $m->code;

                continue;
            }
            $cp = self::values((string) $v->inputs);
            $qty = self::n($line['qty']);
            $setupTaken = $run !== null && $this->earlierConsumption($db, $run, $document, $line['item']);
            if ($setupTaken) {
                // an earlier posting of the run already took the per-run setup allowance (FormulaCatalog)
                $cp['setup_mm'] = '0';
                $cp['setup_sheets'] = '0';
            }
            if ($v->formula_code === 'COIL_V1') {
                if ($m->uom !== 'KG') {
                    $missing[] = "{$m->code} in KG (it is counted in {$m->uom})";

                    continue;
                }
                [$raw, $whole] = VarianceFormulas::coilT($qty, $cp);
            } else {
                if (bccomp($qty, bcadd($qty, '0', 0), 6) !== 0) {
                    $missing[] = "{$m->code} in whole sheets";

                    continue;
                }
                [$raw, $whole] = VarianceFormulas::sheetT($qty, $cp);
            }
            $whole = bcmul($whole, $sides, 0);
            if ($t === null || bccomp($whole, $t, 0) < 0) {
                $t = $whole;
                $tRaw = bcmul($raw, $sides, 6);
                $formula = (string) $v->formula_code;
                $profileVersion = (string) $v->id;
            }
            $materials[] = ['itemCode' => $m->code, 'qty' => $qty, 'uom' => $m->uom, 'formula' => $v->formula_code, 'profileVersion' => (int) $v->version_no,
                'inputs' => $cp, 'sides' => (int) $sides, 'setupTakenEarlier' => $setupTaken, 't' => $whole];
        }
        if ($used !== null) {
            // the pieces of the process before decide, whatever its other materials allow (D-173)
            return ['t' => bcadd($used, '0', 0), 'tRaw' => $used, 'formula' => self::PIECES, 'profileVersionId' => null, 'materials' => $materials, 'missing' => []];
        }
        if ($materials === [] && $missing === []) {
            $missing[] = $without === [] ? 'material consumed' : 'validated conversion profile of '.$wo->code.' from '.implode(', ', array_unique($without));
        }

        return $missing === [] && $t !== null && $tRaw !== null
            ? ['t' => $t, 'tRaw' => $tRaw, 'formula' => $formula, 'profileVersionId' => $profileVersion, 'materials' => $materials, 'missing' => []]
            : ['t' => null, 'tRaw' => null, 'formula' => null, 'profileVersionId' => null, 'materials' => $materials, 'missing' => $missing];
    }

    /**
     * Ckg of UMV (ADR-0005): the mass of every consumed line, independent of nesting / pitch theory. KG is its own mass; a
     * sheet weighs through its profile's sheet size; any other unit through the item's validated net weight in force. A
     * line whose mass cannot be found makes UMV not calculable — it is never left out of the balance. Pieces of an earlier
     * process are: their mass came in with the raw material, in this work order or as what it took from a rack (D-173).
     *
     * @param  list<array{item: string, qty: string}>  $lines
     * @return array{kg: ?numeric-string, parts: list<array<string, mixed>>, missing: list<string>}
     */
    public function consumedKg(EoraPostgresConnection $db, string $workOrder, string $woItem, string $date, array $lines): array
    {
        $kg = '0';
        $parts = [];
        $missing = [];
        foreach ($lines as $line) {
            if (self::madeByProcess($db, $workOrder, $line['item'])) {
                $parts[] = ['itemCode' => null, 'qty' => self::n($line['qty']), 'uom' => null, 'kg' => null, 'basis' => 'pieces of the process before'];

                continue;
            }
            $m = $db->selectOne('select i.code, u.code as uom from items i join uoms u on u.id = i.base_uom_id where i.id = ?', [$line['item']]);
            $qty = self::n($line['qty']);
            $basis = 'KG';
            if ($m->uom === 'KG') {
                $mass = $qty;
            } else {
                $v = $this->profile($db, $workOrder, $woItem, $line['item'], $date);
                if ($v !== null && $v->formula_code === 'SHEET_V1') {
                    $mass = bcmul($qty, VarianceFormulas::sheetKg(self::values((string) $v->inputs)), 6);
                    $basis = 'sheet size';
                } else {
                    $w = $this->weight($db, $line['item'], $date);
                    if ($w === null) {
                        $missing[] = "mass of {$m->code} (no validated net weight per {$m->uom})";

                        continue;
                    }
                    $mass = bcmul($qty, self::n($w->kg), 6);
                    $basis = 'net weight v'.$w->version_no;
                }
            }
            $kg = bcadd($kg, $mass, 6);
            $parts[] = ['itemCode' => $m->code, 'qty' => $qty, 'uom' => $m->uom, 'kg' => $mass, 'basis' => $basis];
        }
        if ($parts === [] && $missing === []) {
            $missing[] = 'material consumed';
        }

        return ['kg' => $missing === [] ? $kg : null, 'parts' => $parts, 'missing' => $missing];
    }

    private static function madeByProcess(EoraPostgresConnection $db, string $workOrder, string $item): bool
    {
        return $db->selectOne('select 1 as ok from work_order_stages where work_order_id = ? and output_item_id = ?', [$workOrder, $item]) !== null;
    }

    /** The conversion profile version of (WO item ← material): the one the WO froze at release (BR-PLN-01) first, else the one in force. */
    private function profile(EoraPostgresConnection $db, string $workOrder, string $woItem, string $material, string $date): ?stdClass
    {
        $columns = "v.id, v.version_no, v.formula_code, (select jsonb_object_agg(e.key, e.value ->> 'value') from jsonb_each(v.inputs) e)::text as inputs";

        return $db->selectOne(
            "select {$columns} from work_order_materials m join conversion_profile_versions v on v.id = m.conversion_profile_version_id
              where m.work_order_id = ? and m.component_item_id = ? order by m.line_no limit 1",
            [$workOrder, $material],
        ) ?? $db->selectOne(
            "select {$columns} from conversion_profiles p join conversion_profile_versions v on v.profile_id = p.id
              where p.item_id = ? and p.input_item_id = ? and p.status = 'ACTIVE' and v.status = 'VALIDATED'
                and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date)
              order by v.effective_from desc limit 1",
            [$woItem, $material, $date, $date],
        );
    }

    /** Another POSTED production posting of the run, before this one, consumed the material (its setup allowance is taken). */
    private function earlierConsumption(EoraPostgresConnection $db, string $run, ?string $document, string $item): bool
    {
        return $db->selectOne(
            "select 1 as ok from inventory_documents d join inventory_movements m on m.document_id = d.id
              where d.doc_type = 'PRODUCTION_POSTING' and d.source_id = ? and d.status = 'POSTED' and d.id is distinct from ?::uuid
                and (?::uuid is null or d.posted_at < (select x.posted_at from inventory_documents x where x.id = ?::uuid))
                and m.movement_code = 'CONSUME' and m.qty_signed < 0 and m.item_id = ? limit 1",
            [$run, $document, $document, $document, $item],
        ) !== null;
    }

    /** The validated net weight of an item in force on a date. */
    public function weight(EoraPostgresConnection $db, string $item, string $date): ?stdClass
    {
        return $db->selectOne(
            "select net_weight_kg::text as kg, version_no from item_weights where item_id = ? and status = 'VALIDATED'
               and effective_from <= ?::date and (effective_to is null or effective_to >= ?::date) order by effective_from desc limit 1",
            [$item, $date, $date],
        );
    }

    /** Calculate and store the next version of a posting's result; returns its id. */
    public function recordPosting(EoraPostgresConnection $db, string $document, bool $noScrap, ?string $overReportReason): string
    {
        $d = $db->selectOne(
            'select d.id, d.plant_id, d.production_date::text as day, r.id as run_id, r.work_order_id, w.item_weight_id, w.item_id, rv.standard_yield, rv.version_no as routing_version
               from inventory_documents d join production_runs r on r.id = d.source_id join work_orders w on w.id = r.work_order_id
               left join routing_versions rv on rv.id = w.routing_version_id where d.id = ?',
            [$document],
        );
        $day = (string) $d->day;
        $consumed = array_values(array_map(static fn (stdClass $c) => ['item' => (string) $c->item_id, 'qty' => (string) $c->qty], $db->select(
            "select m.item_id, trim_scale(sum(-m.qty_signed))::text as qty from inventory_movements m join locations l on l.id = m.location_id
              where m.document_id = ? and m.movement_code = 'CONSUME' and m.qty_signed < 0 and l.location_type = 'MAT_AT_PROD' group by m.item_id order by m.item_id",
            [$document],
        )));
        $theory = $this->theoretical($db, (string) $d->work_order_id, $day, $consumed, (string) $d->run_id, $document);
        $mass = $this->consumedKg($db, (string) $d->work_order_id, (string) $d->item_id, $day, $consumed);
        $outputs = $db->select(
            "select m.item_id, i.code, trim_scale(sum(m.qty_signed) filter (where m.movement_code = 'OUTPUT_GOOD'))::text as good,
                    trim_scale(sum(m.qty_signed))::text as total
               from inventory_movements m join items i on i.id = m.item_id join locations l on l.id = m.location_id
              where m.document_id = ? and m.movement_code in ('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT') and m.qty_signed > 0
                and l.location_type not like 'V\\_%' group by m.item_id, i.code order by i.code",
            [$document],
        );
        $stage = WorkOrderStages::ofRun($db, (string) $d->run_id);
        // one counted process makes the part from the raw material by itself: its result says everything
        $several = $stage !== null && ($stage->inputItemId !== null || $stage->outputItemId !== null);
        $accounted = '0';
        $good = '0';
        $piecesKg = '0';
        $umvMissing = [];
        $out = [];
        foreach ($outputs as $o) {
            $accounted = bcadd($accounted, self::n($o->total), 6);
            $good = bcadd($good, self::n($o->good ?? '0'), 6);
            // good pieces of a process stay in the work order; only its NG leaves it (D-173)
            $leaves = $stage?->outputItemId === (string) $o->item_id ? bcsub(self::n($o->total), self::n($o->good ?? '0'), 6) : self::n($o->total);
            $w = $o->item_id === $d->item_id && $d->item_weight_id !== null
                ? $db->selectOne('select net_weight_kg::text as kg, version_no from item_weights where id = ?', [$d->item_weight_id])
                : $this->weight($db, (string) $o->item_id, $day);
            if (bccomp($leaves, '0', 6) > 0) {
                if ($w?->kg === null) {
                    $umvMissing[] = "net weight of {$o->code}";
                } else {
                    $piecesKg = bcadd($piecesKg, bcmul($leaves, self::n($w->kg), 6), 6);
                }
            }
            $out[] = ['itemCode' => $o->code, 'pieces' => $o->total, 'good' => $o->good ?? '0', 'netWeightKg' => $w?->kg, 'weightVersion' => $w?->version_no];
        }
        $scrap = $db->select(
            "select u.code as uom, trim_scale(sum(m.qty_signed))::text as qty from inventory_movements m join uoms u on u.id = m.uom_id join locations l on l.id = m.location_id
              where m.document_id = ? and m.movement_code = 'OUTPUT_SCRAP' and m.qty_signed > 0 and l.location_type = 'SCRAP_YARD' group by u.code",
            [$document],
        );
        $scrapKg = '0';
        foreach ($scrap as $s) {
            if ($s->uom === 'KG') {
                $scrapKg = bcadd($scrapKg, self::n($s->qty), 6);
            } else {
                $umvMissing[] = "scrap weighed in KG (posted in {$s->uom})";
            }
        }
        if ($scrap === [] && ! $noScrap) {
            $umvMissing[] = 'weighed scrap or "No scrap"';
        }

        $missing = [];
        $r = ['t_raw' => null, 't' => null, 'gyv' => null, 'gyv_pct' => null, 'e_raw' => null, 'e' => null, 'pvs' => null, 'pvs_pct' => null, 'umv' => null, 'umv_pct' => null];
        if ($theory['t'] === null) {
            $missing['gyv'] = $theory['missing'];
            $missing['pvs'] = $theory['missing'];
        } else {
            $r['t_raw'] = $theory['tRaw'];
            $r['t'] = $theory['t'];
            [$r['gyv'], $r['gyv_pct']] = VarianceFormulas::gyv($theory['t'], $accounted);
            if ($several) {
                $missing['pvs'] = [self::PER_ORDER];
            } elseif ($d->standard_yield === null) {
                $missing['pvs'] = ['standard yield of the routing'];
            } else {
                [$r['e_raw'], $r['e'], $r['pvs'], $r['pvs_pct']] = VarianceFormulas::pvs($theory['t'], self::n($d->standard_yield), $good);
            }
        }
        // UMV stands on measured mass, not on nesting / pitch theory (ADR-0005): its own inputs only
        $umvMissing = array_values(array_unique([...$mass['missing'], ...$umvMissing, ...($several ? [self::PER_ORDER] : [])]));
        if ($umvMissing === [] && $mass['kg'] !== null) {
            [$r['umv'], $r['umv_pct']] = VarianceFormulas::umv($mass['kg'], $piecesKg, $scrapKg);
        } else {
            $missing['umv'] = $umvMissing;
        }
        $status = static fn (string $k) => isset($missing[$k]) ? 'NOT_CALCULABLE' : 'PROVISIONAL';
        $inputs = ['productionDate' => $day, 'materials' => $theory['materials'], 'consumedMass' => $mass['parts'], 'outputs' => $out, 'scrapKg' => $scrapKg, 'noScrap' => $noScrap,
            'standardYield' => $d->standard_yield, 'routingVersion' => $d->routing_version, 'piecesKg' => $piecesKg];

        return (string) $db->selectOne(
            'insert into variance_results (tenant_id, plant_id, scope_type, document_id, work_order_id, run_id, version_no, formula_code, profile_version_id, inputs,
                    t_raw, t, accounted, good, gyv, gyv_pct, e_raw, e, pvs, pvs_pct, ckg, scrap_kg, umv, umv_pct, gyv_status, pvs_status, umv_status, missing,
                    over_reported, over_report_reason)
             values ((select c.tenant from ctx_api.context() c), ?, \'POSTING\', ?, ?, ?,
                     (select coalesce(max(version_no), 0) + 1 from variance_results where document_id = ?), ?, ?, ?::jsonb,
                     ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?) returning id',
            [$d->plant_id, $document, $d->work_order_id, $d->run_id, $document, $theory['formula'], $theory['profileVersionId'], json_encode($inputs, JSON_THROW_ON_ERROR),
                $r['t_raw'], $r['t'], $accounted, $good, $r['gyv'], $r['gyv_pct'], $r['e_raw'], $r['e'], $r['pvs'], $r['pvs_pct'],
                $mass['kg'], $scrapKg, $r['umv'], $r['umv_pct'], $status('gyv'), $status('pvs'), $status('umv'),
                json_encode((object) $missing, JSON_THROW_ON_ERROR), $overReportReason !== null, $overReportReason],
        )->id;
    }

    /** @return array<string, numeric-string> the profile input values as exact decimal text (jsonb ->> keeps the stored number) */
    private static function values(string $json): array
    {
        $out = [];
        foreach ((array) json_decode($json, true, 4, JSON_THROW_ON_ERROR) as $k => $v) {
            if (is_string($v) && is_numeric($v)) {
                $out[(string) $k] = $v;
            }
        }

        return $out;
    }

    /** @return numeric-string a number read from the database */
    private static function n(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        if (! is_numeric($text)) {
            throw new LogicException('Expected a number from the ledger.');
        }

        return $text;
    }
}
