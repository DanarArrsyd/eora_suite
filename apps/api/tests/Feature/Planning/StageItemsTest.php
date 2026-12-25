<?php

declare(strict_types=1);

use App\Modules\Planning\Import\RoutingsTemplate;
use App\Platform\Database\EoraPostgresConnection;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A22 PR-1 task 1 (doc 58 P-2, P-10, D-173): each counted process of a routing but the last makes a semi-finished item,
 * by itself, when the routing is approved.
 */

/** @return array<string, array<string, mixed>> the semi-finished items by code */
function siItems(array $t): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column(array_map(fn (object $r) => (array) $r, $db->select(
        "select i.code, i.name, i.status, i.lot_controlled, i.inspection_required, u.code as uom, s.step_key from items i join uoms u on u.id = i.base_uom_id
           left join item_stages s on s.stage_item_id = i.id where i.item_type = 'SEMI_FINISHED' order by i.code")), null, 'code'));
}

function siSetup(object $test, array $t): array
{
    config(['eora.process_stages' => true]);
    orgUser($test, $t, 'SUP');
    $s = rtSetup($test, $t);
    $item = spa($test)->postJson('/api/v1/core/items', ['code' => 'DMO001', 'name' => 'Bracket front', 'itemType' => 'FINISHED', 'baseUomId' => $s['item']['baseUomId'], 'lotControlled' => true])->assertCreated()->json('data');

    return ['item' => $item] + $s;
}

function siApprove(object $test, array $t, array $version): void
{
    spa($test)->postJson("/api/v1/planning/routing-versions/{$version['id']}/actions/submit")->assertOk();
    rtSwitch($test, $t, 'CSA');
    spa($test)->postJson("/api/v1/planning/routing-versions/{$version['id']}/actions/approve")->assertOk();
    rtSwitch($test, $t, 'SUP');
    psClear();
}

it('makes one item per counted process but the last, once through every version', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $s = siSetup($this, $t);
    $v1 = psRouting($this, $t, $s, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND'], ['stepKey' => 'PIERCE', 'wc' => 'wc2']]);
    expect(siItems($t))->toBe([]);
    siApprove($this, $t, $v1);
    $items = siItems($t);
    expect(array_keys($items))->toBe(['DMO001-BEND', 'DMO001-BLANK']);
    expect($items['DMO001-BLANK'])->toMatchArray(['name' => 'Bracket front (BLANK)', 'uom' => 'PCS', 'lot_controlled' => true, 'inspection_required' => false, 'step_key' => 'BLANK']);
    expect(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (int) $db->selectOne(
        "select count(*) as n from audit_events where action = 'item.created' and detail ->> 'source' = 'routing'")->n))->toBe(2);

    // the next version keeps BLANK, renames BEND: one new item, the old one stays usable (review focus 5)
    $v2 = spa($this)->postJson("/api/v1/planning/routings/{$v1['routingId']}/versions", ['effectiveFrom' => rtDay($t, 1), 'changeReason' => 'New bend'])->assertCreated()->json('data');
    $v2 = patchWith($this, "/api/v1/planning/routing-versions/{$v2['id']}", ['standardYield' => 1], $v2['version'])->assertOk()->json('data');
    $v2 = psSteps($this, $v2, $s, [['stepKey' => 'BLANK'], ['stepKey' => 'FORM'], ['stepKey' => 'PIERCE', 'wc' => 'wc2']]);
    siApprove($this, $t, $v2);
    expect(array_keys(siItems($t)))->toBe(['DMO001-BEND', 'DMO001-BLANK', 'DMO001-FORM'])->and(siItems($t)['DMO001-BEND']['status'])->toBe('ACTIVE');
})->group('integration', 'planning');

it('refuses at submit what would leave a process without a name or a place', function (array $steps, string $field) {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $s = siSetup($this, $t);
    $v = psRouting($this, $t, $s, $steps);
    spa($this)->postJson("/api/v1/planning/routing-versions/{$v['id']}/actions/submit")->assertStatus(422)->assertJsonValidationErrors([$field]);
    // the draft says it at its operation before anyone submits it
    $ops = spa($this)->getJson("/api/v1/planning/routing-versions/{$v['id']}")->assertOk()->json('data.operations');
    expect(array_keys(array_filter(array_column($ops, 'problems'))))->toBe([(int) explode('.', $field)[1]]);
    // while the switch is off a routing is what it always was
    config(['eora.process_stages' => false]);
    spa($this)->postJson("/api/v1/planning/routing-versions/{$v['id']}/actions/submit")->assertOk();
})->with([
    'a step key twice' => [[['stepKey' => 'BEND'], ['stepKey' => 'BEND'], ['stepKey' => 'PIERCE']], 'operations.1.stepKey'],
    'the last one not counted' => [[['stepKey' => 'BLANK'], ['stepKey' => 'BEND', 'isCountPoint' => false]], 'operations.1.isCountPoint'],
    'not counted, the next one elsewhere' => [[['stepKey' => 'BLANK', 'isCountPoint' => false], ['stepKey' => 'BEND', 'wc' => 'wc2']], 'operations.0.isCountPoint'],
])->group('integration', 'planning');

it('approves nothing when another item has the code', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $s = siSetup($this, $t);
    AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->insert(
        "insert into items (tenant_id, code, name, item_type, base_uom_id, lot_controlled) values (?, 'DMO001-BLANK', 'Something else', 'RAW', ?, false)", [$t['tenant'], $s['item']['baseUomId']]));
    $v = psRouting($this, $t, $s, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']]);
    spa($this)->postJson("/api/v1/planning/routing-versions/{$v['id']}/actions/submit")->assertOk();
    rtSwitch($this, $t, 'CSA');
    spa($this)->postJson("/api/v1/planning/routing-versions/{$v['id']}/actions/approve")->assertStatus(409)->assertJsonPath('code', 'STAGE_ITEM_CODE_TAKEN');
    expect(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne('select status from routing_versions where id = ?', [$v['id']])->status))->toBe('SUBMITTED');
})->group('integration', 'planning');

