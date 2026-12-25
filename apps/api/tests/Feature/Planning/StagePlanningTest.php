<?php

declare(strict_types=1);

use App\Modules\Planning\Routing\StageLeftovers;
use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Symfony\Component\Process\Process;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A22 PR-2 (doc 58 §4.2, §4.4, D-173, D-174): the release plans each process, leftovers first and in whole sheets, and MRP
 * nets the same way.
 */

const SP_TWO = [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']];

it('plans 800 blanks for a work order of 1000 when 200 are in a rack, and uses them', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '200']);
    expect(psPlan($t, $f['wo']['id']))->toBe([['200', '0'], ['200', '0']]);
    $lot = psLeftover($this, $t, $f, '200', '100');
    $next = psOrder($this, $t, $f);
    expect(psPlan($t, $next['id']))->toBe([['800', '0'], ['1000', '200']])->and(psNeeds($t, $next['id']))->toBe(['DMO001-BLANK' => '200', 'COIL-9' => '400'])
        ->and(array_map(fn (array $s) => [$s['no'], $s['plannedQty'], $s['fromStockQty'], $s['outputItemCode']], $next['stages']))->toBe([[1, '800', '0', 'DMO001-BLANK'], [2, '1000', '200', null]]);
    // they are spoken for: the one after that plans its blanks in full
    $third = psOrder($this, $t, $f);
    expect(psPlan($t, $third['id']))->toBe([['1000', '0'], ['1000', '0']]);
    // issued to the second one they are at its line, no longer in the rack: still nothing left for others
    rtSwitch($this, $t, 'MAT');
    psIssue($this, $f, [['itemId' => psStages($t, $next['id'])[0]['output_item_id'], 'lotId' => $lot, 'qty' => '200']], 'sp-issue-left', 'wc', $next['id'])->assertCreated();
    expect(psPlan($t, psOrder($this, $t, $f)['id']))->toBe([['1000', '0'], ['1000', '0']]);
})->group('integration', 'planning');

it('asks for no coil when the leftover is enough, and the work order can still be made and closed', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '200']);
    $lot = psLeftover($this, $t, $f, '200', '100');
    $wo = psOrder($this, $t, $f, ['qty' => '150']);
    expect(psPlan($t, $wo['id']))->toBe([['0', '0'], ['150', '150']])->and(psNeeds($t, $wo['id']))->toBe(['DMO001-BLANK' => '150', 'COIL-9' => '0']);
    rtSwitch($this, $t, 'MAT');
    $blank = psStages($t, $wo['id'])[0]['output_item_id'];
    psIssue($this, $f, [['itemId' => $blank, 'lotId' => $lot, 'qty' => '150']], 'sp-issue-150', 'wc', $wo['id'])->assertCreated();
    psClear();
    rtSwitch($this, $t, 'PRL');
    $run = psRun($this, $t, $f, 2, $wo['id'])->assertCreated()->json('data.id');
    psPost($this, $run, [$blank => [$lot, '0']], ['goodQty' => '150'], 'sp-bend-150')->assertCreated();
    psCloseRun($this, $run);
    rtSwitch($this, $t, 'PPC');
    $now = spa($this)->getJson("/api/v1/planning/work-orders/{$wo['id']}")->json('data');
    woAct($this, $wo['id'], 'close', $now['version'])->assertOk()->assertJsonPath('data.status', 'CLOSED');
})->group('integration', 'planning');

it('plans whole sheets: 62 for 800 pieces, 806 blanks, and 6 are known to be left (4.4)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '800'], '0.076923');
    expect($f['wo']['qty'])->toBe('800')->and(psPlan($t, $f['wo']['id']))->toBe([['806', '0'], ['800', '0']])->and(psNeeds($t, $f['wo']['id']))->toBe(['COIL-9' => '62']);
})->group('integration', 'planning');

