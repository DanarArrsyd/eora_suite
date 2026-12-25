<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/* A22 PR-1 task 2 (doc 58 P-1, P-10, P-13, P-14, D-173): the counted processes of a work order are written by its release. */

/** @return array<string, ?int> component code => number of the process that uses it */
function psMaterialStages(array $t, string $wo): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column($db->select(
        'select i.code, s.stage_no from work_order_materials m join items i on i.id = m.component_item_id left join work_order_stages s on s.id = m.stage_id where m.work_order_id = ? order by m.line_no', [$wo]), 'stage_no', 'code'));
}

it('writes the counted processes with what each makes, and gives each material its process', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, null, 'PIERCE');
    expect(array_map(fn (array $s) => [$s['stage_no'], $s['op_seq'], $s['wc'], $s['makes']], psStages($t, $f['wo']['id'])))
        ->toBe([[1, 10, 'PRS-01', 'DMO001-BLANK'], [2, 20, 'PRS-01', 'DMO001-BEND'], [3, 30, 'WLD-01', null]]);
    expect(psMaterialStages($t, $f['wo']['id']))->toBe(['COIL-9' => 1, 'NUT-9' => 3]);

    // the processes are the release's: nobody adds, changes or takes one away
    $stage = psStages($t, $f['wo']['id'])[0];
    $as = fn (string $sql, array $b) => fn () => asApp($t, $f['mat']['id'], fn (EoraPostgresConnection $db) => $db->statement($sql, $b));
    expect($as('insert into work_order_stages (tenant_id, plant_id, work_order_id, stage_no, routing_operation_id, op_seq, work_center_id)
                select tenant_id, plant_id, work_order_id, 4, routing_operation_id, 40, work_center_id from work_order_stages where id = ?', [$stage['id']]))->toThrow(QueryException::class, 'written by its release');
    expect($as('update work_order_stages set stage_no = 9 where id = ?', [$stage['id']]))->toThrow(QueryException::class, 'permission denied');
    expect($as('delete from work_order_stages where id = ?', [$stage['id']]))->toThrow(QueryException::class, 'permission denied');
})->group('integration', 'production');

it('puts all material on the one process that is counted, and a mapped line on the next counted one', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK', 'isCountPoint' => false], ['stepKey' => 'BEND', 'isCountPoint' => false], ['stepKey' => 'PIERCE']], 'BEND');
    expect(array_map(fn (array $s) => [$s['stage_no'], $s['op_seq'], $s['makes']], psStages($t, $f['wo']['id'])))->toBe([[1, 30, null]]);
    expect(psMaterialStages($t, $f['wo']['id']))->toBe(['COIL-9' => 1, 'NUT-9' => 1]);
})->group('integration', 'production');

it('writes none for one process, or while the switch is off', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'PROG']]);
    expect(psStages($t, $f['wo']['id']))->toBe([])->and(psMaterialStages($t, $f['wo']['id']))->toBe(['COIL-9' => null]);

    $u = TenantFixtures::provision();
    AccessFixtures::roles($u);
    $g = psFixture($this, $u);
    config(['eora.process_stages' => false]);
    $old = psOrder($this, $u, $g);
    expect(psStages($u, $old['id']))->toBe([])->and(psStages($u, $g['wo']['id']))->toHaveCount(3);
})->group('integration', 'production');

it('refuses to release a work order whose first process has no material, and says what to do', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']]);
    rtSwitch($this, $t, 'SUP');
    $map = spa($this)->postJson('/api/v1/planning/bom-routing-maps', ['bomVersionId' => $f['bom']['id'], 'routingVersionId' => $f['rv']['id']])->assertCreated()->json('data');
    $lines = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(fn (object $l) => (array) $l, $db->select(
        'select l.id as "bomLineId", o.id as "routingOperationId" from bom_lines l join routing_operations o on o.routing_version_id = ? and o.op_seq = 20 where l.bom_version_id = ?', [$f['rv']['id'], $f['bom']['id']])));
    spa($this)->putJson("/api/v1/planning/bom-routing-maps/{$map['id']}/lines", ['lines' => $lines], ['If-Match' => '"'.$map['version'].'"'])->assertOk();
    spa($this)->postJson("/api/v1/planning/bom-routing-maps/{$map['id']}/actions/submit")->assertOk();
    psClear();
    rtSwitch($this, $t, 'CSA');
    spa($this)->postJson("/api/v1/planning/bom-routing-maps/{$map['id']}/actions/approve")->assertOk();
    rtSwitch($this, $t, 'PPC');
    $wo = spa($this)->postJson('/api/v1/planning/work-orders', ['plantId' => $f['plant'], 'itemId' => $f['item']['id'], 'qty' => '10', 'dueDate' => rtDayFrom($f['today'], 5), 'reasonCode' => 'NO_MPS_YET'])->assertCreated()->json('data');
    $sent = woAct($this, $wo['id'], 'submit', $wo['version'])->assertOk()->json('data');
    rtSwitch($this, $t, 'CSA');
    $refused = woAct($this, $wo['id'], 'release', $sent['version'])->assertStatus(409)->assertJsonPath('code', 'WO_MASTER_MISSING')->json();
    expect(json_encode($refused))->toContain('Blanking (BLANK) is the first process and uses no material')->and(psStages($t, $wo['id']))->toBe([]);
})->group('integration', 'production');

it('finishes and closes with the switch on a work order released before it, of one or of three processes', function (array $steps) {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, $steps);
    config(['eora.process_stages' => false]);
    $wo = psOrder($this, $t, $f, ['qty' => '100']);
    config(['eora.process_stages' => true]);
    rtSwitch($this, $t, 'MAT');
    psIssue($this, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '50']], 'ps-before-issue', 'wc', $wo['id'])->assertCreated();
    psClear();
    rtSwitch($this, $t, 'PRL');
    $run = spa($this)->postJson('/api/v1/production/runs', ['workOrderId' => $wo['id'], 'workCenterId' => $f['wc']['id']])->assertCreated()->json('data.id');
    // its result is the part itself, as when it was released
    $posted = psPost($this, $run, [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '100'], 'ps-before-post')->assertCreated()->json('data');
    expect(array_sum(psStock($t, 'DMO001')))->toEqual(100)->and($posted['difference'] ?? null)->toBeNull();
    psCloseRun($this, $run);
    rtSwitch($this, $t, 'PPC');
    $now = spa($this)->getJson("/api/v1/planning/work-orders/{$wo['id']}")->assertOk()->json('data');
    expect($now['stages'])->toBe([]);
    woAct($this, $wo['id'], 'close', $now['version'])->assertOk()->assertJsonPath('data.status', 'CLOSED');
})->with([
    'one process' => [[['stepKey' => 'PROG']]],
    'three processes' => [[['stepKey' => 'BLANK'], ['stepKey' => 'BEND'], ['stepKey' => 'PIERCE', 'wc' => 'wc2']]],
])->group('integration', 'production');
