<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Security\SecurityHasher;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * M5 step 10 (D-146, doc 19): the live Control Tower lists and the overview read the ledger at request time.
 * mpsFixture: 180 PCS of BRK-100 in the FG warehouse (two lots), a firm line of 100 three days ahead, an active forecast
 * of 150 in that week and 300 two weeks later, one in-progress WO of 100 that already posted 180 good.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

function ctList(object $test, string $resource, string $query = ''): array
{
    return spa($test)->getJson("/api/v1/query/{$resource}".($query === '' ? '' : "?{$query}"))->assertOk()->json();
}

it('nets weekly demand, projects delivery risk per due date with supply classes, lists FG availability and WO progress (doc 14 #64: projected supply never shown as stock)', function () {
    $f = mpsFixture($this, $this->t);
    $weekly = ctList($this, 'ct.weekly_demand');
    expect($weekly['meta']['freshness'])->toBe(['source' => 'live', 'lagSeconds' => 0, 'stale' => false, 'thresholdSeconds' => 600])
        ->and(array_map(fn ($r) => [$r['bucketStart'], $r['firmRequired'], $r['firmOutstanding'], $r['forecast'], $r['netForecast'], $r['outstandingDemand'], $r['matchStatus']], $weekly['data']))
        ->toBe([[$f['weekA'], 100, 100, 150, 50, 150, 'MATCHED'], [$f['weekB'], 0, 0, 300, 300, 300, 'FORECAST_ONLY']]);
    expect(ctList($this, 'ct.weekly_demand', 'filter[matchStatus]=FORECAST_ONLY')['meta']['total'])->toBe(1);

    // one line covered by the FG on hand
    $risk = ctList($this, 'ct.delivery_risk')['data'];
    expect($risk)->toHaveCount(1)
        ->and([$risk[0]['outstanding'], $risk[0]['fgAvailable'], $risk[0]['earlierDemand'], $risk[0]['projected'], $risk[0]['gap'], $risk[0]['atRisk']])
        ->toBe([100, 180, 0, 180, 0, false]);

    // a second order of 500 two days later: the first line comes first, so 80 projected and 420 uncovered
    mpsAs($this, $this->t, $f['dlv']);
    $so = spa($this)->postJson('/api/v1/demand/sales-orders', ['plantId' => $f['plant'], 'customerId' => $f['customer']])->assertCreated()->json('data');
    $so = spa($this)->json('PUT', "/api/v1/demand/sales-orders/{$so['id']}/lines", ['lines' => [[
        'customerItemId' => $f['part'], 'customerPoNo' => 'PO-2', 'customerPoLine' => '10',
        'schedules' => [['requirementDate' => rtDayFrom($f['today'], 5), 'qty' => '500']],
    ]]], ['If-Match' => '"'.$so['version'].'"'])->assertOk()->json('data');
    spa($this)->json('POST', "/api/v1/demand/sales-orders/{$so['id']}/actions/confirm", [], ['If-Match' => '"'.$so['version'].'"'])->assertOk();
    mpsAs($this, $this->t, $f['ppc']);
    $risk = ctList($this, 'ct.delivery_risk', 'filter[atRisk]=true')['data'];
    expect($risk)->toHaveCount(1)
        ->and([$risk[0]['dueDate'], $risk[0]['outstanding'], $risk[0]['earlierDemand'], $risk[0]['projected'], $risk[0]['gap'], $risk[0]['pendingQc']])
        ->toBe([rtDayFrom($f['today'], 5), 500, 100, 80, 420, 0])
        ->and($risk[0]['reasons'])->not->toContain('NO_WO')->not->toContain('QC_BACKLOG');
    expect(ctList($this, 'ct.delivery_risk', 'filter[dueDate]='.rtDayFrom($f['today'], 4).'..')['meta']['total'])->toBe(1)
        ->and(ctList($this, 'ct.delivery_risk', 'filter[dueDate]=..'.rtDayFrom($f['today'], 4))['meta']['total'])->toBe(1);
    spa($this)->getJson('/api/v1/query/ct.delivery_risk?filter[dueDate]=tomorrow')->assertStatus(422);

    // CT-7: one row per lot and location; the part has demand at risk
    $fg = ctList($this, 'ct.fg_availability')['data'];
    expect(array_map(fn ($r) => [$r['location'], $r['onHand'], $r['allocated'], $r['available'], $r['atRiskDemand']], $fg))
        ->toBe([['FG-01', 90, 0, 90, true], ['FG-02', 90, 0, 90, true]]);
    // the part's rework of both runs, shown apart (doc 54 W-9)
    expect(array_column($fg, 'inRepair'))->toBe([10, 10]);

    // CT-10: good output is counted, it is not FG
    $wo = ctList($this, 'ct.wo_progress', 'filter[open]=true')['data'];
    expect($wo)->toHaveCount(1)->and([$wo[0]['status'], $wo[0]['plannedQty'], $wo[0]['good'], $wo[0]['consumptionMeasured']])->toBe(['IN_PROGRESS', 100, 180, true]);

    // the overview counts the same rows; its exception queue starts with the line at risk
    $o = spa($this)->getJson('/api/v1/planning/control-tower/overview')->assertOk()->json();
    $kpi = collect($o['data']['kpis'])->keyBy('id');
    expect([$kpi['delivery-risk']['value'], $kpi['delivery-risk']['secondary'], $kpi['delivery-risk']['locked']])->toBe([1, ['value' => 420, 'uom' => 'pcs'], false])
        ->and($o['data']['exceptions'][0]['type'])->toBe('DELIVERY_AT_RISK')
        ->and($o['data']['exceptions'][0]['impactRank'])->toBe(1)
        ->and(collect($o['data']['flow']['output'])->firstWhere('id', 'fg')['quantities'])->toBe([['value' => 180, 'uom' => 'pcs']])
        ->and($o['data']['dueVsSupply'][0]['part'])->toBe('BRK-100')
        ->and($o['meta']['freshness']['source'])->toBe('live');
})->group('integration', 'planning');