it('makes the work order itself for whole sheets when its only process uses them (D-174)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK']], null, ['qty' => '800'], '0.076923');
    expect($f['wo']['qty'])->toBe('806')->and(psPlan($t, $f['wo']['id']))->toBe([])->and(psNeeds($t, $f['wo']['id']))->toBe(['COIL-9' => '62']);
    // the planner sees it when the quantity is changed, before anybody releases it
    rtSwitch($this, $t, 'PPC');
    $wo = spa($this)->postJson('/api/v1/planning/work-orders', ['plantId' => $f['plant'], 'itemId' => $f['item']['id'], 'qty' => '13', 'dueDate' => rtDayFrom($f['today'], 5), 'reasonCode' => 'NO_MPS_YET'])
        ->assertCreated()->assertJsonPath('data.qty', '13')->json('data');
    patchWith($this, "/api/v1/planning/work-orders/{$wo['id']}", ['qty' => '14'], $wo['version'])->assertOk()->assertJsonPath('data.qty', '26');
})->group('integration', 'planning');

it('leaves every quantity as it was while the switch is off', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK']], null, ['qty' => '806'], '0.076923');
    config(['eora.process_stages' => false]);
    $wo = psOrder($this, $t, $f, ['qty' => '800']);
    expect($wo['qty'])->toBe('800')->and(psNeeds($t, $wo['id']))->toBe(['COIL-9' => '61.5384']);
})->group('integration', 'planning');

it('keeps a customer\'s leftover for that customer', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    [$x, $y] = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(fn (string $c) => (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, ?, 'Sample customer') returning id", [$t['tenant'], $c])->id, ['OEM-X', 'OEM-Y']));
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '200', 'productionCustomerId' => $x]);
    psLeftover($this, $t, ['lot' => psReceive($this, $f, $f['coil']['id'], '100', 'sp-owned-coil', $x)] + $f, '200', '100');
    expect(psPlan($t, psOrder($this, $t, $f, ['productionCustomerId' => $y])['id']))->toBe([['1000', '0'], ['1000', '0']])
        ->and(psPlan($t, psOrder($this, $t, $f)['id']))->toBe([['1000', '0'], ['1000', '0']])
        ->and(psPlan($t, psOrder($this, $t, $f, ['productionCustomerId' => $x])['id']))->toBe([['800', '0'], ['1000', '200']]);
})->group('integration', 'planning');

it('uses company blanks for a customer only when company material may serve it', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    [$buys, $supplies] = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(fn (string $c) => (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, ?, 'Sample customer') returning id", [$t['tenant'], $c])->id, ['OEM-X', 'OEM-Y']));
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '200']);
    psReceive($this, $f, $f['coil']['id'], '50', 'sp-their-coil', $supplies);
    psLeftover($this, $t, $f, '200', '100');
    expect(psPlan($t, psOrder($this, $t, $f, ['productionCustomerId' => $supplies])['id']))->toBe([['1000', '0'], ['1000', '0']])
        ->and(psPlan($t, psOrder($this, $t, $f, ['productionCustomerId' => $buys])['id']))->toBe([['800', '0'], ['1000', '200']]);
})->group('integration', 'planning');

it('plans the same leftover once when two work orders are released at the same moment (two processes)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '200']);
    psLeftover($this, $t, $f, '200', '100');
    rtSwitch($this, $t, 'PPC');
    $sent = array_map(function () use ($f) {
        $wo = spa($this)->postJson('/api/v1/planning/work-orders', ['plantId' => $f['plant'], 'itemId' => $f['item']['id'], 'qty' => '1000', 'dueDate' => rtDayFrom($f['today'], 5), 'reasonCode' => 'NO_MPS_YET'])->assertCreated()->json('data');

        return woAct($this, $wo['id'], 'submit', $wo['version'])->assertOk()->json('data');
    }, [1, 2]);
    $csa = rtSwitch($this, $t, 'CSA');
    $other = new Process([PHP_BINARY, base_path('tests/Support/release_and_hold.php'), $t['tenant'], $csa['id'], $sent[0]['id'], (string) $sent[0]['version'], '1.5'], base_path(), array_filter($_ENV + getenv(), is_scalar(...)));
    $other->start();
    $other->waitUntil(fn ($type, $out) => str_contains($out, 'released'));
    expect($other->isRunning())->toBeTrue($other->getErrorOutput().$other->getOutput());
    woAct($this, $sent[1]['id'], 'release', $sent[1]['version'])->assertOk();
    $other->wait();
    expect($other->isSuccessful())->toBeTrue($other->getErrorOutput())->and([psPlan($t, $sent[0]['id'])[1][1], psPlan($t, $sent[1]['id'])[1][1]])->toBe(['200', '0']);
})->group('integration', 'planning');

