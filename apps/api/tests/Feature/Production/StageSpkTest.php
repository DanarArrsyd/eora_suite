<?php

declare(strict_types=1);

use App\Modules\Production\Application\SpkPrintData;
use App\Platform\Database\EoraPostgresConnection;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A22 PR-2 (doc 58 §4.1, §4.2, §4.3, D-173): the SPK follows the processes: progress, carry-over, Generate SPK and the material
 * of each line.
 */

it('counts on each line what its own process made, with the numbers of 4.1', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']]);
    psIssue($this, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '500']], 'sk-issue-01')->assertCreated();
    $spk = psSpk($this, $t, $f, [[1, '1000'], [2, '1000']]);
    expect(psProgress($this, $spk['id']))->toBe([['0', '0', '1000'], ['0', '0', '1000']]);
    psClear();
    rtSwitch($this, $t, 'PRL');
    $start = fn (int $i) => spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $spk['lines'][$i]['id']])->assertCreated()->json('data.id');
    $lot = psPost($this, $start(0), [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '1000'], 'sk-blank-01')->assertCreated()->json('data.lotId');
    $blank = psStages($t, $f['wo']['id'])[0]['output_item_id'];
    psPost($this, $start(1), [$blank => [$lot, '200']], ['goodQty' => '790', 'ngRejectQty' => '10'], 'sk-bend-001')->assertCreated();
    expect(psProgress($this, $spk['id']))->toBe([['1000', '1000', '0'], ['790', '800', '200']]);
    // production sees the same numbers
    $floor = spa($this)->getJson("/api/v1/production/floor?plantId={$f['plant']}")->assertOk()->json('data.lines');
    expect(array_map(fn (array $l) => [$l['progress']['doneQty'], $l['progress']['remainingQty'], $l['progress']['counted']], $floor))->toBe([['1000', '0', true], ['800', '200', true]]);
})->group('integration', 'production');

it('lets a process that is not counted go along with the one that reports it, and carries over only what is left', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK', 'isCountPoint' => false], ['stepKey' => 'BEND']]);
    psIssue($this, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '500']], 'sk-along-issue')->assertCreated();
    // the blanking is split over two lines
    $spk = psSpk($this, $t, $f, [[1, '500'], [1, '500'], [2, '1000']]);
    psClear();
    rtSwitch($this, $t, 'PRL');
    $run = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $spk['lines'][2]['id']])->assertCreated()->json('data.id');
    psPost($this, $run, [$f['coil']['id'] => [$f['lot'], '200']], ['goodQty' => '600'], 'sk-along-bend')->assertCreated();
    psCloseRun($this, $run);
    expect(psProgress($this, $spk['id']))->toBe([['0', '500', '0'], ['0', '100', '400'], ['600', '600', '400']]);
    rtSwitch($this, $t, 'PPC');
    $now = spa($this)->getJson("/api/v1/production/spk/{$spk['id']}")->json('data');
    expect($now['lines'][0]['progress'])->toMatchArray(['counted' => false, 'reportedBy' => ['opSeq' => 20, 'processName' => 'Blanking']])->and($now['lines'][2]['progress'])->toMatchArray(['counted' => true, 'reportedBy' => null]);
    $closed = spa($this)->postJson("/api/v1/production/spk/{$spk['id']}/actions/close", [], ['If-Match' => '"'.$now['version'].'"'])->assertOk()->json('data');
    $next = spa($this)->postJson("/api/v1/production/spk/{$spk['id']}/actions/carry-over", ['productionDate' => rtDayFrom($f['today'], 1)], ['If-Match' => '"'.$closed['version'].'"'])->assertCreated()->json('data');
    expect(array_column($next['lines'], 'plannedQty'))->toBe(['400', '400']);
})->group('integration', 'production');

it('generates 800 blanks and 1000 bent parts when 200 blanks are in a rack (4.2), and nothing twice', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']], null, ['qty' => '200']);
    psLeftover($this, $t, $f, '200', '100');
    $due = rtDayFrom($f['today'], 5);
    psDemand($this, $t, $f, '1000', $due);
    $gen = psGenerate($this, $f, $due);
    expect($gen['workOrders'])->toHaveCount(1)->and($gen['workOrders'][0])->toMatchArray(['qty' => '1000', 'needQty' => '1000', 'sheets' => [], 'leftovers' => [['itemCode' => 'DMO001-BLANK', 'qty' => '200']]])->and($gen['materialShort'])->toBe([])
        ->and(psPlannedLines($t, $gen['workOrders'][0]['id']))->toBe([[10, '800'], [20, '1000']]);
    $again = psGenerate($this, $f, $due);
    expect($again['workOrders'])->toBe([])->and($again['spks'])->toBe([]);
})->group('integration', 'production');

