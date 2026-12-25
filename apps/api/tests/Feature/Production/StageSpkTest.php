<?php

declare(strict_types=1);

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