it('refuses in the database a plan or a need that does not add up', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '800'], '0.076923');
    $as = fn (string $sql) => fn () => asApp($t, $f['mat']['id'], fn (EoraPostgresConnection $db) => $db->statement($sql));
    expect($as('update work_order_stages set planned_qty = 1'))->toThrow(QueryException::class, 'permission denied')
        ->and($as('update work_order_materials set required_qty = 61.5384'))->toThrow(QueryException::class, 'permission denied');
    // the rule itself, for the values a release could write
    $need = fn (string $pieces, string $given) => AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select trim_scale(eora_material_need(?, (select id from work_order_stages where work_order_id = ? and stage_no = 1), 800, 0.076923, (select id from uoms where code = 'SHEET'), {$pieces}, ?))::text as q", [$t['tenant'], $f['wo']['id'], $given])->q);
    expect($need('13', '61.5384'))->toBe('62')->and($need('null', '62'))->toBe('62')->and($need('null', '61'))->toBe('61.999938');
})->group('integration', 'planning');

/** An approved MPS and an MRP run for 1000 more parts than the fixture's work order covers. Ends signed in as the planner. */
function spRun(object $test, array $t, array $f): array
{
    psClear();
    $f['ppc'] = rtSwitch($test, $t, 'PPC');
    [$mps] = mrpApprovedMps($test, $t, $f);

    return spa($test)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data');
}

it('asks in MRP for coil for 800 when 200 blanks are in a rack, and says why', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '200']);
    $lot = psLeftover($this, $t, $f, '200', '100');
    psDemand($this, $t, $f, '1000', rtDayFrom($f['today'], 10));
    $run = spRun($this, $t, $f);
    $order = mrpItem($run, 'DMO001')['orders'][0];
    expect($order['qty'])->toBe('1000')->and($order['stages'])->toBe([['no' => 1, 'outputItemCode' => 'DMO001-BLANK', 'plannedQty' => '800', 'fromStockQty' => '0'], ['no' => 2, 'outputItemCode' => null, 'plannedQty' => '1000', 'fromStockQty' => '200']])
        ->and(array_column(mrpItem($run, 'COIL-9')['requirements'], 'qty'))->toBe(['400']);

    // released to a Draft: the next run counts its need the same way, and leaves the 200 to it
    spa($this)->postJson("/api/v1/planning/mrp-runs/{$run['id']}/actions/release", ['orderIds' => [$order['id']]])->assertOk();
    $again = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $run['mpsVersionId']])->assertCreated()->json('data');
    expect(mrpItem($again, 'COIL-9')['plannedWorkOrderNeed'])->toBe('400');

    // released to production, and then somebody takes 50 of the 200 out of stock
    $wo = spa($this)->getJson('/api/v1/query/planning.work_orders?filter[status]=DRAFT')->assertOk()->json('data.0');
    $sent = woAct($this, $wo['id'], 'submit', $wo['version'])->assertOk()->json('data');
    psClear();
    rtSwitch($this, $t, 'CSA');
    woAct($this, $wo['id'], 'release', $sent['version'])->assertOk();
    expect(psPlan($t, $wo['id']))->toBe([['800', '0'], ['1000', '200']]);
    rtSwitch($this, $t, 'INV');
    $asked = spa($this)->postJson('/api/v1/inventory/adjustments', ['plantId' => $f['plant'], 'itemId' => psStages($t, $wo['id'])[0]['output_item_id'], 'lotId' => $lot, 'locationId' => $f['rack'], 'stockStatus' => 'UNRESTRICTED',
        'direction' => 'MINUS', 'qty' => '50', 'reasonCode' => 'DAMAGE'], ['Idempotency-Key' => 'sp-adjust-01'])->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'CSA');
    adApprove($this, $asked, 'sp-adjust-ok1')->assertSuccessful();
    rtSwitch($this, $t, 'PPC');
    $late = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $run['mpsVersionId']])->assertCreated()->json('data');
    expect(mrpItem($late, 'DMO001')['warnings'])->toContain('LEFTOVER_MISSING')->and(mrpItem($late, 'COIL-9')['warnings'])->toBe([]);
})->group('integration', 'planning');