it('counts the leftover as material: 500 KG of coil and 200 blanks make 1200, not 1000', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']], null, ['qty' => '200']);
    psLeftover($this, $t, $f, '200', '100');
    $due = rtDayFrom($f['today'], 5);
    psDemand($this, $t, $f, '1400', $due);
    $gen = psGenerate($this, $f, $due);
    expect($gen['materialShort'][0])->toMatchArray(['needQty' => '1400', 'plannedQty' => '1200', 'shortQty' => '200'])
        ->and(psPlannedLines($t, $gen['workOrders'][0]['id']))->toBe([[10, '1000'], [20, '1200']]);
})->group('integration', 'production');

it('plans whole sheets: 806 blanks for 800 parts, and a leftover that covers all plans no blanking', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']], null, ['qty' => '520'], '0.076923');
    $due = rtDayFrom($f['today'], 5);
    psDemand($this, $t, $f, '1320', $due);
    $gen = psGenerate($this, $f, $due);
    expect($gen['workOrders'][0]['qty'])->toBe('800')->and($gen['workOrders'][0]['sheets'])->toBe([['itemCode' => 'COIL-9', 'qty' => '62']])->and(psPlannedLines($t, $gen['workOrders'][0]['id']))->toBe([[10, '806'], [20, '800']]);

    $u = TenantFixtures::provision();
    AccessFixtures::roles($u);
    $g = psFixture($this, $u, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']], null, ['qty' => '1000']);
    psLeftover($this, $u, $g, '1000', '500');
    psDemand($this, $u, $g, '500', $due);
    $made = psGenerate($this, $g, $due);
    expect($made['workOrders'][0]['qty'])->toBe('500')->and(psPlannedLines($u, $made['workOrders'][0]['id']))->toBe([[20, '500']])->and($made['skipped'])->toBe([]);
})->group('integration', 'production');

it('makes the work order of a one-process part for whole sheets, down to them when a material is short (D-174)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK']], 'BLANK', ['qty' => '13'], '0.076923');
    $due = rtDayFrom($f['today'], 5);
    psDemand($this, $t, $f, '813', $due);
    $gen = psGenerate($this, $f, $due);
    // the planner is told what was needed and what is made
    expect($gen['workOrders'][0])->toMatchArray(['qty' => '806', 'needQty' => '800'])->and($gen['materialShort'])->toBe([])->and(psNeeds($t, $gen['workOrders'][0]['id']))->toBe(['COIL-9' => '62', 'NUT-9' => '806']);

    $u = TenantFixtures::provision();
    AccessFixtures::roles($u);
    $g = psFixture($this, $u, [['stepKey' => 'BLANK']], 'BLANK', ['qty' => '13'], '0.076923');
    psDemand($this, $u, $g, '2000', $due); // 1987 needed, 1989 in whole sheets; 1987 nuts are left: 152 sheets
    $short = psGenerate($this, $g, $due);
    expect($short['materialShort'][0])->toMatchArray(['needQty' => '1989', 'plannedQty' => '1976', 'shortQty' => '13'])->and($short['workOrders'][0]['qty'])->toBe('1976');
})->group('integration', 'production');

it('plans a process that is not counted with the one that reports it', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'TRIM', 'isCountPoint' => false], ['stepKey' => 'BEND']], null, ['qty' => '200']);
    psLeftover($this, $t, $f, '200', '100');
    $due = rtDayFrom($f['today'], 5);
    psDemand($this, $t, $f, '1000', $due);
    // the 200 blanks go into the trimming, which the bending reports
    expect(psPlannedLines($t, psGenerate($this, $f, $due)['workOrders'][0]['id']))->toBe([[10, '800'], [20, '1000'], [30, '1000']]);
})->group('integration', 'production');