it('flags material shortage in due-date order and locks a widget whose module the reader cannot see', function () {
    $s = woFixture($this, $this->t);
    $release = function (int $days, ?string $customer = null) use ($s) {
        $wo = woCreate($this, $s, ['dueDate' => rtDayFrom($s['today'], $days), 'productionCustomerId' => $customer])->assertCreated()->json('data');
        $sent = woAct($this, $wo['id'], 'submit', $wo['version'])->assertOk()->json('data');
        rtSwitch($this, $this->t, 'CSA');
        woAct($this, $wo['id'], 'release', $sent['version'])->assertOk();
        rtSwitch($this, $this->t, 'PPC');

        return $wo['id'];
    };
    $first = $release(5);
    $second = $release(7);
    // 70 KG of coil in the RM warehouse: the earlier WO takes its 50, the later one is 20 short; nuts are plenty
    $f = AccessFixtures::run($this->t, function (EoraPostgresConnection $db) use ($s) {
        $wh = $db->selectOne('select id from warehouses where plant_id = ? order by code limit 1', [$s['plant']])?->id
            ?? $db->selectOne("insert into warehouses (tenant_id, plant_id, code, name, warehouse_type) values (?, ?, 'RM', 'Raw material', 'RAW_MATERIAL') returning id", [$this->t['tenant'], $s['plant']])->id;

        return [
            'plant' => $s['plant'],
            'rm1' => (string) $db->selectOne("insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type) values (?, ?, ?, 'RM-CT', 'RM rack', 'RM_WAREHOUSE') returning id",
                [$this->t['tenant'], $s['plant'], $wh])->id,
            'supplier' => (string) $db->selectOne("insert into suppliers (tenant_id, code, name) values (?, 'SUP-CT', 'Steel supplier') returning id", [$this->t['tenant']])->id,
        ];
    });
    rtSwitch($this, $this->t, 'MAT');
    rcReceive($this, $f + ['coil' => $s['coil']['id']], ['qty' => '70'], 'ct-receipt-coil')->assertCreated();
    rcReceive($this, $f + ['coil' => $s['nut']['id']], ['qty' => '1000', 'supplierLotNo' => null], 'ct-receipt-nut')->assertCreated();
    rtSwitch($this, $this->t, 'PPC');
    $wo = collect(ctList($this, 'ct.wo_progress')['data'])->keyBy('id');
    expect([$wo[$first]['materialShort'], $wo[$second]['materialShort']])->toBe([false, true])
        ->and(ctList($this, 'ct.wo_progress', 'filter[short]=true')['meta']['total'])->toBe(1);

    // a WO made for OEM-W, due first, draws on OEM-W's own 50 KG of coil and leaves the company pool to the others
    // (customer material serves only its customer, Codex on #111); this test signs in more users than the invitation limit
    RateLimiter::clear(md5('invitation-accept'.'invite:ip:'.app(SecurityHasher::class)->hash('127.0.0.1')));
    rtSwitch($this, $this->t, 'MAT');
    rcReceive($this, $f + ['coil' => $s['coil']['id']], ['qty' => '50', 'ownerCustomerId' => $s['customer'], 'supplierLotNo' => 'OEM-COIL'], 'ct-receipt-coil-oem')->assertCreated();
    rtSwitch($this, $this->t, 'PPC');
    $third = $release(3, $s['customer']);
    $wo = collect(ctList($this, 'ct.wo_progress')['data'])->keyBy('id');
    expect([$wo[$third]['materialShort'], $wo[$first]['materialShort'], $wo[$second]['materialShort']])->toBe([false, false, true]);
    $o = spa($this)->getJson('/api/v1/planning/control-tower/overview')->assertOk()->json('data');
    expect(collect($o['kpis'])->firstWhere('id', 'material-short')['value'])->toBe(1)
        ->and(collect($o['exceptions'])->firstWhere('type', 'MATERIAL_SHORTAGE')['dueDate'])->toBe(rtDayFrom($s['today'], 7));

    // quality inspectors read the Control Tower but not sales orders: the delivery-risk card is locked, never zero
    rtSwitch($this, $this->t, 'QCI');
    $o = spa($this)->getJson('/api/v1/planning/control-tower/overview')->assertOk()->json('data');
    expect(collect($o['kpis'])->firstWhere('id', 'delivery-risk'))->toMatchArray(['locked' => true, 'secondary' => null, 'tone' => 'neutral']);
    // and the list behind that card follows the same policy
    spa($this)->getJson('/api/v1/query/ct.delivery_risk')->assertForbidden();
})->group('integration', 'planning');

