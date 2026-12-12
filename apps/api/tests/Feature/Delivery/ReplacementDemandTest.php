<?php

declare(strict_types=1);

use App\Modules\Planning\Recovery\DailyRecoveryPlanner;
use App\Platform\Database\EoraPostgresConnection;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A10 PR-3 (doc 45 §3.2, §3.4, D-152): what is owed for a customer return is planning demand of its own kind, counted once
 * and never as a schedule line; the findings report. crShipped shipped 100 PCS (line 1); line 2 wants 30 (staged) in four
 * days; 50 PCS of lot B are free in FG-02.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

function rdReturn(object $test, array $f, string $qty, string $key = 'rd-return-0001', array $body = []): string
{
    return crReturn($test, $f, $body + ['lines' => [['lotId' => $f['lots'][0], 'qty' => $qty]]], $key)->assertCreated()->json('data.documentId');
}

/** The daily recovery row of BRK-100 for a target date, read by the planner. @return array<string, mixed> */
function rdRecovery(object $test, array $f, string $target): array
{
    return spa($test)->getJson('/api/v1/planning/daily-recovery?'.http_build_query(['plantId' => $f['plant'], 'targetDate' => $target]))->assertOk()->json('data.0');
}

it('acceptance 3: an obligation is firm demand in the MPS and Daily Recovery, beside its schedule lines and not twice', function () {
    $f = crShipped($this, $this->t);
    // one person does both here: the login limit, not the roles, is what the test would meet
    AccessFixtures::grant($this->t, $f['dlv']['id'], 'PPC');
    signIn($this, $f['dlv'], $this->t);
    $before = rdRecovery($this, $f, rtDayFrom($f['today'], 4));
    $return = rdReturn($this, $f, '5');
    $code = spa($this)->getJson("/api/v1/delivery/customer-returns/{$return}")->json('data');

    $mps = spa($this)->postJson('/api/v1/planning/mps-versions', ['plantId' => $f['plant']])->assertCreated()->json('data');
    $item = collect($mps['items'])->firstWhere('itemId', $f['item']['id']);
    $firm = collect($item['demands'])->where('kind', '!=', 'FORECAST')->map(static fn (array $d) => [$d['kind'], $d['qty'], $d['dueDate']])->sort()->values()->all();
    expect($firm)->toBe([['FIRM', '30', rtDayFrom($f['today'], 4)], ['REPLACEMENT', '5', $f['today']]])
        ->and(collect($item['demands'])->firstWhere('kind', 'REPLACEMENT'))->toMatchArray(['reference' => $code['code'], 'customerCode' => 'OEM-A'])
        ->and((float) array_sum(array_column($item['buckets'], 'firm')))->toBe(35.0)
        // the 50 free PCS cover it: nothing more to make
        ->and($item['plannedOrders'])->toBe([]);

    $target = rtDayFrom($f['today'], 4);
    $row = rdRecovery($this, $f, $target);
    expect((float) $row['requiredQty'])->toBe((float) $before['requiredQty'] + 5)
        ->and(collect($row['demands'])->firstWhere('kind', 'REPLACEMENT'))->toMatchArray(['reference' => $code['code'], 'outstanding' => '5.000000'])
        ->and(rdRecovery($this, $f, $f['today']))->toMatchArray(['requiredQty' => '5', 'netQty' => '0', 'status' => 'COVERED']);

    // allocated, staged and shipped for it: covered by its own goods, then no demand any more
    $free = ($f['line'])($f['lots'][1], 'UNRESTRICTED');
    $allocation = spa($this)->postJson('/api/v1/delivery/allocations', ['replacementObligationId' => $code['obligation']['id'], 'lines' => [['stockLineId' => $free, 'qty' => '5']]],
        ['Idempotency-Key' => 'rd-alloc-0001'])->assertCreated()->json('data.allocationIds.0');
    expect(rdRecovery($this, $f, $f['today']))->toMatchArray(['requiredQty' => '5', 'netQty' => '0'])
        ->and(rdRecovery($this, $f, $f['today'])['allocated']['fg'])->toBe('5');
    spa($this)->postJson('/api/v1/delivery/picks', ['plantId' => $f['plant'], 'lines' => [['allocationId' => $allocation, 'qty' => '5']]], ['Idempotency-Key' => 'rd-pick-0001'])->assertCreated();
    shShip($this, $f, [['replacementObligationId' => $code['obligation']['id'], 'stockLineId' => $f['stgB'], 'qty' => '5']], [], 'rd-ship-0001')->assertCreated();
    expect(rdRecovery($this, $f, $target)['requiredQty'])->toBe($before['requiredQty'])
        ->and(rdRecovery($this, $f, $f['today']))->toMatchArray(['requiredQty' => '0', 'shippedTodayQty' => '5']);
    $mps = spa($this)->postJson("/api/v1/planning/mps-versions/{$mps['id']}/actions/recalculate", [], ['If-Match' => '"'.$mps['version'].'"'])->assertOk()->json('data');
    expect(collect($mps['items'])->flatMap(fn (array $i) => $i['demands'])->pluck('kind')->all())->not->toContain('REPLACEMENT');
})->group('integration', 'delivery', 'planning');