it('lists on each line what its own process fetches, the leftover where it is used', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']], 'BEND', ['qty' => '200']);
    $lot = psLeftover($this, $t, $f, '200', '100');
    $wo = psOrder($this, $t, $f);
    psSpk($this, $t, $f, [[1, '800'], [2, '1000']], $wo['id']);
    $list = fn () => array_map(fn (array $l) => array_map(fn (array $m) => [$m['itemCode'], $m['requiredQty'], $m['issuedQty']], $l['materials']),
        spa($this)->getJson("/api/v1/production/floor?plantId={$f['plant']}")->assertOk()->json('data.lines'));
    expect($list())->toBe([[['COIL-9', '400', '0']], [['DMO001-BLANK', '200', '0'], ['NUT-9', '1000', '0']]]);
    $short = fn () => collect(spa($this)->getJson('/api/v1/query/ct.wo_progress')->assertOk()->json('data'))->firstWhere('id', $wo['id'])['materialShort'];
    expect($short())->toBeFalse();

    // half of the leftover is written off: that work order is short of material
    psClear();
    rtSwitch($this, $t, 'INV');
    $asked = spa($this)->postJson('/api/v1/inventory/adjustments', ['plantId' => $f['plant'], 'itemId' => psStages($t, $wo['id'])[0]['output_item_id'], 'lotId' => $lot, 'locationId' => $f['rack'], 'stockStatus' => 'UNRESTRICTED',
        'direction' => 'MINUS', 'qty' => '100', 'reasonCode' => 'DAMAGE'], ['Idempotency-Key' => 'sk-adjust-01'])->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'CSA');
    adApprove($this, $asked, 'sk-adjust-ok1')->assertSuccessful();
    rtSwitch($this, $t, 'PPC');
    expect($short())->toBeTrue();
})->group('integration', 'production');

it('keeps the material of a process that is not counted with the one that reports it, and prints whole sheets', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'TRIM', 'isCountPoint' => false], ['stepKey' => 'BEND']], null, ['qty' => '800'], '0.076923');
    $spk = psSpk($this, $t, $f, [[1, '403'], [1, '403'], [2, '800'], [3, '800']]);
    $floor = spa($this)->getJson("/api/v1/production/floor?plantId={$f['plant']}")->assertOk()->json('data.lines');
    expect(array_map(fn (array $l) => array_column($l['materials'], 'requiredQty', 'itemCode'), $floor))->toBe([['COIL-9' => '62'], ['COIL-9' => '62'], [], []]);
    $print = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column(SpkPrintData::extras($db, $spk['lines']), 'material'));
    expect($print)->toBe(['31 SHEET', '31 SHEET', null, null]);
})->group('integration', 'production');

it('plans only what is left of a leftover that is partly gone, and still names the coil for more blanking', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']], null, ['qty' => '1000']);
    $lot = psLeftover($this, $t, $f, '500', '250');
    $wo = psOrder($this, $t, $f, ['qty' => '500']);
    expect(psPlan($t, $wo['id']))->toBe([['0', '0'], ['500', '500']]);
    psClear();
    rtSwitch($this, $t, 'INV');
    $asked = spa($this)->postJson('/api/v1/inventory/adjustments', ['plantId' => $f['plant'], 'itemId' => psStages($t, $wo['id'])[0]['output_item_id'], 'lotId' => $lot, 'locationId' => $f['rack'], 'stockStatus' => 'UNRESTRICTED',
        'direction' => 'MINUS', 'qty' => '200', 'reasonCode' => 'DAMAGE'], ['Idempotency-Key' => 'sk-gone-0001'])->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'CSA');
    adApprove($this, $asked, 'sk-gone-ok-1')->assertSuccessful();
    rtSwitch($this, $t, 'PPC');
    $gen = psGenerate($this, $f, rtDayFrom($f['today'], 5));
    expect(psPlannedLines($t, $wo['id']))->toBe([[20, '300']])->and($gen['skipped'][0]['reason'])->toStartWith('200 not planned');
    // the planner blanks the 200 by hand: production and the print name the coil
    $spk = psSpk($this, $t, $f, [[1, '200']], $wo['id']);
    $line = spa($this)->getJson("/api/v1/production/floor?plantId={$f['plant']}")->assertOk()->json('data.lines.0');
    expect(array_column($line['materials'], 'itemCode'))->toBe(['COIL-9'])
        ->and(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column(SpkPrintData::extras($db, $spk['lines']), 'material')))->toBe(['100 KG']);
})->group('integration', 'production');

