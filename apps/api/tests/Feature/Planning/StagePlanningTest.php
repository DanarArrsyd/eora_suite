<?php

declare(strict_types=1);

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