it('plans a leftover for the first of two orders only, and whole sheets for both', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '260'], '0.076923');
    rtSwitch($this, $t, 'MAT');
    psLeftover($this, $t, $f, '260', '20');
    $customer = psDemand($this, $t, $f, '600', rtDayFrom($f['today'], 8));
    $part = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne('select id from customer_items where customer_id = ?', [$customer])->id);
    rtSwitch($this, $t, 'DLV');
    $so = spa($this)->postJson('/api/v1/demand/sales-orders', ['plantId' => $f['plant'], 'customerId' => $customer])->assertCreated()->json('data');
    $so = spa($this)->putJson("/api/v1/demand/sales-orders/{$so['id']}/lines", ['lines' => [['customerItemId' => $part, 'customerPoNo' => 'LATER', 'customerPoLine' => '10', 'schedules' => [['requirementDate' => rtDayFrom($f['today'], 22), 'qty' => '600']]]]],
        ['If-Match' => '"'.$so['version'].'"'])->assertOk()->json('data');
    spa($this)->postJson("/api/v1/demand/sales-orders/{$so['id']}/actions/confirm", [], ['If-Match' => '"'.$so['version'].'"'])->assertOk();
    $run = spRun($this, $t, $f);
    // 600 - 260 = 340: 27 sheets make 351; the second one 600: 47 sheets make 611
    expect(array_map(fn (array $o) => array_map(fn (array $s) => [$s['plannedQty'], $s['fromStockQty']], $o['stages']), mrpItem($run, 'DMO001')['orders']))->toBe([[['351', '0'], ['600', '260']], [['611', '0'], ['600', '0']]])
        ->and(array_column(mrpItem($run, 'COIL-9')['requirements'], 'qty'))->toBe(['27', '47']);
})->group('integration', 'planning');

it('makes a work order from the plan for whole sheets when the only process uses them (D-174)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK']], 'BLANK', ['qty' => '13'], '0.076923');
    psDemand($this, $t, $f, '813', rtDayFrom($f['today'], 10));
    $run = spRun($this, $t, $f);
    $order = mrpItem($run, 'DMO001')['orders'][0];
    expect($order['qty'])->toBe('800')->and($order['stages'])->toBe([])->and(array_column(mrpItem($run, 'COIL-9')['requirements'], 'qty'))->toBe(['62'])
        // the nuts of the 806 it will make, not of the 800 that are needed
        ->and(array_column(mrpItem($run, 'NUT-9')['requirements'], 'qty'))->toBe(['806']);
    spa($this)->postJson("/api/v1/planning/mrp-runs/{$run['id']}/actions/release", ['orderIds' => [$order['id']]])->assertOk();
    expect(mrpItem(spa($this)->getJson("/api/v1/planning/mrp-runs/{$run['id']}")->json('data'), 'DMO001')['orders'][0]['workOrder']['qty'])->toBe('806');
    expect(spa($this)->getJson('/api/v1/query/planning.work_orders?filter[status]=DRAFT')->assertOk()->json('data.0.qty'))->toBe('806');
})->group('integration', 'planning');

it('keeps blanks a running work order put away for that work order (4.2, the same one goes on)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, SP_TWO);
    $b = psBlanked($this, $t, $f);
    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    psPost($this, $bend, [$b['blankItem'] => [$b['blankLot'], '200']], ['goodQty' => '800'], 'sp-day-one')->assertCreated();
    $asked = psReturn($this, $f, $b['blankItem'], $b['blankLot'], '200', 'sp-put-away')->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'MAT');
    psClear();
    psReceiveReturn($this, $f, $asked, '200', 'sp-put-away-2')->assertCreated();
    // another work order gets none of them
    $next = psOrder($this, $t, $f);
    expect(psPlan($t, $next['id']))->toBe([['1000', '0'], ['1000', '0']]);
    // production sees that the first one still has 200 to fetch, and it may
    psSpk($this, $t, $f, [[2, '200']]);
    expect(array_map(fn (array $m) => [$m['itemCode'], $m['requiredQty'], $m['issuedQty']], spa($this)->getJson("/api/v1/production/floor?plantId={$f['plant']}")->assertOk()->json('data.lines.0.materials')))->toBe([['DMO001-BLANK', '200', '0']]);
    rtSwitch($this, $t, 'MAT');
    psIssue($this, $f, [['itemId' => $b['blankItem'], 'lotId' => $b['blankLot'], 'qty' => '200']], 'sp-day-two')->assertCreated();
    expect(psPlan($t, psOrder($this, $t, $f)['id']))->toBe([['1000', '0'], ['1000', '0']]);
})->group('integration', 'planning');