it('reads a process that is not counted from the SPK in force, never from a cancelled revision', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK', 'isCountPoint' => false], ['stepKey' => 'BEND']]);
    psIssue($this, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '500']], 'sk-revised-01')->assertCreated();
    $spk = psSpk($this, $t, $f, [[1, '1000'], [2, '1000']]);
    $draft = spa($this)->postJson("/api/v1/production/spk/{$spk['id']}/actions/revise", ['reason' => 'Less today'], ['If-Match' => '"'.$spk['version'].'"'])->assertSuccessful()->json('data');
    $line = $draft['lines'][0];
    $draft = spa($this)->putJson("/api/v1/production/spk/{$draft['id']}", ['lines' => [['lineKey' => $line['lineKey'], 'workOrderId' => $line['workOrderId'], 'routingOperationId' => $line['routingOperationId'],
        'machineId' => $line['machineId'], 'plannedQty' => '500', 'priority' => 1]]], ['If-Match' => '"'.$draft['version'].'"'])->assertOk()->json('data');
    spa($this)->postJson("/api/v1/production/spk/{$draft['id']}/actions/cancel", ['reason' => 'Keep the plan'], ['If-Match' => '"'.$draft['version'].'"'])->assertOk();
    psClear();
    rtSwitch($this, $t, 'PRL');
    $run = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $spk['lines'][1]['id']])->assertCreated()->json('data.id');
    psPost($this, $run, [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '1000'], 'sk-revised-02')->assertCreated();
    expect(psProgress($this, $spk['id']))->toBe([['0', '1000', '0'], ['1000', '1000', '0']]);
})->group('integration', 'production');

it('does not count a customer\'s own leftover twice when the company may top that customer up', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $x = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("insert into customers (tenant_id, code, name, company_material_topup) values (?, 'OEM-X', 'Sample customer', true) returning id", [$t['tenant']])->id);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']], null, ['qty' => '200', 'productionCustomerId' => $x]);
    psLeftover($this, $t, ['lot' => psReceive($this, $f, $f['coil']['id'], '100', 'sk-topup-coil', $x)] + $f, '200', '100');
    // it takes the 200 blanks and 400 of the 600 KG of company coil; 200 KG are left: 400 pieces
    expect(psPlan($t, psOrder($this, $t, $f, ['productionCustomerId' => $x])['id']))->toBe([['800', '0'], ['1000', '200']]);
    $due = rtDayFrom($f['today'], 5);
    psDemand($this, $t, $f, '1600', $due, $x);
    expect(psGenerate($this, $f, $due)['materialShort'][0])->toMatchArray(['needQty' => '600', 'plannedQty' => '400', 'shortQty' => '200']);
})->group('integration', 'production');

it('tells production what each line works on: before, during and after the process before it', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']]);
    $spk = psSpk($this, $t, $f, [[1, '1000'], [2, '1000']]);
    $floor = fn () => array_map(fn (array $l) => [$l['ownMaterials'], $l['before'] === null ? null : [$l['before']['processName'], $l['before']['itemCode'], $l['before']['atLineQty']], array_column($l['materials'], 'leftover', 'itemCode')],
        spa($this)->getJson("/api/v1/production/floor?plantId={$f['plant']}")->assertOk()->json('data.lines'));
    expect($floor())->toBe([[true, null, ['COIL-9' => false]], [true, ['Blanking (BLANK)', 'DMO001-BLANK', '0'], []]]);
    rtSwitch($this, $t, 'MAT');
    $b = psBlanked($this, $t, $f);
    expect($floor()[1][1])->toBe(['Blanking (BLANK)', 'DMO001-BLANK', '1000']);
    $run = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $spk['lines'][1]['id']])->assertCreated()->json('data');
    expect(array_column($run['atWorkCenter'], 'fromBefore', 'itemCode'))->toBe(['DMO001-BLANK' => true]);
    psPost($this, $run['id'], [$b['blankItem'] => [$b['blankLot'], '200']], ['goodQty' => '800'], 'sk-floor-bend')->assertCreated();
    psCloseRun($this, $run['id']);
    // put away for the next day: production and the older issue page both offer them to this work order
    $asked = psReturn($this, $f, $b['blankItem'], $b['blankLot'], '200', 'sk-floor-away')->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'MAT');
    psClear();
    psReceiveReturn($this, $f, $asked, '200', 'sk-floor-away-2')->assertCreated();
    expect($floor()[1])->toBe([true, ['Blanking (BLANK)', 'DMO001-BLANK', '0'], ['DMO001-BLANK' => true]])
        ->and(array_map(fn (array $l) => [$l['itemCode'], $l['openQty'], $l['workCenterId']], spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->json('data.leftovers')))->toBe([['DMO001-BLANK', '200', $f['wc']['id']]]);
})->group('integration', 'production');