it('projects only the supply a customer may receive: a work order made for another customer never covers the line (Codex on #111)', function () {
    $f = mpsFixture($this, $this->t);
    mpsAs($this, $this->t, $f['dlv']);
    $so = spa($this)->postJson('/api/v1/demand/sales-orders', ['plantId' => $f['plant'], 'customerId' => $f['customer']])->assertCreated()->json('data');
    $so = spa($this)->json('PUT', "/api/v1/demand/sales-orders/{$so['id']}/lines", ['lines' => [[
        'customerItemId' => $f['part'], 'customerPoNo' => 'PO-3', 'customerPoLine' => '10',
        'schedules' => [['requirementDate' => rtDayFrom($f['today'], 5), 'qty' => '500']],
    ]]], ['If-Match' => '"'.$so['version'].'"'])->assertOk()->json('data');
    spa($this)->json('POST', "/api/v1/demand/sales-orders/{$so['id']}/actions/confirm", [], ['If-Match' => '"'.$so['version'].'"'])->assertOk();
    mpsAs($this, $this->t, $f['ppc']);
    $other = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "insert into customers (tenant_id, code, name) values (?, 'OEM-B', 'Customer OEM-B') returning id", [$this->t['tenant']])->id);
    $release = function (?string $customer) use ($f) {
        $wo = woCreate($this, $f, ['qty' => '300', 'dueDate' => rtDayFrom($f['today'], 4), 'productionCustomerId' => $customer])->assertCreated()->json('data');
        $sent = woAct($this, $wo['id'], 'submit', $wo['version'])->assertOk()->json('data');
        rtSwitch($this, $this->t, 'CSA');
        woAct($this, $wo['id'], 'release', $sent['version'])->assertOk();
        rtSwitch($this, $this->t, 'PPC');
    };
    $line = fn () => collect(ctList($this, 'ct.delivery_risk', 'filter[atRisk]=true')['data'])->firstWhere('outstanding', 500);

    // 300 made for OEM-B: not OEM-A's supply
    $release($other);
    expect([$line()['plannedOutput'], $line()['gap']])->toBe([0, 420]);
    // 300 made for stock: shared by every customer of the part
    $release(null);
    expect([$line()['plannedOutput'], $line()['gap']])->toBe([300, 120]);
})->group('integration', 'planning');

it('keeps FG allocated to a line for that line: an earlier line never counts it, the held line stays covered (Codex on #111)', function () {
    $f = mpsFixture($this, $this->t);
    mpsAs($this, $this->t, $f['dlv']);
    $balance = fn (string $loc) => (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        'select b.id from stock_balances b join locations l on l.id = b.location_id where b.item_id = ? and l.code = ?', [$f['item']['id'], $loc])->id);
    // the 100 due in three days holds 100 of the 180 pieces
    dlAllocate($this, $f, [['stockLineId' => $balance('FG-01'), 'qty' => '90'], ['stockLineId' => $balance('FG-02'), 'qty' => '10']])->assertCreated();
    // a new order of 150 due tomorrow sees only the 80 nobody holds
    $so = spa($this)->postJson('/api/v1/demand/sales-orders', ['plantId' => $f['plant'], 'customerId' => $f['customer']])->assertCreated()->json('data');
    $so = spa($this)->json('PUT', "/api/v1/demand/sales-orders/{$so['id']}/lines", ['lines' => [[
        'customerItemId' => $f['part'], 'customerPoNo' => 'PO-4', 'customerPoLine' => '10',
        'schedules' => [['requirementDate' => rtDayFrom($f['today'], 1), 'qty' => '150']],
    ]]], ['If-Match' => '"'.$so['version'].'"'])->assertOk()->json('data');
    spa($this)->json('POST', "/api/v1/demand/sales-orders/{$so['id']}/actions/confirm", [], ['If-Match' => '"'.$so['version'].'"'])->assertOk();
    mpsAs($this, $this->t, $f['ppc']);
    $risk = collect(ctList($this, 'ct.delivery_risk')['data'])->keyBy('outstanding');
    expect([$risk[150]['fgAvailable'], $risk[150]['reserved'], $risk[150]['projected'], $risk[150]['gap']])->toBe([80, 0, 80, 70])
        ->and([$risk[100]['fgAvailable'], $risk[100]['reserved'], $risk[100]['earlierDemand'], $risk[100]['projected'], $risk[100]['gap']])->toBe([180, 100, 80, 100, 0]); // the earlier 150 takes the 80 unheld pieces, never the 100 held
})->group('integration', 'planning');