it('a work order made for a replacement names its customer, never the obligation as a schedule line', function () {
    $f = crShipped($this, $this->t);
    rdReturn($this, $f, '5');
    mpsAs($this, $this->t, $f['ppc']);
    $plan = spa($this)->putJson('/api/v1/planning/daily-recovery', ['plantId' => $f['plant'], 'targetDate' => $f['today'], 'customerId' => $f['customer'], 'itemId' => $f['item']['id'],
        'planId' => null, 'minimumQty' => 0, 'batchQty' => 10, 'bufferQty' => 100, 'shift1Qty' => 60, 'shift2Qty' => 0, 'shift3Qty' => 0, 'reason' => 'Replace rusty goods'],
        ['If-Match' => '"0"'])->assertOk()->json('data');
    $wo = spa($this)->postJson("/api/v1/planning/daily-recovery/{$plan['planId']}/actions/create-work-order", [], ['If-Match' => '"'.$plan['version'].'"'])->assertCreated()->json('data.workOrderId');
    AccessFixtures::run($this->t, function (EoraPostgresConnection $db) use ($wo, $f) {
        $row = $db->selectOne('select schedule_line_id, production_customer_id from work_orders where id = ?', [$wo]);
        expect($row->schedule_line_id)->toBeNull()->and((string) $row->production_customer_id)->toBe($f['customer']);
    });
    // Generate SPK pegs its work orders with the same rule
    $line = (object) ['id' => 'line', 'outstanding' => '10'];
    $owed = (object) ['id' => 'owed', 'kind' => 'REPLACEMENT', 'outstanding' => '5'];
    $done = (object) ['id' => 'done', 'kind' => 'REPLACEMENT', 'outstanding' => '0'];
    expect(DailyRecoveryPlanner::scheduleLine([3 => $line, 4 => $done]))->toBe('line')->and(DailyRecoveryPlanner::scheduleLine([$owed]))->toBeNull()
        ->and(DailyRecoveryPlanner::scheduleLine([$line, $owed]))->toBeNull()->and(DailyRecoveryPlanner::scheduleLine([]))->toBeNull();
})->group('integration', 'delivery', 'planning');

it('MRP plans what stock cannot replace, and its work order is pegged to no delivery', function () {
    $f = crShipped($this, $this->t);
    rdReturn($this, $f, '85'); // 50 free + 30 staged for line 2: the MPS is 35 short
    mpsAs($this, $this->t, $f['ppc']);
    [$mps] = mrpApprovedMps($this, $this->t, $f);
    $run = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data');
    $orders = mrpItem($run, $f['item']['code'])['orders'];
    expect((float) array_sum(array_column($orders, 'qty')))->toBe(35.0);
    $owed = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => array_map(static fn ($r) => (string) $r->id, $db->select(
        "select distinct o.id from mrp_orders o join mps_pegs p on p.planned_order_id = o.mps_planned_order_id join mps_demands d on d.id = p.mps_demand_id
          where o.mrp_run_id = ? and d.kind = 'REPLACEMENT'", [$run['id']])));
    expect($owed)->toHaveCount(1);
    spa($this)->postJson("/api/v1/planning/mrp-runs/{$run['id']}/actions/release", ['orderIds' => $owed])->assertOk();
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne('select schedule_line_id from work_orders where mrp_order_id = ?', [$owed[0]])->schedule_line_id))->toBeNull();
})->group('integration', 'delivery', 'planning');

