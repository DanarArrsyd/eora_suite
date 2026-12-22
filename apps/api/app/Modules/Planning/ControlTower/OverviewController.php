<?php

declare(strict_types=1);

namespace App\Modules\Planning\ControlTower;

use App\Modules\Production\Queries\UnplannedReportsQuery;
use App\Platform\Access\Authorizer;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Query\QueryDefinition;
use App\Platform\Query\QueryRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * CT-0 Overview (doc 19 §3/§9, D-146 D-2/D-5/D-6): four decision KPIs, the material flow strip, the exception queue and
 * "will FG supply cover customer dues each day?" — all read live from the same `ct.*` lists the cards drill to, inside
 * the reader's `planning.control_tower.view` scope. A widget whose module view permission the reader lacks comes back
 * `locked` with no number (never a zero). Optional `filter[plantId|customerId|itemId]` narrows every widget.
 */
final class OverviewController
{
    private const int SLA_HOURS = 24;

    /** Exception order after the due date (doc 19 §3 CT-0). */
    private const array ORDER = ['UNPLANNED_REVIEW_OVERDUE', 'DELIVERY_AT_RISK', 'MATERIAL_SHORTAGE', 'PENDING_QC_AGING', 'VARIANCE_CASE'];

    public function __construct(private readonly Authorizer $authorizer, private readonly QueryRunner $runner) {}