it('refuses the same by row on import', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $s = siSetup($this, $t);
    $day = rtDay($t);
    $row = fn (int $op, string $key, string $wc, string $count) => ['Plant code' => $t['plantCode'] ?? 'P1', 'Item code' => 'DMO001', 'Routing code' => 'R1', 'Routing kind' => 'PRIMARY', 'Effective from' => $day,
        'Standard yield %' => '100', 'Change reason' => '', 'Op seq' => (string) $op, 'Step key' => $key, 'Process type' => 'BLANK', 'Work center' => $wc, 'Setup minutes' => '', 'Count point' => $count];
    $problems = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => app(RoutingsTemplate::class)->finalize($db, [
        2 => $row(10, 'BLANK', 'PRS-01', 'NO'), 3 => $row(20, 'BEND', 'WLD-01', ''), 4 => $row(30, 'BEND', 'WLD-01', 'NO')]));
    expect($problems)->toBe([
        2 => ['A process that does not report its quantity needs the next one at the same work center: its pieces are counted there.'],
        4 => ['Step key BEND is used twice in this routing. Each process needs its own.', 'The last process always reports its quantity: it makes the part.'],
    ]);
})->group('integration', 'planning');

it('names what each process makes, before the approval as well', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $s = siSetup($this, $t);
    $v = psRouting($this, $t, $s, [['stepKey' => 'BLANK'], ['stepKey' => 'TRIM', 'isCountPoint' => false], ['stepKey' => 'BEND'], ['stepKey' => 'PIERCE', 'wc' => 'wc2']]);
    $makes = fn () => array_column(spa($this)->getJson("/api/v1/planning/routing-versions/{$v['id']}")->assertOk()->json('data.operations'), 'makesItemCode');
    expect($makes())->toBe(['DMO001-BLANK', null, 'DMO001-BEND', 'DMO001'])->and(siItems($t))->toBe([]);
    config(['eora.process_stages' => false]);
    expect($makes())->toBe([null, null, null, null]);
})->group('integration', 'planning');
