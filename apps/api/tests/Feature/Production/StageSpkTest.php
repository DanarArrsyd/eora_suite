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
    psDemand($this, $t, $f, '1200', $due); // the fixture's work order covers 200 of it
    $gen = psGenerate($this, $f, $due);
    expect($gen['workOrders'])->toHaveCount(1)->and($gen['workOrders'][0]['qty'])->toBe('1000')->and($gen['materialShort'])->toBe([])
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
    psDemand($this, $t, $f, '1600', $due);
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
    expect($gen['workOrders'][0]['qty'])->toBe('800')->and(psPlannedLines($t, $gen['workOrders'][0]['id']))->toBe([[10, '806'], [20, '800']]);

    $u = TenantFixtures::provision();
    AccessFixtures::roles($u);
    $g = psFixture($this, $u, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']], null, ['qty' => '1000']);
    psLeftover($this, $u, $g, '1000', '500');
    psDemand($this, $u, $g, '1500', $due);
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
    expect($gen['workOrders'][0]['qty'])->toBe('806')->and($gen['materialShort'])->toBe([])->and(psNeeds($t, $gen['workOrders'][0]['id']))->toBe(['COIL-9' => '62', 'NUT-9' => '806']);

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
    psDemand($this, $t, $f, '1200', $due);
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