    /** The overview of the plants the reader sees. */
    public function show(Request $request): JsonResponse
    {
        $db = $this->db();
        $scopes = $this->authorizer->requireAnyOf($db, ['planning.control_tower.view']);
        $input = $request->query('filter');
        $filter = [];
        foreach (['plantId', 'customerId', 'itemId'] as $key) {
            if (is_array($input) && is_string($input[$key] ?? null) && $input[$key] !== '') {
                $filter[$key] = $input[$key];
            }
        }
        $can = fn (string $permission): bool => $this->authorizer->scopes($db, $permission) !== [];
        $today = (string) $db->selectOne('select '.CtSql::TODAY.'::text as d')->d;
        [$where, $bindings] = (new CtPlants)->scopePredicate($scopes);
        // a widget read straight from the ledger sees the plants of the Control Tower scope AND of its module permission;
        // none in common = the widget is locked (null), never zero
        $plantsFor = function (string $permission) use ($db, $where, $bindings, $filter): ?string {
            $module = $this->authorizer->scopes($db, $permission);
            if ($module === []) {
                return null;
            }
            [$also, $alsoBindings] = (new CtPlants)->scopePredicate($module);
            $ids = array_map(static fn (stdClass $p) => (string) $p->id, $db->select(
                "select p.id from plants p where {$where} and {$also}".(isset($filter['plantId']) ? ' and p.id = ?::uuid' : ''),
                [...$bindings, ...$alsoBindings, ...(isset($filter['plantId']) ? [$filter['plantId']] : [])],
            ));

            return $ids === [] ? null : '{'.implode(',', $ids).'}';
        };
        $item = $filter['itemId'] ?? null;

        // a list-fed widget needs every module its list needs (the list would refuse the reader otherwise)
        $canList = fn (QueryDefinition $d): bool => array_reduce($d->alsoRequires(), fn (bool $ok, string $p) => $ok && $can($p), true);
        $risk = $canList(new DeliveryRiskQuery) ? $this->rows($db, new DeliveryRiskQuery, $filter) : null;
        $wos = $canList(new WoProgressQuery)
            ? $this->rows($db, new WoProgressQuery, array_intersect_key($filter, ['plantId' => 1, 'itemId' => 1]) + ['open' => 'true'])
            : null;
        // Pending QC and cases belong to no customer: a customer filter leaves them at the part (and plant) scope
        $qcPlants = $plantsFor('quality.inspection.view');
        $qc = $qcPlants === null ? null : $this->pendingQc($db, $qcPlants, $item);
        $casePlants = $plantsFor('recon.case.view');
        $cases = $casePlants === null ? null : $this->openCases($db, $casePlants, $item);
        $stockPlants = $plantsFor('inventory.stock.view');
        // D-162 U-5: reports of output without a work order nobody reviewed in time; like QC, they belong to no customer
        $reportPlants = $plantsFor('production.unplanned.view');
        $overdue = $reportPlants === null ? null : $db->selectOne(
            'select count(*) as n, min(r.review_due_date)::text as due, min(r.report_no) as first from unplanned_output_reports r join work_orders w on w.id = r.work_order_id
              where '.UnplannedReportsQuery::OVERDUE.' and r.plant_id = any(?::uuid[]) and (?::uuid is null or w.item_id = ?::uuid)', [$reportPlants, $item, $item]);

        $risk7 = $risk === null ? [] : array_values(array_filter($risk, static fn (array $r) => $r['atRisk'] && $r['dueDate'] <= self::plus($today, 7)));
        $short = $wos === null ? [] : array_values(array_filter($wos, static fn (array $w) => $w['materialShort']));
        $late = $qc === null ? [] : array_values(array_filter($qc, static fn (stdClass $q) => (float) $q->age_hours > self::SLA_HOURS));
        $breach = $cases === null ? 0 : count(array_filter($cases, static fn (stdClass $c) => $c->case_type === 'VARIANCE_BREACH'));

        $kpis = [
            self::kpi('delivery-risk', 'Demand lines at delivery risk · next 7 days', $risk === null, count($risk7), 'lines',
                ['value' => array_sum(array_column($risk7, 'gap')), 'uom' => 'pcs'],
                'Schedule lines due within 7 days whose projected FG supply is below the outstanding quantity.', 'Demand · Inventory · Planning (CT-8)',
                'Projected = FG available + QC released + planned output of released WOs before due − earlier demand. Pending QC is not projected.',
                'Pieces still uncovered (gap). Not a material shortage and not a delivery failure yet.', '/ppic/shortage?view=next7', 'danger'),
            self::kpi('material-short', 'Released WOs short of material', $wos === null, count($short), 'WOs', null,
                'Released or in-progress work orders whose still-needed material exceeds the plant stock left for them in due-date order.',
                'Planning · Materials (CT-10)', 'Compared in the material unit (kg or sheet), never in estimated pieces.',
                'Material must be received or substituted before the WO can finish.', '/ppic/wo-progress?view=materialShort', 'warning'),
            self::kpi('qc-aging', 'Pending QC over 24 h SLA', $qc === null, count($late), 'lots',
                ['value' => array_sum(array_map(static fn (stdClass $q) => (float) $q->qty, $late)), 'uom' => 'pcs'],
                'Output still PENDING_QC more than 24 hours after it was posted.', 'Quality', 'Age from the output lot to now.',
                'Output that exists but is not FG available until QC releases it and FG receipt is posted.', '/quality/pending-qc', 'warning'),
            self::kpi('variance-cases', 'Open material variance cases', $cases === null, $cases === null ? 0 : count($cases), 'cases', null,
                $cases === null ? 'Reconciliation cases not closed.'
                    : "Reconciliation cases not closed: {$breach} from a FINAL tolerance breach, ".(count($cases) - $breach).' on unmeasured or over-reported postings.',
                'Reconciliation', 'Opened per ADR-0005 tolerance on FINAL results, or unmeasured consumption and over-reports.',
                'Unexplained variance under investigation — not confirmed material loss.', '/traceability/reconciliation-cases', 'warning'),
        ];

        $exceptions = [];
        // one row for all of them, dated by the oldest; it keeps its place in the queue below, however many others are older
        if ($overdue !== null && (int) $overdue->n > 0) {
            $exceptions[] = ['id' => 'x-unplanned-overdue', 'type' => 'UNPLANNED_REVIEW_OVERDUE',
                'title' => (int) $overdue->n === 1 ? "{$overdue->first} waits for its review" : "{$overdue->n} reports of output without a work order wait for their review",
                'detail' => 'Production output made without a work order, past its review day', 'part' => null, 'dueDate' => (string) $overdue->due,
                'qty' => null, 'uom' => null, 'href' => '/production/unplanned-output?f.overdue=true'];
        }
        foreach ($risk ?? [] as $r) {
            if ($r['atRisk']) {
                $exceptions[] = ['id' => "x-{$r['id']}", 'type' => 'DELIVERY_AT_RISK', 'title' => "{$r['part']} · {$r['scheduleRef']} ({$r['customer']})",
                    'detail' => 'Gap '.self::fmt($r['gap']).' pcs · '.($r['reasons'] === [] ? 'supply timing' : implode(', ', $r['reasons'])),
                    'part' => $r['part'], 'dueDate' => $r['dueDate'], 'qty' => $r['gap'], 'uom' => 'pcs', 'href' => '/ppic/shortage?view=atRisk'];
            }
        }
        foreach ($short as $w) {
            $exceptions[] = ['id' => "x-{$w['id']}", 'type' => 'MATERIAL_SHORTAGE', 'title' => "{$w['wo']} · {$w['part']} short of material",
                'detail' => 'Still-needed material above the plant stock left for it after earlier work orders (material unit)',
                'part' => $w['part'], 'dueDate' => $w['dueDate'], 'qty' => null, 'uom' => null, 'href' => '/ppic/wo-progress?view=materialShort'];
        }
        foreach ($late as $q) {
            $exceptions[] = ['id' => 'x-qc-'.$q->id, 'type' => 'PENDING_QC_AGING', 'title' => ($q->lot_no ?? 'No lot')." · {$q->part} pending ".((int) $q->age_hours).' h',
                'detail' => self::fmt((float) $q->qty).' pcs waiting for disposition', 'part' => $q->part, 'dueDate' => null,
                'qty' => (float) $q->qty, 'uom' => 'pcs', 'href' => '/quality/pending-qc'];
        }
        foreach ($cases ?? [] as $c) {
            $exceptions[] = ['id' => 'x-case-'.$c->id, 'type' => 'VARIANCE_CASE', 'title' => "{$c->case_no} · {$c->wo_no} ({$c->part})",
                'detail' => ($c->case_type === 'VARIANCE_BREACH' ? 'FINAL tolerance breach' : 'Unmeasured or over-reported posting').' — '.($c->status === 'EXPLAINED' ? 'explained, waiting for the decision' : 'waiting for the explanation'),
                'part' => $c->part, 'dueDate' => null, 'qty' => null, 'uom' => null, 'href' => "/traceability/reconciliation-cases/{$c->id}"];
        }
        $exceptions = self::queue($exceptions);
        foreach ($exceptions as $i => $e) {
            $exceptions[$i]['impactRank'] = $i + 1;
        }

        return response()->json(['data' => [
            'businessDate' => $today,
            'kpis' => $kpis,
            'flow' => $stockPlants === null ? null : $this->flow($db, $stockPlants, $item, $today),
            'exceptions' => $exceptions,
            'dueVsSupply' => $risk === null || $wos === null ? [] : $this->dueVsSupply($db, $risk,
                isset($filter['customerId']) ? $this->rows($db, new DeliveryRiskQuery, array_diff_key($filter, ['customerId' => 1])) : $risk, $today),
        ], 'meta' => [
            'asOf' => Date::now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'timezone' => (string) ($db->selectOne('select t.timezone from tenants t where t.id = (select c.tenant from ctx_api.context() c)')->timezone ?? 'Asia/Jakarta'),
            'freshness' => QueryRunner::LIVE,
        ]]);
    }

    /**
     * The ten exceptions shown, by due date, then type, then quantity. Overdue reviews keep a place however many others are
     * older (D-162 U-5).
     *
     * @param  list<array<string, mixed>>  $exceptions
     * @return list<array<string, mixed>>
     */
    public static function queue(array $exceptions): array
    {
        usort($exceptions, static fn (array $a, array $b) => [$a['dueDate'] ?? '9999-12-31', array_search($a['type'], self::ORDER, true), -($a['qty'] ?? 0)]
            <=> [$b['dueDate'] ?? '9999-12-31', array_search($b['type'], self::ORDER, true), -($b['qty'] ?? 0)]);
        $reviews = array_filter($exceptions, static fn (array $e): bool => $e['type'] === 'UNPLANNED_REVIEW_OVERDUE');
        $kept = $reviews + array_slice(array_diff_key($exceptions, $reviews), 0, 10 - count($reviews), true);
        ksort($kept); // back in the order above

        return array_values($kept);
    }

    /**
     * Every row of a `ct.*` list for the reader, as the list returns it.
     *
     * @param  array<string, string>  $filter
     * @return list<array<string, mixed>>
     */
    private function rows(EoraPostgresConnection $db, QueryDefinition $definition, array $filter): array
    {
        $built = $this->runner->build($db, $definition, ['filter' => $filter]);

        // the full FROM (the shown columns' joins too): the filter predicate only uses aliases it shares with filterFrom()
        return array_values(array_map($definition->row(...), $db->select("select {$built->select} from {$built->from} where {$built->where} order by {$built->orderBy}", $built->bindings)));
    }

    /** @return list<stdClass> Pending QC balances with their age (output lot creation; a balance without a lot: its last change). */
    private function pendingQc(EoraPostgresConnection $db, string $plants, ?string $item): array
    {
        return array_values($db->select(
            "select b.id, lt.lot_no, i.code as part, trim_scale(b.qty)::text as qty,
                    extract(epoch from now() - coalesce(lt.created_at, b.updated_at)) / 3600 as age_hours
               from stock_balances b join items i on i.tenant_id = b.tenant_id and i.id = b.item_id
               left join lots lt on lt.tenant_id = b.tenant_id and lt.id = b.lot_id
              where b.stock_status = 'PENDING_QC' and b.qty > 0 and b.plant_id = any(?::uuid[]) and (?::uuid is null or b.item_id = ?::uuid)
              order by age_hours desc",
            [$plants, $item, $item],
        ));
    }

    /** @return list<stdClass> reconciliation cases still Required or Explained */
    private function openCases(EoraPostgresConnection $db, string $plants, ?string $item): array
    {
        return array_values($db->select(
            "select c.id, c.case_no, c.case_type, c.status, w.wo_no, i.code as part from recon_cases c
               join work_orders w on w.tenant_id = c.tenant_id and w.id = c.work_order_id
               join items i on i.tenant_id = w.tenant_id and i.id = w.item_id
              where c.status <> 'CLOSED' and c.plant_id = any(?::uuid[]) and (?::uuid is null or w.item_id = ?::uuid)
              order by c.case_no",
            [$plants, $item, $item],
        ));
    }

    /**
     * Material flow strip (doc 19 §2): physical material per unit (never summed across kg and sheet), then pieces from
     * Pending QC to shipped this ISO week.
     *
     * @return array<string, mixed>
     */
    private function flow(EoraPostgresConnection $db, string $plants, ?string $item, string $today): array
    {
        $by = $db->select(
            'select l.location_type, b.stock_status, lower(u.code) as uom, trim_scale(sum(b.qty))::text as qty
               from stock_balances b join locations l on l.tenant_id = b.tenant_id and l.id = b.location_id
               join uoms u on u.tenant_id = b.tenant_id and u.id = b.uom_id
              where b.qty > 0 and b.plant_id = any(?::uuid[]) and (?::uuid is null or b.item_id = ?::uuid)
              group by 1, 2, 3',
            [$plants, $item, $item],
        );
        $sum = static function (callable $match) use ($by): array {
            $out = [];
            foreach ($by as $r) {
                if ($match($r)) {
                    $out[(string) $r->uom] = ($out[(string) $r->uom] ?? 0) + (float) $r->qty;
                }
            }
            ksort($out);

            return array_map(static fn (string $uom, float $v) => ['value' => $v, 'uom' => $uom], array_keys($out), array_values($out));
        };
        $pcs = static fn (array $q) => [['value' => array_sum(array_column($q, 'value')), 'uom' => 'pcs']];
        // held FG: active allocations in the FG warehouse and everything in staging (picked for a line)
        $allocated = (float) $db->selectOne(
            "select coalesce(sum(case when l.location_type = 'STAGING' then b.qty
                                      else coalesce((select sum(a.qty) from stock_allocations a where a.tenant_id = b.tenant_id and a.balance_id = b.id and a.status = 'ACTIVE'), 0) end), 0) as q
               from stock_balances b join locations l on l.tenant_id = b.tenant_id and l.id = b.location_id and l.location_type in ('FG_WAREHOUSE', 'STAGING')
              where b.stock_status = 'UNRESTRICTED' and b.qty > 0 and b.plant_id = any(?::uuid[]) and (?::uuid is null or b.item_id = ?::uuid)",
            [$plants, $item, $item],
        )->q;
        $fg = $sum(static fn ($r) => $r->stock_status === 'UNRESTRICTED' && in_array($r->location_type, ['FG_WAREHOUSE', 'STAGING'], true));
        $shipped = (float) $db->selectOne(
            "select coalesce(sum(m.qty_signed), 0) as q from inventory_movements m
               join locations l on l.tenant_id = m.tenant_id and l.id = m.location_id and l.location_type = 'V_CUSTOMER'
              where m.plant_id = any(?::uuid[]) and (?::uuid is null or m.item_id = ?::uuid) and m.created_at >= (date_trunc('week', ?::date)::timestamp at time zone
                                       (select t.timezone from tenants t where t.id = (select c.tenant from ctx_api.context() c)))",
            [$plants, $item, $item, $today],
        )->q;

