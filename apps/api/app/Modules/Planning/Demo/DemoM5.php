<?php

declare(strict_types=1);

namespace App\Modules\Planning\Demo;

use App\Modules\Delivery\Http\DeliveryController;
use App\Modules\Demand\Http\ForecastController;
use App\Modules\Demand\Http\SalesOrderController;
use App\Modules\Inventory\Http\MaterialFlowController;
use App\Modules\Inventory\Http\ReceiptController;
use App\Modules\Planning\Http\BomController;
use App\Modules\Planning\Http\ConversionProfileController;
use App\Modules\Planning\Http\MpsController;
use App\Modules\Planning\Http\MrpController;
use App\Modules\Planning\Http\RoutingController;
use App\Modules\Planning\Http\WorkOrderController;
use App\Modules\Production\Http\ProductionController;
use App\Modules\Quality\Http\QualityController;
use App\Modules\Traceability\Http\ReconCaseController;
use App\Modules\Warehouse\Http\FgReceiptController;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Demo\DemoSpec;
use App\Platform\Demo\RunsAsDemoRoles;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Security\SecurityHasher;
use App\Platform\Tenancy\TenantTransaction;
use Closure;
use DateTimeImmutable;
use RuntimeException;
use stdClass;

/**
 * The M5 vertical slice for a demo tenant (doc 34 §1 step 11, doc 21 R1): after `eora:demo:master` and `eora:demo:stock`,
 * two scenarios run through the real endpoints, each step as the demo account of its role.
 *
 * A — plan to ship (BRK-A100): an active forecast of OEM-A and a firm order in the same week (dlv), an MPS prepared by the
 * planner and approved by csa, an MRP run whose planned work order is released to a WO (ppc asks, csa releases); coil and
 * nuts issued (mat), one run posted and closed (prl), QC releases part of it (qci), FG receipt (fgw), allocation and pick,
 * and a partial shipment (dlv).
 *
 * B — the sheet 25 pcs case (doc 14 #3, D-145): a conversion profile of PLT-C300 from SHEET-SPCC-16 at 10 pieces a sheet
 * (sup prepares, qcs validates), a work order of 800, 80 sheets issued and 1 counted back, 760 good and 5 NG posted;
 * 79 sheets × 10 = 790 → GYV 25. At the WO close the FINAL breach opens a reconciliation case, the production leader
 * explains it, and inventory control closes it (two people).
 *
 * Safe to repeat: documents are found again by their note or their fixed idempotency keys, and a step already done is
 * skipped; a run cut off half-way finishes when run again.
 */
final class DemoM5
{
    use RunsAsDemoRoles;

    public const string NOTE = 'Demo M5 order';