it('frees what a running work order made too much', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '800'], '0.076923');
    psIssue($this, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '62']], 'sp-over-issue')->assertCreated();
    psClear();
    rtSwitch($this, $t, 'PRL');
    $lot = psPost($this, psRun($this, $t, $f, 1)->assertCreated()->json('data.id'), [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '806'], 'sp-over-blank')->assertCreated()->json('data.lotId');
    $blank = psStages($t, $f['wo']['id'])[0]['output_item_id'];
    psPost($this, psRun($this, $t, $f, 2)->assertCreated()->json('data.id'), [$blank => [$lot, '6']], ['goodQty' => '800'], 'sp-over-bend')->assertCreated();
    $asked = psReturn($this, $f, $blank, $lot, '6', 'sp-over-return')->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'MAT');
    psReceiveReturn($this, $f, $asked, '6', 'sp-over-receive')->assertCreated();
    expect(psPlan($t, psOrder($this, $t, $f, ['qty' => '100'])['id']))->toBe([['104', '0'], ['100', '6']]);
})->group('integration', 'planning');

it('keeps the allowance of the BOM when the conversion of the sheet says something else', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    // 13 a sheet and 5 % allowance: 800 x 0.080769 = 64.6
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '800'], '0.080769');
    psSheetProfile($this, $t, $f, '13');
    expect(psNeeds($t, psOrder($this, $t, $f, ['qty' => '800'])['id']))->toBe(['COIL-9' => '65']);

    // and takes the conversion when both agree
    $u = TenantFixtures::provision();
    AccessFixtures::roles($u);
    $g = psFixture($this, $u, SP_TWO, null, ['qty' => '800'], '0.076923');
    psSheetProfile($this, $u, $g, '13');
    $wo = psOrder($this, $u, $g, ['qty' => '800']);
    expect(psNeeds($u, $wo['id']))->toBe(['COIL-9' => '62'])->and($wo['materials'][0]['piecesPerSheet'])->toBe('13');
})->group('integration', 'planning');

it('does not change the quantity of a draft when only its note is changed', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK']], null, ['qty' => '13'], '0.076923');
    config(['eora.process_stages' => false]);
    rtSwitch($this, $t, 'PPC');
    $wo = spa($this)->postJson('/api/v1/planning/work-orders', ['plantId' => $f['plant'], 'itemId' => $f['item']['id'], 'qty' => '800', 'dueDate' => rtDayFrom($f['today'], 5), 'reasonCode' => 'NO_MPS_YET'])->assertCreated()->json('data');
    config(['eora.process_stages' => true]);
    patchWith($this, "/api/v1/planning/work-orders/{$wo['id']}", ['note' => 'Urgent'], $wo['version'])->assertOk()->assertJsonPath('data.qty', '800');
})->group('integration', 'planning');