        return [
            'material' => [
                ['id' => 'rm', 'label' => 'RM unrestricted', 'href' => '/inventory/raw-material',
                    'quantities' => $sum(static fn ($r) => $r->stock_status === 'UNRESTRICTED' && $r->location_type === 'RM_WAREHOUSE')],
                ['id' => 'atprod', 'label' => 'Material at Production', 'href' => '/materials/material-at-production',
                    'quantities' => $sum(static fn ($r) => $r->location_type === 'MAT_AT_PROD')],
            ],
            'output' => [
                ['id' => 'pending', 'label' => 'Pending QC', 'href' => '/quality/pending-qc', 'quantities' => $pcs($sum(static fn ($r) => $r->stock_status === 'PENDING_QC'))],
                ['id' => 'released', 'label' => 'QC released · not received', 'href' => '/warehouse/fg-receipt',
                    'quantities' => $pcs($sum(static fn ($r) => $r->stock_status === 'QC_RELEASED')), 'note' => 'Not FG available until FG receipt'],
                ['id' => 'fg', 'label' => 'FG available', 'href' => '/ppic/fg-availability?view=available',
                    'quantities' => [['value' => max(array_sum(array_column($fg, 'value')) - $allocated, 0), 'uom' => 'pcs']]],
                ['id' => 'shipped', 'label' => 'Shipped · this week', 'href' => '/delivery/shipments', 'quantities' => [['value' => $shipped, 'uom' => 'pcs']]],
            ],
        ];
    }

    /**
     * Per part and plant with a delivery at risk (else the open lines), up to three series: outstanding due per day for the next
     * ten days against the projected supply of that day (Codex on #111): what is held for the lines due that day, plus
     * the company pool (unheld FG, QC released, WOs for stock due by then) left after every customer's earlier unheld
     * demand that its own pool did not cover, plus the shown customers' own pools left after their earlier demand.
     *
     * @param  list<array<string, mixed>>  $risk  the lines shown (the page's filters)
     * @param  list<array<string, mixed>>  $all  every customer's lines of those plants and parts (the competing demand)
     * @return list<array{part: string, points: list<array{date: string, due: float, projected: float}>}>
     */
    private function dueVsSupply(EoraPostgresConnection $db, array $risk, array $all, string $today): array
    {
        $parts = [];
        foreach ($risk as $r) {
            $parts[$r['part']] = ($parts[$r['part']] ?? 0) + ($r['atRisk'] ? 1_000_000 : 0) + $r['outstanding'];
        }
        arsort($parts);
        $out = [];
        // one series per part and plant: a plant's surplus never covers another plant's dues (Codex on #111)
        $series = [];
        foreach (array_keys($parts) as $part) {
            $plantsOfPart = array_values(array_unique(array_map(static fn (array $r) => (string) $r['plantId'],
                array_filter($risk, static fn (array $r) => $r['part'] === $part))));
            foreach ($plantsOfPart as $plantId) {
                $series[] = [$part, $plantId, count($plantsOfPart) > 1];
            }
        }
        foreach (array_slice($series, 0, 3) as [$part, $plantId, $labelPlant]) {
            $shown = array_values(array_filter($risk, static fn (array $r) => $r['part'] === $part && $r['plantId'] === $plantId));
            $lines = array_values(array_filter($all, static fn (array $r) => $r['part'] === $part && $r['plantId'] === $plantId));
            $item = (string) $shown[0]['itemId'];
            $plants = '{'.$plantId.'}';
            // a pool counts when it is company stock or belongs to a customer with a line of this part in that plant
            $mine = [];
            foreach ($lines as $l) {
                $mine[$l['plantId'].'|'.$l['customerId']] = true;
            }
            $eligible = static fn (stdClass $p): bool => $p->owner === null || isset($mine[$p->plant_id.'|'.$p->owner]);
            // pools by owner: company stock (null) serves everyone, a customer's own lots and WOs only that customer
            $company = 0.0;
            $own = [];
            foreach ($db->select(
                "select b.plant_id, lt.owner_customer_id as owner, sum(case when b.stock_status = 'QC_RELEASED' then b.qty else ".CtSql::FREE." end) as qty from stock_balances b
                   join locations l on l.tenant_id = b.tenant_id and l.id = b.location_id
                   left join lots lt on lt.tenant_id = b.tenant_id and lt.id = b.lot_id
                  where b.item_id = ? and b.plant_id = any(?::uuid[]) and b.qty > 0
                    and ((b.stock_status = 'UNRESTRICTED' and l.location_type in ('FG_WAREHOUSE', 'STAGING')) or b.stock_status = 'QC_RELEASED')
                  group by 1, 2",
                [$item, $plants],
            ) as $pool) {
                if ($pool->owner === null) {
                    $company += (float) $pool->qty;
                } elseif ($eligible($pool)) {
                    $own[(string) $pool->owner] = ($own[(string) $pool->owner] ?? 0) + (float) $pool->qty;
                }
            }
            $wos = array_values(array_filter($db->select(
                'select w.plant_id, '.CtSql::supplyOwner().' as owner, w.due_date::text as due, greatest(w.qty - '.CtSql::goodOf('part.id').', 0) as qty
                   from (select ?::uuid as id) part cross join lateral '.CtSql::ordersMaking('part.id').' where w.plant_id = any(?::uuid[]) and w.status in '.CtSql::SUPPLY_WO_STATUSES,
                [$item, $plants],
            ), $eligible));
            $shownCustomers = array_fill_keys(array_map(static fn (array $l) => (string) $l['customerId'], $shown), true);
            $customers = array_unique(array_map(static fn (array $l) => (string) $l['customerId'], $lines));
            $points = [];
            for ($i = 1; $i <= 10; $i++) {
                $date = self::plus($today, $i);
                $due = $held = 0.0;
                foreach ($shown as $l) {
                    $due += $l['dueDate'] === $date ? $l['outstanding'] : 0;
                    // what is allocated or staged for a line due that day is its own supply (the pools exclude it)
                    $held += $l['dueDate'] === $date ? $l['reserved'] : 0;
                }
                // each customer's earlier unheld demand draws on its own pool first, then on the company pool; only the
                // shown customers' own leftovers are supply for the shown dues (Codex on #111)
                $companyPool = $company;
                foreach ($wos as $w) {
                    $companyPool += $w->owner === null && $w->due <= $date ? (float) $w->qty : 0;
                }
                $leftover = 0.0;
                foreach ($customers as $c) {
                    $ownPool = $own[$c] ?? 0.0;
                    foreach ($wos as $w) {
                        $ownPool += $w->owner === $c && $w->due <= $date ? (float) $w->qty : 0;
                    }
                    $need = 0.0;
                    foreach ($lines as $l) {
                        $need += (string) $l['customerId'] === $c && $l['dueDate'] < $date ? max($l['outstanding'] - $l['reserved'], 0) : 0;
                    }
                    $companyPool -= max($need - $ownPool, 0);
                    $leftover += isset($shownCustomers[$c]) ? max($ownPool - $need, 0) : 0;
                }
                $points[] = ['date' => $date, 'due' => $due, 'projected' => $held + max($companyPool, 0) + $leftover];
            }
            $out[] = ['part' => $labelPlant ? $part.' · '.$shown[0]['plant'] : (string) $part, 'points' => $points];
        }

        return $out;
    }

    /**
     * @param  array{value: float|int, uom: string}|null  $secondary
     * @return array<string, mixed>
     */
    private static function kpi(string $id, string $label, bool $locked, int $value, string $uom, ?array $secondary, string $definition, string $source,
        string $basis, string $meaning, string $href, string $tone): array
    {
        return ['id' => $id, 'label' => $label, 'locked' => $locked, 'value' => $locked ? 0 : $value, 'uom' => $uom,
            'secondary' => $locked ? null : $secondary, 'definition' => $definition, 'sourceDomain' => $source, 'basis' => $basis, 'meaning' => $meaning,
            'href' => $href, 'tone' => ! $locked && $value > 0 ? $tone : 'neutral'];
    }

    private static function plus(string $day, int $days): string
    {
        return date('Y-m-d', (int) strtotime("{$day} +{$days} days"));
    }

    private static function fmt(float|int $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 3, '.', ','), '0'), '.');
    }

    private function db(): EoraPostgresConnection
    {
        $db = DB::connection();

        return $db instanceof EoraPostgresConnection ? $db : throw new LogicException('The Control Tower requires the EORA PostgreSQL connection.');
    }
}