    public const string SHEET_NOTE = 'Demo M5 sheet 25 pcs';

    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly SecurityHasher $hasher,
    ) {}

    /**
     * @param  Closure(string): void  $progress  one line per step
     * @return array{so: string, wo: string, shipment: string, sheetWo: string, case: string}
     */
    public function run(DemoSpec $spec, Closure $progress): array
    {
        $tenant = $this->demoTenant($spec);
        $m = $this->system($tenant, function (EoraPostgresConnection $db): array {
            $one = static fn (string $sql, array $args = []) => $db->selectOne($sql, $args)?->id;
            $ids = [
                'plant' => $one("select id from plants where code = 'P1'"),
                'item' => $one("select id from items where code = 'BRK-A100'"),
                'plate' => $one("select id from items where code = 'PLT-C300'"),
                'coil' => $one("select id from items where code = 'COIL-SPCC-12'"),
                'sheet' => $one("select id from items where code = 'SHEET-SPCC-16'"),
                'nut' => $one("select id from items where code = 'NUT-M8'"),
                'customer' => $one("select id from customers where code = 'OEM-A'"),
                'part' => $one("select ci.id from customer_items ci join customers c on c.id = ci.customer_id where c.code = 'OEM-A' and ci.customer_part_no = 'A-77101-BK'"),
                'rack' => $one("select l.id from locations l join plants p on p.id = l.plant_id where p.code = 'P1' and l.code = 'RM-A01'"),
            ];
            if (in_array(null, $ids, true)) {
                throw new RuntimeException('The sample master data is missing. Run eora:demo:master and eora:demo:stock first.');
            }

            return array_map('strval', $ids);
        });
        $who = fn (string $role) => $this->member($tenant, $spec->email($role));
        [$ppc, $csa, $mat, $prl, $qci, $qcs, $fgw, $dlv, $inv] = array_map($who, ['ppc', 'csa', 'mat', 'prl', 'qci', 'qcs', 'fgw', 'dlv', 'inv']);
        $sup = null;
        foreach (['sup', 'uat'] as $keeper) {
            try {
                $sup = $who($keeper);
                break;
            } catch (RuntimeException) {
            }
        }
        $sup ?? throw new RuntimeException('No demo Supervisor account. Add one with eora:demo:uat-account, then run again.');
        $today = (string) $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            'select (now() at time zone t.timezone)::date::text as d from tenants t where t.id = ?', [$tenant])->d);
        $day = static fn (int $days) => (new DateTimeImmutable($today))->modify("+{$days} days")->format('Y-m-d');

        $this->approveMaster($tenant, $spec, 'BRK-A100', $sup, $today, $progress);
        // the plate's BOM names its sheet profile before approval, so the WO freezes that version at release (BR-PLN-01):
        // the theoretical output then never depends on whether the production day has begun yet
        $this->sheetProfile($tenant, $m, $today, ['sup' => $sup, 'qcs' => $who('qcs')], $progress);
        $this->approveMaster($tenant, $spec, 'PLT-C300', $sup, $today, $progress);

        $a = $this->planToShip($tenant, $m, $day, compact('ppc', 'csa', 'mat', 'prl', 'qci', 'fgw', 'dlv'), $progress);
        $b = $this->sheetCase($tenant, $m, $today, $day, compact('ppc', 'csa', 'mat', 'prl', 'qci', 'qcs', 'inv', 'sup'), $progress);

        return $a + $b;
    }

    /**
     * Scenario A.
     *
     * @param  array<string, string>  $m
     * @param  Closure(int): string  $day
     * @param  array<string, string>  $u
     * @param  Closure(string): void  $progress
     * @return array{so: string, wo: string, shipment: string}
     */
    private function planToShip(string $tenant, array $m, Closure $day, array $u, Closure $progress): array
    {
        // the week two weeks out: forecast 600, a firm order of 300 on its Wednesday (the firm order consumes the forecast)
        $week = (new DateTimeImmutable($day(14)))->modify('monday this week')->format('Y-m-d');
        $due = (new DateTimeImmutable($week))->modify('+2 days')->format('Y-m-d');
        // a forecast of this scenario (its note): 600 of A-77101-BK in that week, nothing else (Codex on #112)
        $forecast = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select f.id, f.status, f.version from forecast_versions f where f.note = ? and f.customer_id = ? and f.plant_id = ? and f.status in ('DRAFT', 'ACTIVE')
              order by f.status = 'ACTIVE' desc, f.created_at desc limit 1", [self::NOTE, $m['customer'], $m['plant']]));
        // a rerun on a later day keeps the week the scenario was made for
        $made = $forecast === null ? null : $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            'select min(week_start)::text as week from forecast_lines where forecast_version_id = ?', [(string) $forecast->id]))?->week;
        if ($made !== null) {
            $week = $made;
            $due = (new DateTimeImmutable($week))->modify('+2 days')->format('Y-m-d');
            // the order of that week can no longer be entered once its day has passed (Codex on #112)
            $confirmed = $this->byNote($tenant, "select id from sales_order_headers where note = ? and status <> 'DRAFT' limit 1", self::NOTE) !== null;
            if (! $confirmed && $due < $day(0)) {
                throw new RuntimeException("The demo scenario was started for the week of {$week} and its order date has passed. Use a fresh demo tenant.");
            }
        }
        $forecast ??= (object) ($this->call($tenant, $u['dlv'], ForecastController::class, 'store',
            ['plantId' => $m['plant'], 'customerId' => $m['customer'], 'note' => self::NOTE]) + ['status' => 'DRAFT']);
        if ($forecast->status === 'DRAFT') {
            $forecast = (object) $this->call($tenant, $u['dlv'], ForecastController::class, 'putLines', ['lines' => [
                ['customerItemId' => $m['part'], 'weekStart' => $week, 'qty' => '600'],
            ]], [(string) $forecast->id], ['If-Match' => '"'.$forecast->version.'"']);
            $this->call($tenant, $u['dlv'], ForecastController::class, 'activate', [], [(string) $forecast->id], ['If-Match' => '"'.$forecast->version.'"']);
        }
        $lines = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->select(
            'select customer_item_id, week_start::text as week, trim_scale(qty)::text as qty from forecast_lines where forecast_version_id = ?', [(string) $forecast->id]));
        if (count($lines) !== 1 || (string) $lines[0]->customer_item_id !== $m['part'] || $lines[0]->week !== $week || $lines[0]->qty !== '600') {
            throw new RuntimeException("The demo forecast is not 600 of A-77101-BK in the week of {$week} (it was changed). Use a fresh demo tenant.");
        }
        $progress("Forecast OEM-A A-77101-BK  600 PCS in week of {$week}, active");

        $so = $this->byNote($tenant, 'select id, so_no, status, version from sales_order_headers where note = ? order by created_at limit 1', self::NOTE);
        if ($so === null) {
            $so = (object) $this->call($tenant, $u['dlv'], SalesOrderController::class, 'store', ['plantId' => $m['plant'], 'customerId' => $m['customer'], 'note' => self::NOTE]);
            $so->status = 'DRAFT';
        }
        if ($so->status === 'DRAFT') {
            $filled = $this->call($tenant, $u['dlv'], SalesOrderController::class, 'putLines', ['lines' => [[
                'customerItemId' => $m['part'], 'customerPoNo' => 'PO-DEMO-M5', 'customerPoLine' => '10', 'schedules' => [['requirementDate' => $due, 'qty' => '300']],
            ]]], [(string) $so->id], ['If-Match' => '"'.$so->version.'"']);
            $this->call($tenant, $u['dlv'], SalesOrderController::class, 'confirm', [], [(string) $so->id], ['If-Match' => '"'.$filled['version'].'"']);
        }
        $line = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            'select s.id, h.so_no from delivery_schedule_lines s join sales_order_lines ol on ol.id = s.so_line_id
               join sales_order_headers h on h.id = ol.sales_order_id where h.id = ? order by ol.line_no, s.schedule_no limit 1', [(string) $so->id]));
        $progress("{$line->so_no}  OEM-A 300 PCS due {$due}, confirmed (consumes 300 of the forecast)");

        // the planned work order of this scenario: a WO from an MRP run of plant P1 marked with the demo note when it was
        // released to a Draft (Codex on #112); else MPS (ppc prepares, csa approves) → MRP → release
        $wo = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select id, wo_no, status, version from work_orders
              where note = ? and plant_id = ? and item_id = ? and mrp_order_id is not null and status <> 'CANCELLED' order by created_at desc limit 1",
            [self::NOTE, $m['plant'], $m['item']]));
        // a run stopped between the release and its marker: the untagged Draft released from the plant's latest MPS,
        // approved after this scenario's order, is this scenario's (Codex on #112) — marked now, so the plan is not run again against its own supply
        $wo ??= $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select w.id, w.wo_no, w.status, w.version from work_orders w
               join mrp_orders o on o.id = w.mrp_order_id join mrp_runs r on r.id = o.mrp_run_id
              where w.plant_id = ? and w.item_id = ? and w.status = 'DRAFT' and w.note is null
                and r.mps_version_id = (select v.id from mps_versions v where v.plant_id = ? order by v.created_at desc limit 1)
                and (select v.approved_at from mps_versions v where v.id = r.mps_version_id) >= (select h.confirmed_at from sales_order_headers h where h.id = ?)
              order by w.created_at desc limit 1", [$m['plant'], $m['item'], $m['plant'], (string) $so->id]));
        if ($wo !== null && $wo->status === 'DRAFT') {
            $wo = (object) ($this->call($tenant, $u['ppc'], WorkOrderController::class, 'updateDraft', ['note' => self::NOTE], [(string) $wo->id],
                ['If-Match' => '"'.$wo->version.'"']) + ['status' => 'DRAFT']);
        }
        if ($wo === null) {
            // a run stopped half-way resumes its plan (Codex on #112): the plant's MPS approved after this scenario's order
            // and its latest MRP run are used again; an MPS still open is brought up to date; otherwise a new one is prepared
            $mps = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
                "select v.id, v.mps_no as code, v.status, v.version,
                        v.approved_at >= (select h.confirmed_at from sales_order_headers h where h.id = ?) as includes_scenario
                   from mps_versions v where v.plant_id = ? and v.status in ('DRAFT', 'SUBMITTED', 'APPROVED') order by v.created_at desc limit 1",
                [(string) $so->id, $m['plant']]));
            // an approved plan is resumed only when it was approved after this scenario's order, so its snapshot holds it
            if ($mps === null || ($mps->status === 'APPROVED' && ! $mps->includes_scenario)) {
                $mps = (object) ($this->call($tenant, $u['ppc'], MpsController::class, 'store', ['plantId' => $m['plant']]) + ['status' => 'DRAFT']);
            }
            // an open plan made before this scenario's demand is stale (Codex on #112): a submitted one goes back to Draft,
            // and a Draft is calculated again on today's inputs before it is submitted
            if ($mps->status === 'SUBMITTED') {
                try {
                    $mps = (object) $this->call($tenant, $u['csa'], MpsController::class, 'approve', [], [(string) $mps->id], ['If-Match' => '"'.$mps->version.'"']);
                } catch (DomainProblem) {
                    $mps = (object) ($this->call($tenant, $u['csa'], MpsController::class, 'returnToDraft', ['reason' => 'Demo M5: demand changed since it was calculated'],
                        [(string) $mps->id], ['If-Match' => '"'.$mps->version.'"']) + ['status' => 'DRAFT']);
                }
            }
            if ($mps->status === 'DRAFT') {
                $mps = (object) $this->call($tenant, $u['ppc'], MpsController::class, 'recalculate', [], [(string) $mps->id], ['If-Match' => '"'.$mps->version.'"']);
                $mps = (object) $this->call($tenant, $u['ppc'], MpsController::class, 'submit', [], [(string) $mps->id], ['If-Match' => '"'.$mps->version.'"']);
                $mps = (object) $this->call($tenant, $u['csa'], MpsController::class, 'approve', [], [(string) $mps->id], ['If-Match' => '"'.$mps->version.'"']);
            }
            $progress("{$mps->code}  MPS prepared by ppc, approved by csa");
            $run = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
                'select id, run_no as code from mrp_runs where mps_version_id = ? order by created_at desc limit 1', [(string) $mps->id]));
            $run = $run === null ? $this->call($tenant, $u['ppc'], MrpController::class, 'store', ['mpsVersionId' => (string) $mps->id])
                : ['id' => (string) $run->id, 'code' => (string) $run->code];
            $order = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
                "select o.id from mrp_orders o join mrp_items i on i.id = o.mrp_item_id
                  where o.mrp_run_id = ? and i.item_id = ? and o.kind = 'MAKE' order by o.due_date limit 1", [(string) $run['id'], $m['item']]));
            $order ?? throw new RuntimeException("MRP run {$run['code']} plans no BRK-A100 work order (stock already covers the demand). Use a fresh demo tenant.");
            $order = ['id' => (string) $order->id];
            $this->call($tenant, $u['ppc'], MrpController::class, 'release', ['orderIds' => [(string) $order['id']]], [(string) $run['id']]);
            $progress("{$run['code']}  MRP run; planned WO of BRK-A100 released to a WO Draft");
            $wo = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
                'select id, wo_no, status, version from work_orders where mrp_order_id = ?', [(string) $order['id']]));
            // marked as this scenario's, so a later run finds this one and no other WO of the part
            $wo = (object) ($this->call($tenant, $u['ppc'], WorkOrderController::class, 'updateDraft', ['note' => self::NOTE], [(string) $wo->id],
                ['If-Match' => '"'.$wo->version.'"']) + ['status' => 'DRAFT']);
        }
        $woId = (string) $wo->id;
        if ($wo->status === 'DRAFT') {
            $wo = (object) ($this->call($tenant, $u['ppc'], WorkOrderController::class, 'submit', [], [$woId], ['If-Match' => '"'.$wo->version.'"']) + ['status' => 'SUBMITTED']);
        }
        if ($wo->status === 'SUBMITTED') {
            $this->call($tenant, $u['csa'], WorkOrderController::class, 'release', [], [$woId], ['If-Match' => '"'.$wo->version.'"']);
        }
        $flow = $this->flow($tenant, $woId, $m['rack'], $m['coil'], $m['nut']);
        $progress("{$flow->wo_no}  BRK-A100 from the plan, released");
        if ($flow->coil_lot === null || (float) $flow->coil_qty < 110 || (float) ($flow->nut_qty ?? 0) < 620) {
            throw new RuntimeException('RM-A01 needs 110 KG of released coil COIL-SPCC-12 (one lot) and 620 NUT-M8 to issue. Run eora:demo:stock first.');
        }

        $this->call($tenant, $u['mat'], MaterialFlowController::class, 'issue', ['workOrderId' => $woId, 'workCenterId' => (string) $flow->wc, 'lines' => [
            ['itemId' => $m['coil'], 'lotId' => (string) $flow->coil_lot, 'fromLocationId' => $m['rack'], 'qty' => '110'],
            ['itemId' => $m['nut'], 'lotId' => $flow->nut_lot, 'fromLocationId' => $m['rack'], 'qty' => '620'],
        ]], [], ['Idempotency-Key' => 'demo-m5-issue']);
        $progress('Coil 110 KG and nuts 620 PCS issued');

        $run = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            'select id, status, version from production_runs where work_order_id = ? order by opened_at limit 1', [$woId]));
        $run ??= (object) ($this->call($tenant, $u['prl'], ProductionController::class, 'open', ['workOrderId' => $woId, 'workCenterId' => (string) $flow->wc]) + ['status' => 'OPEN']);
        $posted = $this->call($tenant, $u['prl'], ProductionController::class, 'post', [
            'runId' => (string) $run->id,
            'consumptions' => [
                ['itemId' => $m['coil'], 'lotId' => (string) $flow->coil_lot, 'method' => 'WEIGHED_REMAINING', 'qty' => '10', 'evidence' => 'Scale S-01'],
                ['itemId' => $m['nut'], 'lotId' => $flow->nut_lot, 'method' => 'COUNTED_REMAINING', 'qty' => '16', 'evidence' => 'Counted by hand'],
            ],
            'goodQty' => '302', 'ngReworkQty' => '0', 'ngRejectQty' => '0', 'noScrap' => true,
        ], [], ['Idempotency-Key' => 'demo-m5-production']);
        if ($run->status === 'OPEN') {
            $current = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne('select version from production_runs where id = ?', [(string) $run->id]));
            $this->call($tenant, $u['prl'], ProductionController::class, 'close', [], [(string) $run->id], ['If-Match' => '"'.$current->version.'"']);
        }
        $progress("{$posted['docNo']}  302 good, lot {$posted['lotNo']}; run closed");
        // with several processes (A22) each next one works on those pieces, and the last makes the part
        $later = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->select(
            'select s.id, s.stage_no, s.work_center_id as wc, p.output_item_id as input from work_order_stages s join work_order_stages p on p.work_order_id = s.work_order_id and p.stage_no = s.stage_no - 1
              where s.work_order_id = ? and s.stage_no > 1 order by s.stage_no', [$woId]));
        foreach ($later as $next) {
            $run = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne('select id, status from production_runs where stage_id = ? order by opened_at limit 1', [(string) $next->id]));
            $run ??= (object) ($this->call($tenant, $u['prl'], ProductionController::class, 'open', ['workOrderId' => $woId, 'workCenterId' => (string) $next->wc]) + ['status' => 'OPEN']);
            $posted = $this->call($tenant, $u['prl'], ProductionController::class, 'post', [
                'runId' => (string) $run->id,
                'consumptions' => [['itemId' => (string) $next->input, 'lotId' => (string) $posted['lotId'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted by hand']],
                'goodQty' => '302', 'ngReworkQty' => '0', 'ngRejectQty' => '0', 'noScrap' => true,
            ], [], ['Idempotency-Key' => "demo-m5-production-{$next->stage_no}"]);
            if ($run->status === 'OPEN') {
                $current = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne('select version from production_runs where id = ?', [(string) $run->id]));
                $this->call($tenant, $u['prl'], ProductionController::class, 'close', [], [(string) $run->id], ['If-Match' => '"'.$current->version.'"']);
            }
            $progress("{$posted['docNo']}  302 good at the next process, lot {$posted['lotNo']}; run closed");
        }
        $lot = (string) $posted['lotId'];

        // QC releases 300 now (2 stay Pending QC: never FG available, never projected)
        $pending = $this->lotBalance($tenant, $lot, 'QC_AREA', 'PENDING_QC');
        if ($pending !== null && $this->lotBalance($tenant, $lot, 'QC_AREA', 'QC_RELEASED') === null && $this->lotBalance($tenant, $lot, 'FG_WAREHOUSE', 'UNRESTRICTED') === null) {
            $qc = $this->call($tenant, $u['qci'], QualityController::class, 'dispose', ['stockLineId' => $pending, 'lines' => [['outcome' => 'RELEASE', 'qty' => '300']]],
                [], ['Idempotency-Key' => 'demo-m5-qc']);
            $progress("{$qc['docNo']}  300 released, 2 still Pending QC");
        }
        $released = $this->lotBalance($tenant, $lot, 'QC_AREA', 'QC_RELEASED');
        if ($released !== null) {
            $fg = $this->call($tenant, $u['fgw'], FgReceiptController::class, 'store', ['plantId' => $m['plant'], 'lines' => [['stockLineId' => $released, 'qty' => '300']], 'note' => self::NOTE],
                [], ['Idempotency-Key' => 'demo-m5-fg']);
            $progress("{$fg['docNo']}  300 PCS received into FG");
        }
        $staged = $this->lotBalance($tenant, $lot, 'STAGING', 'UNRESTRICTED');
        if ($staged === null) {
            $fgLine = $this->lotBalance($tenant, $lot, 'FG_WAREHOUSE', 'UNRESTRICTED') ?? throw new RuntimeException('No FG of the demo lot to allocate.');
            $allocated = $this->call($tenant, $u['dlv'], DeliveryController::class, 'allocate', ['scheduleLineId' => (string) $line->id, 'lines' => [['stockLineId' => $fgLine, 'qty' => '300']]],
                [], ['Idempotency-Key' => 'demo-m5-allocate']);
            $pick = $this->call($tenant, $u['fgw'], DeliveryController::class, 'pick', ['plantId' => $m['plant'], 'lines' => [['allocationId' => $allocated['allocationIds'][0], 'qty' => '300']]],
                [], ['Idempotency-Key' => 'demo-m5-pick']);
            $progress("{$pick['docNo']}  300 PCS picked to staging");
            $staged = $this->lotBalance($tenant, $lot, 'STAGING', 'UNRESTRICTED');
        }
        $shipment = $this->call($tenant, $u['dlv'], DeliveryController::class, 'ship', [
            'plantId' => $m['plant'], 'customerId' => $m['customer'], 'vehicleNo' => 'B 5150 KM', 'driverName' => 'Sari', 'note' => self::NOTE,
            'lines' => [['scheduleLineId' => (string) $line->id, 'stockLineId' => $staged, 'qty' => '200']],
        ], [], ['Idempotency-Key' => 'demo-m5-ship']);
        $progress("{$shipment['docNo']}  200 PCS shipped to OEM-A; 100 staged, 300 of the forecast still net demand");

        return ['so' => (string) $line->so_no, 'wo' => (string) $flow->wo_no, 'shipment' => (string) $shipment['docNo']];
    }

    /**
     * Scenario B: the sheet 25 pcs case.
     *
     * @param  array<string, string>  $m
     * @param  Closure(int): string  $day
     * @param  array<string, string>  $u
     * @param  Closure(string): void  $progress
     * @return array{sheetWo: string, case: string}
     */
    private function sheetCase(string $tenant, array $m, string $today, Closure $day, array $u, Closure $progress): array
    {
        // the sheets of the opening stock pass incoming inspection (qci)
        $blocked = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select b.lot_id, trim_scale(b.qty)::text as qty from stock_balances b where b.item_id = ? and b.location_id = ? and b.stock_status = 'BLOCKED' and b.qty > 0
              order by b.qty desc limit 1", [$m['sheet'], $m['rack']]));
        if ($blocked !== null) {
            $this->call($tenant, $u['qci'], ReceiptController::class, 'release', [
                'plantId' => $m['plant'], 'itemId' => $m['sheet'], 'lotId' => (string) $blocked->lot_id,
                'lines' => [['locationId' => $m['rack'], 'qty' => (string) $blocked->qty]], 'note' => 'Demo M5: incoming inspection passed',
            ], [], ['Idempotency-Key' => 'demo-m5-sheet-release']);
            $progress("SHEET-SPCC-16  {$blocked->qty} sheets released by incoming inspection");
        }

        $wo = $this->byNote($tenant, 'select id, wo_no, status, version from work_orders where note = ? order by created_at limit 1', self::SHEET_NOTE);
        if ($wo === null) {
            $wo = (object) ($this->call($tenant, $u['ppc'], WorkOrderController::class, 'store', [
                'plantId' => $m['plant'], 'itemId' => $m['plate'], 'qty' => '800', 'dueDate' => $day(5), 'reasonCode' => 'URGENT_ORDER', 'note' => self::SHEET_NOTE,
            ]) + ['status' => 'DRAFT']);
        }
        $woId = (string) $wo->id;
        if ($wo->status === 'DRAFT') {
            $wo = (object) ($this->call($tenant, $u['ppc'], WorkOrderController::class, 'submit', [], [$woId], ['If-Match' => '"'.$wo->version.'"']) + ['status' => 'SUBMITTED']);
        }
        if ($wo->status === 'SUBMITTED') {
            $this->call($tenant, $u['csa'], WorkOrderController::class, 'release', [], [$woId], ['If-Match' => '"'.$wo->version.'"']);
        }
        $flow = $this->flow($tenant, $woId, $m['rack'], $m['sheet'], $m['sheet']);
        $progress("{$flow->wo_no}  PLT-C300 800 PCS, released");

        if ($this->woStatus($tenant, $woId) !== 'CLOSED') {
            if ($flow->coil_lot === null || (float) $flow->coil_qty < 80) {
                throw new RuntimeException('RM-A01 needs 80 released sheets of SHEET-SPCC-16 (one lot). Run eora:demo:stock first.');
            }
            $this->call($tenant, $u['mat'], MaterialFlowController::class, 'issue', ['workOrderId' => $woId, 'workCenterId' => (string) $flow->wc, 'lines' => [
                ['itemId' => $m['sheet'], 'lotId' => (string) $flow->coil_lot, 'fromLocationId' => $m['rack'], 'qty' => '80'],
            ]], [], ['Idempotency-Key' => 'demo-m5-sheet-issue']);
            // one sheet counted back and returned: 79 stay for the run
            $return = $this->call($tenant, $u['prl'], MaterialFlowController::class, 'requestReturn', [
                'workOrderId' => $woId, 'workCenterId' => (string) $flow->wc, 'itemId' => $m['sheet'], 'lotId' => (string) $flow->coil_lot, 'qty' => '1', 'note' => 'One sheet not needed',
            ], [], ['Idempotency-Key' => 'demo-m5-sheet-return']);
            if (($return['status'] ?? null) !== 'RECEIVED') {
                $this->call($tenant, $u['mat'], MaterialFlowController::class, 'receive', ['toLocationId' => $m['rack'], 'qty' => '1'],
                    [(string) $return['documentId']], ['Idempotency-Key' => 'demo-m5-sheet-return-receive']);
            }
            $progress('80 sheets issued, 1 counted back and returned: 79 for the run');

            $run = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
                'select id, status, version from production_runs where work_order_id = ? order by opened_at limit 1', [$woId]));
            $run ??= (object) ($this->call($tenant, $u['prl'], ProductionController::class, 'open', ['workOrderId' => $woId, 'workCenterId' => (string) $flow->wc]) + ['status' => 'OPEN']);
            $posted = $this->call($tenant, $u['prl'], ProductionController::class, 'post', [
                'runId' => (string) $run->id,
                'consumptions' => [['itemId' => $m['sheet'], 'lotId' => (string) $flow->coil_lot, 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => '79 sheets used, none left']],
                'goodQty' => '760', 'ngReworkQty' => '5', 'ngRejectQty' => '0', 'noScrap' => true,
                // a semi-finished plate without inspection goes back to the rack as material for the next step
                'semiFinishedLocationId' => $m['rack'],
            ], [], ['Idempotency-Key' => 'demo-m5-sheet-production']);
            if ($run->status === 'OPEN') {
                $current = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne('select version from production_runs where id = ?', [(string) $run->id]));
                $this->call($tenant, $u['prl'], ProductionController::class, 'close', [], [(string) $run->id], ['If-Match' => '"'.$current->version.'"']);
            }
            $progress("{$posted['docNo']}  760 good + 5 NG from 79 sheets (T = 790); run closed");
            // anything Pending QC keeps the result provisional: quality decides it first
            $pending = $this->lotBalance($tenant, (string) $posted['lotId'], 'QC_AREA', 'PENDING_QC');
            if ($pending !== null) {
                $this->call($tenant, $u['qci'], QualityController::class, 'dispose', ['stockLineId' => $pending, 'lines' => [['outcome' => 'RELEASE', 'qty' => '760']]],
                    [], ['Idempotency-Key' => 'demo-m5-sheet-qc']);
                $progress('760 plates released by QC');
            }
            $current = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne('select version from work_orders where id = ?', [$woId]));
            $this->call($tenant, $u['ppc'], WorkOrderController::class, 'close', [], [$woId], ['If-Match' => '"'.$current->version.'"']);
            $progress("{$flow->wo_no}  closed: reconciled at close");
        }

        // the FINAL breach opened a case: the production leader explains it, inventory control closes it
        $case = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select id, case_no, status, version from recon_cases where work_order_id = ? and case_type = 'VARIANCE_BREACH' order by created_at desc limit 1", [$woId]))
            ?? throw new RuntimeException("{$flow->wo_no} has no variance case: check the tenant tolerance (Master Data → Reconciliation Settings) is the strict default.");
        if ($case->status === 'REQUIRED') {
            $case = (object) $this->call($tenant, $u['prl'], ReconCaseController::class, 'explain', [
                'resolutionType' => 'PROCESS_LOSS_EXPLAINED', 'explanation' => '25 plates with edge cracks from the first sheets, scrapped at the press',
                'evidence' => 'Count sheet 7: 25 pcs; photo log P-12',
            ], [(string) $case->id], ['If-Match' => '"'.$case->version.'"']);
            $progress("{$case->code}  explained by the production leader");
        }
        if ($case->status === 'EXPLAINED') {
            $case = (object) $this->call($tenant, $u['inv'], ReconCaseController::class, 'approve', [], [(string) $case->id], ['If-Match' => '"'.$case->version.'"']);
            $progress("{$case->code}  closed by inventory control (a second person)");
        }

        return ['sheetWo' => (string) $flow->wo_no, 'case' => (string) ($case->code ?? $case->case_no)];
    }

    /**
     * The sheet profile of PLT-C300 (10 plates a sheet; sup prepares, qcs validates), linked to the line of the plate's
     * BOM while that BOM is still a Draft.
     *
     * @param  array<string, string>  $m
     * @param  array<string, string>  $u
     * @param  Closure(string): void  $progress
     */
    private function sheetProfile(string $tenant, array $m, string $today, array $u, Closure $progress): void
    {
        // 10 plates a sheet, validated by quality (sup prepares, qcs validates)
        $profile = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select v.id, v.profile_id, v.status, v.version from conversion_profile_versions v join conversion_profiles p on p.id = v.profile_id
              where p.item_id = ? and p.input_item_id = ? and v.status in ('DRAFT', 'SUBMITTED', 'VALIDATED') order by v.status = 'VALIDATED' desc, v.version_no desc limit 1",
            [$m['plate'], $m['sheet']]));
        if ($profile === null) {
            $profile = (object) $this->call($tenant, $u['sup'], ConversionProfileController::class, 'storeVersion',
                ['itemId' => $m['plate'], 'inputItemId' => $m['sheet'], 'effectiveFrom' => $today]);
            $profile->status = 'DRAFT';
        }
        $profileId = (string) ($profile->profile_id ?? $profile->profileId);
        if ($profile->status === 'DRAFT') {
            $this->call($tenant, $u['sup'], ConversionProfileController::class, 'updateVersion', ['inputs' => [
                'thickness_mm' => ['value' => '1.6', 'unit' => 'mm'], 'width_mm' => ['value' => '1219', 'unit' => 'mm'], 'length_mm' => ['value' => '2438', 'unit' => 'mm'],
                'density_g_cm3' => ['value' => '7.85', 'unit' => 'g/cm3'], 'blanks_per_sheet' => ['value' => '10', 'unit' => 'blank/sheet'],
                'parts_per_blank' => ['value' => '1', 'unit' => 'pc/blank'], 'setup_sheets' => ['value' => '0', 'unit' => 'sheet'],
            ]], [(string) $profile->id], ['If-Match' => '"'.$profile->version.'"']);
            $this->act($tenant, $u['sup'], ConversionProfileController::class, 'submit', (string) $profile->id);
            $profile->status = 'SUBMITTED';
        }
        // a profile made before (or changed) with other values would change the 79 × 10 = 790 scenario (Codex on #112)
        $inputs = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select inputs->'blanks_per_sheet'->>'value' as blanks, inputs->'parts_per_blank'->>'value' as parts, inputs->'setup_sheets'->>'value' as setup,
                    inputs->'thickness_mm'->>'value' as t, inputs->'width_mm'->>'value' as w, inputs->'length_mm'->>'value' as l, inputs->'density_g_cm3'->>'value' as d
               from conversion_profile_versions where id = ?", [(string) $profile->id]));
        // counts drive T (GYV), geometry drives the sheet mass (UMV): both must be the scenario's (Codex on #112)
        $expected = ['blanks' => 10.0, 'parts' => 1.0, 'setup' => 0.0, 't' => 1.6, 'w' => 1219.0, 'l' => 2438.0, 'd' => 7.85];
        foreach ($expected as $key => $value) {
            if ($inputs === null || abs((float) ($inputs->{$key} ?? ($key === 'setup' ? 0 : -1)) - $value) > 1e-9) {
                throw new RuntimeException('The PLT-C300 sheet profile is not the scenario one (10 plates a sheet, no setup sheets, sheet 1.6 × 1219 × 2438 mm at 7.85 g/cm3); it was changed. Use a fresh demo tenant.');
            }
        }
        if ($profile->status === 'SUBMITTED') {
            $this->act($tenant, $u['qcs'], ConversionProfileController::class, 'validate', (string) $profile->id);
            $progress('Conversion profile PLT-C300 ← SHEET-SPCC-16, 10 plates a sheet, validated');
        }

        // an approved BOM made before the scenario keeps its own sheet rate: the WO would need other than the 80 sheets
        // issued (Codex on #112)
        $approved = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select trim_scale(l.gross_qty_per)::text as gross, l.conversion_profile_id from bom_versions v join bom_lines l on l.bom_version_id = v.id
              where v.item_id = ? and v.status = 'APPROVED' and l.component_item_id = ? order by v.version_no desc limit 1", [$m['plate'], $m['sheet']]));
        if ($approved !== null && ($approved->gross !== '0.1' || (string) $approved->conversion_profile_id !== $profileId)) {
            throw new RuntimeException('The approved BOM of PLT-C300 is not 0.1 sheet a plate with the scenario profile (approved before this demo). Use a fresh demo tenant.');
        }
        // a Draft (or a submitted, withdrawn first) BOM of the plate gets the profile on its sheet line
        $bom = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select v.id, v.status, v.version from bom_versions v where v.item_id = ? and v.status in ('DRAFT', 'SUBMITTED')
                and not exists (select 1 from bom_versions a where a.item_id = v.item_id and a.status = 'APPROVED')
              order by v.version_no desc limit 1", [$m['plate']]));
        if ($bom !== null) {
            if ($bom->status === 'SUBMITTED') {
                $this->act($tenant, $u['sup'], BomController::class, 'withdraw', (string) $bom->id);
            }
            $lines = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->select(
                'select line_no, component_item_id, trim_scale(gross_qty_per)::text as gross, uom_id, trim_scale(scrap_allowance)::text as scrap, line_purpose, conversion_profile_id
                   from bom_lines where bom_version_id = ? order by line_no', [(string) $bom->id]));
            if (array_filter($lines, static fn (stdClass $l) => $l->component_item_id === $m['sheet'] && ($l->conversion_profile_id === null || $l->gross !== '0.1')) !== []) {
                $version = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne('select version from bom_versions where id = ?', [(string) $bom->id]))->version;
                $this->call($tenant, $u['sup'], BomController::class, 'putLines', ['lines' => array_map(static fn (stdClass $l) => array_filter([
                    // 10 plates a sheet: 0.1 sheet a plate, the rate the profile states (Codex on #112)
                    'lineNo' => (int) $l->line_no, 'componentItemId' => (string) $l->component_item_id,
                    'grossQtyPer' => $l->component_item_id === $m['sheet'] ? '0.1' : (string) $l->gross, 'uomId' => (string) $l->uom_id,
                    'scrapAllowance' => $l->scrap, 'linePurpose' => $l->line_purpose,
                    'conversionProfileId' => $l->component_item_id === $m['sheet'] ? $profileId : $l->conversion_profile_id,
                ], static fn ($v) => $v !== null), $lines)], [(string) $bom->id], ['If-Match' => '"'.$version.'"']);
                $progress('BOM of PLT-C300 names the sheet profile');
            }
        }
    }

    /** The approved BOM and primary routing of $code: the Supervisor asks (D-128), someone who did not edit it decides (D-060). */
    private function approveMaster(string $tenant, DemoSpec $spec, string $code, string $sup, string $today, Closure $progress): void
    {
        foreach ([[BomController::class, 'bom_version'], [RoutingController::class, 'routing_version']] as [$controller, $table]) {
            $what = $controller === BomController::class ? 'BOM' : 'Primary routing';
            $version = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne($controller === BomController::class
                ? "select v.id, v.status, v.version, v.effective_from::text as effective_from from bom_versions v join items i on i.id = v.item_id
                    where i.code = ? and v.status in ('DRAFT', 'SUBMITTED', 'APPROVED') order by v.status = 'APPROVED' desc, v.version_no desc limit 1"
                : "select v.id, v.status, v.version, v.effective_from::text as effective_from from routing_versions v join routings r on r.id = v.routing_id join items i on i.id = r.item_id
                    where i.code = ? and r.routing_kind = 'PRIMARY' and v.status in ('DRAFT', 'SUBMITTED', 'APPROVED') order by v.status = 'APPROVED' desc, v.version_no desc limit 1",
                [$code]));
            if ($version === null) {
                throw new RuntimeException("{$code} has no {$what} version. Run eora:demo:master first.");
            }
            if ($version->status === 'APPROVED') {
                continue;
            }
            $writes = $version->effective_from < $today || $version->status === 'DRAFT';
            $approver = $this->approver($tenant, $spec, $table, (string) $version->id, $writes ? $sup : null)
                ?? throw new RuntimeException("{$what} of {$code} has no approver who neither prepared nor edits it (csa@ or uat@, distinct from the Supervisor).");
            if ($version->effective_from < $today) {
                if ($version->status === 'SUBMITTED') {
                    $this->act($tenant, $sup, $controller, 'withdraw', (string) $version->id);
                    $version->status = 'DRAFT';
                }
                $row = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne("select version from {$table}s where id = ?", [$version->id]));
                $this->call($tenant, $sup, $controller, 'updateVersion', ['effectiveFrom' => $today], [(string) $version->id], ['If-Match' => '"'.$row->version.'"']);
            }
            if ($version->status === 'DRAFT') {
                $this->act($tenant, $sup, $controller, 'submit', (string) $version->id);
            }
            $this->act($tenant, $approver, $controller, 'approve', (string) $version->id);
            $progress("{$what} of {$code} approved");
        }
    }

    /** The first of csa@ and uat@ who may approve, neither prepared nor edited the version and is not $writer (SoD, D-060). */
    private function approver(string $tenant, DemoSpec $spec, string $table, string $version, ?string $writer = null): ?string
    {
        $row = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select u.id from users u join memberships m on m.user_id = u.id and m.status = 'ACTIVE'
              where u.email_display in (?, ?)
                and u.id is distinct from (select v.prepared_by from {$table}s v where v.id = ?)
                and not exists (select 1 from {$table}_contributors c where c.{$table}_id = ? and c.actor = u.id)
                and u.id is distinct from ?::uuid
              order by u.email_display = ? desc limit 1",
            [$spec->email('csa'), $spec->email('uat'), $version, $version, $writer, $spec->email('csa')]));

        return $row === null ? null : (string) $row->id;
    }

    /** The WO's first work center and the largest UNRESTRICTED lots of two materials at the rack. */
    private function flow(string $tenant, string $wo, string $rack, string $first, string $second): stdClass
    {
        return $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select w.wo_no, (select o.work_center_id from routing_operations o where o.routing_version_id = w.routing_version_id order by o.op_seq limit 1) as wc,
                    c.lot_id as coil_lot, c.qty as coil_qty, n.lot_id as nut_lot, n.qty as nut_qty
               from work_orders w
               left join lateral (select b.lot_id, b.qty from stock_balances b where b.location_id = ? and b.item_id = ? and b.stock_status = 'UNRESTRICTED' and b.lot_id is not null
                                   order by b.qty desc limit 1) c on true
               left join lateral (select b.lot_id, b.qty from stock_balances b where b.location_id = ? and b.item_id = ? and b.stock_status = 'UNRESTRICTED'
                                   order by b.qty desc limit 1) n on true
              where w.id = ?", [$rack, $first, $rack, $second, $wo]));
    }

    private function woStatus(string $tenant, string $wo): string
    {
        return (string) $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne('select status from work_orders where id = ?', [$wo])->status);
    }

    private function byNote(string $tenant, string $sql, string $note): ?stdClass
    {
        return $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne($sql, [$note]));
    }
}