it('tells about a customer\'s missing leftover instead of taking the company\'s', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $x = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-X', 'Sample customer') returning id", [$t['tenant']])->id);
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '200', 'productionCustomerId' => $x]);
    $lot = psLeftover($this, $t, ['lot' => psReceive($this, $f, $f['coil']['id'], '100', 'sp-their-coil-2', $x)] + $f, '200', '100');
    $wo = psOrder($this, $t, $f, ['productionCustomerId' => $x]);
    expect(psPlan($t, $wo['id']))->toBe([['800', '0'], ['1000', '200']]);
    [$blank, $left] = AccessFixtures::run($t, function (EoraPostgresConnection $db) use ($f) {
        $item = (string) $db->selectOne("select id from items where code = 'DMO001-BLANK'")->id;

        return [$item, StageLeftovers::all($db, $f['plant'])];
    });
    expect($left)->toBe([[], []]);
    psClear();
    rtSwitch($this, $t, 'INV');
    $adjust = function (string $direction, ?string $lot, string $qty, string $key) use ($f, $t, $blank) {
        rtSwitch($this, $t, 'INV');
        $id = spa($this)->postJson('/api/v1/inventory/adjustments', ['plantId' => $f['plant'], 'itemId' => $blank, 'lotId' => $lot, 'locationId' => $f['rack'], 'stockStatus' => 'UNRESTRICTED',
            'direction' => $direction, 'qty' => $qty, 'reasonCode' => 'COUNT_CORRECTION'], ['Idempotency-Key' => $key])->assertCreated()->json('data.documentId');
        psClear();
        rtSwitch($this, $t, 'CSA');
        adApprove($this, $id, "{$key}-ok")->assertSuccessful();
    };
    $company = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("insert into lots (tenant_id, item_id, lot_no, origin, owner_company_id) select tenant_id, ?, 'COMPANY-1', 'OUTPUT', owner_company_id from lots where id = ? returning id", [$blank, $f['lot']])->id);
    $adjust('PLUS', $company, '100', 'sp-company-blanks');
    $adjust('MINUS', $lot, '50', 'sp-customer-less');
    [$free, $missing] = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => StageLeftovers::all($db, $f['plant']));
    expect(array_map(floatval(...), $free))->toBe(["COMPANY|{$blank}" => 100.0])->and(array_map(fn (array $m) => [$m['workOrder'], (float) $m['qty']], $missing))->toBe([[$wo['id'], 50.0]]);
})->group('integration', 'planning');

it('refuses in the database an inserted plan or need that does not add up', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, SP_TWO, null, ['qty' => '800'], '0.076923');
    rtSwitch($this, $t, 'PPC');
    $wo = spa($this)->postJson('/api/v1/planning/work-orders', ['plantId' => $f['plant'], 'itemId' => $f['item']['id'], 'qty' => '800', 'dueDate' => rtDayFrom($f['today'], 5), 'reasonCode' => 'NO_MPS_YET'])->assertCreated()->json('data');
    woAct($this, $wo['id'], 'submit', $wo['version'])->assertOk();
    $csa = rtSwitch($this, $t, 'CSA');
    $release = fn (string $last, string $need, string $pieces) => fn () => asApp($t, $csa['id'], function (EoraPostgresConnection $db) use ($wo, $f, $last, $need, $pieces) {
        $db->update("update work_orders set status = 'RELEASED', released_by = (select c.actor from ctx_api.context() c), released_at = now(), bom_version_id = ?, routing_version_id = ? where id = ?", [$f['bom']['id'], $f['rv']['id'], $wo['id']]);
        $db->insert('insert into work_order_stages (tenant_id, plant_id, work_order_id, stage_no, routing_operation_id, op_seq, work_center_id, output_item_id, planned_qty)
            select s.tenant_id, s.plant_id, ?, s.stage_no, s.routing_operation_id, s.op_seq, s.work_center_id, s.output_item_id, case s.stage_no when 1 then 806 else ?::numeric end from work_order_stages s where s.work_order_id = ? order by s.stage_no', [$wo['id'], $last, $f['wo']['id']]);
        $db->insert('insert into work_order_materials (tenant_id, work_order_id, line_no, bom_line_id, component_item_id, uom_id, gross_qty_per, scrap_allowance, required_qty, pieces_per_sheet, stage_id)
            select m.tenant_id, ?, m.line_no, m.bom_line_id, m.component_item_id, m.uom_id, m.gross_qty_per, m.scrap_allowance, ?, ?, (select id from work_order_stages where work_order_id = ? and stage_no = 1) from work_order_materials m where m.work_order_id = ?',
            [$wo['id'], $need, $pieces, $wo['id'], $f['wo']['id']]);
        $db->statement('set constraints all immediate');
        throw new RuntimeException('accepted');
    });
    expect($release('799', '62', '13'))->toThrow(QueryException::class, 'the plan of the processes adds up')
        ->and($release('800', '61.5384', '13'))->toThrow(QueryException::class, 'material lines are written by the release')
        ->and($release('800', '1', '1000'))->toThrow(QueryException::class, 'material lines are written by the release')
        ->and($release('800', '62', '13'))->toThrow(RuntimeException::class, 'accepted');
})->group('integration', 'planning');