it('shows semi-finished pieces per part, in racks and at lines, and never as FG', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']], null, ['qty' => '200']);
    $row = fn (string $filter = '') => spa($this)->getJson('/api/v1/query/inventory.part_stock?filter[itemId]='.$f['item']['id'].$filter)->assertOk()->json('data');
    expect([$row()[0]['semiFinishedQty'], $row()[0]['semiFinishedSteps']])->toEqual([0, []])->and($row('&filter[hasSemiFinished]=true'))->toBe([]);
    $lot = psLeftover($this, $t, $f, '200', '100');
    $wo = psOrder($this, $t, $f, ['qty' => '150']);
    rtSwitch($this, $t, 'MAT');
    psIssue($this, $f, [['itemId' => psStages($t, $wo['id'])[0]['output_item_id'], 'lotId' => $lot, 'qty' => '50']], 'sk-stock-line', 'wc', $wo['id'])->assertCreated();
    expect($row('&filter[hasSemiFinished]=true'))->toHaveCount(1)
        ->and([$row()[0]['semiFinishedQty'], $row()[0]['semiFinishedSteps'], $row()[0]['fg'], $row()[0]['pendingQc']])->toEqual([200, [['step' => 'BLANK', 'rackQty' => 150, 'lineQty' => 50]], 0, 0]);
})->group('integration', 'production');

it('proposes to the planner what each process still has to make, and prints the leftover to fetch (4.2)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'TRIM', 'isCountPoint' => false], ['stepKey' => 'BEND']], null, ['qty' => '200']);
    // 200 trimmed blanks of an earlier work order in a rack
    $lot = psLeftover($this, $t, $f, '200', '100');
    $wo = psOrder($this, $t, $f, ['qty' => '1000']);
    expect(psPlan($t, $wo['id']))->toBe([['800', '0'], ['1000', '200']]);
    $spk = psSpk($this, $t, $f, [[1, '500'], [3, '600'], [3, '400']], $wo['id']);
    $options = fn (string $id) => collect(spa($this)->getJson("/api/v1/production/spk/{$id}/options")->assertOk()->json('data.operations'))->where('workOrderId', $wo['id'])
        ->map(fn (array $o) => [$o['opSeq'], $o['plannedQty'], $o['openQty'], $o['reportedBy']['processName'] ?? null])->values()->all();
    // its own lines are on the screen that asks, so they are not taken off
    expect($options($spk['id']))->toBe([[10, '800', '800', null], [20, '1000', '1000', 'Blanking'], [30, '1000', '1000', null]]);
    $next = spa($this)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc']['id'], 'productionDate' => rtDayFrom($f['today'], 1)])->assertCreated()->json('data');
    expect($options($next['id']))->toBe([[10, '800', '300', null], [20, '1000', '1000', 'Blanking'], [30, '1000', '0', null]]);

    // what production made on a run without an SPK is done too
    rtSwitch($this, $t, 'MAT');
    psIssue($this, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '50']], 'sk-loose-coil', 'wc', $wo['id'])->assertCreated();
    psClear();
    rtSwitch($this, $t, 'PRL');
    $run = psRun($this, $t, $f, 1, $wo['id'])->assertCreated()->json('data.id');
    psPost($this, $run, [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '100'], 'sk-loose-post')->assertCreated();
    psClear();
    rtSwitch($this, $t, 'PPC');
    expect($options($next['id'])[0])->toBe([10, '800', '200', null]);
    // the leftover is on the first SPK of its process only: that one plans more than the 200
    $lines = array_map(fn (array $l) => ['workOrderId' => $wo['id'], 'routingOperationId' => psOps($t, $f)[2], 'machineId' => $f['m1']['id'], 'plannedQty' => $l[0], 'priority' => 1], [['300']]);
    $next = spa($this)->putJson("/api/v1/production/spk/{$next['id']}", ['lines' => $lines], ['If-Match' => '"'.$next['version'].'"'])->assertOk()->json('data');
    expect(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column(SpkPrintData::extras($db, $next['lines']), 'material')))->toBe([null]);

    // the leftover stands once, at the first line of the process that uses it
    expect(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column(SpkPrintData::extras($db, $spk['lines']), 'material')))->toBe(['250 KG', '200 PCS BLANK', null]);
    $stages = fn () => array_map(fn (array $s) => [$s['goodQty'], $s['ngQty'], $s['atLineQty']], spa($this)->getJson("/api/v1/planning/work-orders/{$wo['id']}")->assertOk()->json('data.stages'));
    expect($stages())->toBe([['100', '0', null], ['0', '0', '100']]);
    rtSwitch($this, $t, 'MAT');
    psIssue($this, $f, [['itemId' => psStages($t, $wo['id'])[0]['output_item_id'], 'lotId' => $lot, 'qty' => '200']], 'sk-plan-line', 'wc', $wo['id'])->assertCreated();
    expect($stages())->toBe([['100', '0', null], ['0', '0', '300']]);
})->group('integration', 'production');