it('Generate SPK makes the work order a replacement needs, pegged to no delivery', function () {
    $f = crShipped($this, $this->t);
    rdReturn($this, $f, '85'); // needed today; 50 PCS are free
    mpsAs($this, $this->t, $f['ppc']);
    $gen = spa($this)->postJson('/api/v1/production/spk/generate', ['plantId' => $f['plant'], 'productionDate' => $f['today']])->assertOk()->json('data');
    expect($gen['workOrders'])->toHaveCount(1, json_encode($gen) ?: '')
        ->and($gen['workOrders'][0])->toMatchArray(['customerCode' => 'OEM-A', 'qty' => '35']);
    $wo = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne('select schedule_line_id, production_customer_id from work_orders where id = ?', [$gen['workOrders'][0]['id']]));
    expect($wo->schedule_line_id)->toBeNull()->and((string) $wo->production_customer_id)->toBe($f['customer']);
})->group('integration', 'delivery', 'production');

it('customer findings: per customer, part, month and reason with what is replaced, owed and waived; a reversed return is none', function () {
    $f = crShipped($this, $this->t);
    rdReturn($this, $f, '5');
    rdReturn($this, $f, '3', 'rd-return-0002');
    $waived = rdReturn($this, $f, '2', 'rd-return-0003', ['reasonCode' => 'DENT']);
    $wrong = rdReturn($this, $f, '7', 'rd-return-0004', ['reasonCode' => 'DENT']);
    $o = spa($this)->getJson("/api/v1/delivery/customer-returns/{$waived}")->json('data.obligation');
    $o = spa($this)->postJson("/api/v1/delivery/replacement-obligations/{$o['id']}/actions/request-cancel", ['reason' => 'Credit note instead'], ['If-Match' => '"'.$o['version'].'"'])->assertOk()->json('data');
    rtSwitch($this, $this->t, 'INV');
    $undo = spa($this)->postJson('/api/v1/inventory/reversals', ['documentId' => $wrong, 'reason' => 'Entered twice'], ['Idempotency-Key' => 'rd-rev-0001'])->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    spa($this)->postJson("/api/v1/delivery/replacement-obligations/{$o['id']}/actions/approve-cancel", [], ['If-Match' => '"'.$o['version'].'"'])->assertOk();
    spa($this)->postJson("/api/v1/inventory/reversals/{$undo}/approve", [], ['Idempotency-Key' => 'rd-rev-0002'])->assertCreated();

    $read = fn (string $query = '') => collect(spa($this)->getJson("/api/v1/query/delivery.customer_findings?sort=itemCode{$query}")->assertOk()->json('data'))->keyBy('reasonCode');
    $rows = $read();
    $month = substr($f['today'], 0, 7).'-01';
    expect($rows)->toHaveCount(2)
        ->and($rows['RUST'])->toMatchArray(['month' => $month, 'customerCode' => 'OEM-A', 'returns' => 2, 'returnedQty' => '8', 'replacedQty' => '0', 'owedQty' => '8', 'waivedQty' => '0', 'replacement' => 'OPEN'])
        ->and($rows['DENT'])->toMatchArray(['returns' => 1, 'returnedQty' => '2', 'owedQty' => '0', 'waivedQty' => '2', 'replacement' => 'DONE'])
        ->and($read('&filter[replacement]=OPEN')->keys()->all())->toBe(['RUST'])
        ->and($read("&filter[month]={$month}"))->toHaveCount(2)->and($read('&filter[month]=2020-01-01'))->toHaveCount(0)
        ->and($read("&filter[id]={$rows['DENT']['id']}")->keys()->all())->toBe(['DENT']);
    rtSwitch($this, $this->t, 'OPR');
    spa($this)->getJson('/api/v1/query/delivery.customer_findings')->assertForbidden();
})->group('integration', 'delivery');
