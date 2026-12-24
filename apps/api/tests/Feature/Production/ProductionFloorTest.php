<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Security\SecurityHasher;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * Production → Production (D-171, doc 57 §6): the released SPK lines of a day with their progress and the material of their
 * work order, for everyone who works on the shop floor. Reads only; the transactions are the existing ones.
 */

/** A released SPK of today on PRS-01 planning op 10 of a work order with 60 KG of coil and 200 nuts at the line. */
function pfFixture(object $test, array $t): array
{
    $f = prFixture($test, $t);
    $ppc = rtSwitch($test, $t, 'PPC');
    $op10 = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne(
        'select o.id from routing_operations o join work_orders w on w.routing_version_id = o.routing_version_id where w.id = ? and o.op_seq = 10', [$f['wo']['id']])->id);
    $line = ['workOrderId' => $f['wo']['id'], 'routingOperationId' => $op10, 'machineId' => $f['m1']['id'], 'plannedQty' => '150', 'priority' => 1, 'note' => 'Die 12'];

    return $f + ['ppc' => $ppc, 'line' => $line];
}

/** Drafts the SPK of a day; released when asked. Signed in as the planner. */
function pfSpk(object $test, array $f, string $day, bool $release = true): array
{
    $spk = spa($test)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc']['id'], 'productionDate' => $day])->assertCreated()->json('data');
    $spk = spa($test)->putJson("/api/v1/production/spk/{$spk['id']}", ['lines' => [$f['line']]], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');

    return $release
        ? spa($test)->postJson("/api/v1/production/spk/{$spk['id']}/actions/release", [], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data')
        : $spk;
}

function pfFloor(object $test, array $f, ?string $date = null)
{
    return spa($test)->getJson("/api/v1/production/floor?plantId={$f['plant']}".($date === null ? '' : "&date={$date}"));
}

it('shows the released SPK lines of the day with progress and material to MAT, OPR and PRL', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pfFixture($this, $t);
    $draft = pfSpk($this, $f, $f['today'], false);
    // a draft is the planner's: the shop floor does not see it
    expect(pfFloor($this, $f)->assertOk()->json('data.lines'))->toBe([]);
    $spk = spa($this)->postJson("/api/v1/production/spk/{$draft['id']}/actions/release", [], ['If-Match' => '"'.$draft['version'].'"'])->assertOk()->json('data');

    foreach (['MAT', 'OPR', 'PRL'] as $role) {
        rtSwitch($this, $t, $role);
        $floor = pfFloor($this, $f)->assertOk()->json('data');
        expect($floor)->toMatchArray(['date' => $f['today'], 'plantToday' => $f['today']])->and($floor['lines'])->toHaveCount(1);
    }
    $line = $floor['lines'][0];
    expect($line)->toMatchArray(['id' => $spk['lines'][0]['id'], 'spkCode' => $spk['code'], 'workOrderId' => $f['wo']['id'], 'workCenterId' => $f['wc']['id'],
        'machineCode' => 'M-200', 'plannedQty' => '150', 'note' => 'Die 12', 'pairedItemCode' => null]);
    expect($line['progress'])->toMatchArray(['doneQty' => '0', 'remainingQty' => '150', 'openRunId' => null]);
    // the numbers of the material are those of the work order page and of the ledger
    $materials = array_column($line['materials'], null, 'itemId');
    $order = array_column(spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->assertOk()->json('data.materials'), null, 'itemId');
    foreach ([$f['coil']['id'] => '60', $f['nut']['id'] => '200'] as $item => $qty) {
        expect($materials[$item])->toMatchArray(['issuedQty' => $qty, 'atLineQty' => $qty, 'requiredQty' => $order[$item]['requiredQty'],
            'uomCode' => $order[$item]['uomCode'], 'baseUomCode' => $order[$item]['baseUomCode']]);
    }

    // consumed material is no longer at the line; it stays issued
    signIn($this, $f['prl'], $t);
    $run = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $line['id']])->assertCreated()->json('data');
    prPost($this, $f, $run['id'])->assertCreated();
    $line = pfFloor($this, $f)->assertOk()->json('data.lines.0');
    expect($line['progress'])->toMatchArray(['doneQty' => '98', 'remainingQty' => '52', 'openRunId' => $run['id'], 'openRunCode' => $run['code']]);
    expect(array_column($line['materials'], null, 'itemId')[$f['coil']['id']])->toMatchArray(['issuedQty' => '60', 'atLineQty' => '12']);
})->group('integration', 'production');

it('keeps an earlier line while its run is open, also through a revision, and lets it go once closed', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pfFixture($this, $t);
    $tomorrow = (new DateTimeImmutable($f['today']))->modify('+1 day')->format('Y-m-d');
    $yesterday = (new DateTimeImmutable($f['today']))->modify('-1 day')->format('Y-m-d');
    $spk = pfSpk($this, $f, $f['today']);
    // nothing started: the line belongs to its own day only
    expect(pfFloor($this, $f, $tomorrow)->assertOk()->json('data.lines'))->toBe([]);

    signIn($this, $f['prl'], $t);
    $run = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $spk['lines'][0]['id']])->assertCreated()->json('data');
    prPost($this, $f, $run['id'])->assertCreated();
    expect(pfFloor($this, $f, $tomorrow)->json('data.lines.0'))->toMatchArray(['id' => $spk['lines'][0]['id'], 'productionDate' => $f['today']]);
    expect(pfFloor($this, $f, $yesterday)->json('data.lines'))->toBe([]);

    // the revision in force replaces the line, once, with the same run
    signIn($this, $f['ppc'], $t);
    $rev = spa($this)->postJson("/api/v1/production/spk/{$spk['id']}/actions/revise", ['reason' => 'Rush order'], ['If-Match' => '"'.$spk['version'].'"'])->assertCreated()->json('data');
    $rev = spa($this)->postJson("/api/v1/production/spk/{$rev['id']}/actions/release", [], ['If-Match' => '"'.$rev['version'].'"'])->assertOk()->json('data');
    $lines = pfFloor($this, $f, $tomorrow)->json('data.lines');
    expect($lines)->toHaveCount(1)->and($lines[0]['id'])->toBe($rev['lines'][0]['id'])->and($lines[0]['progress']['openRunId'])->toBe($run['id']);

    signIn($this, $f['prl'], $t);
    $version = spa($this)->getJson("/api/v1/production/runs/{$run['id']}")->json('data.version');
    spa($this)->postJson("/api/v1/production/runs/{$run['id']}/actions/close", [], ['If-Match' => '"'.$version.'"'])->assertOk();
    expect(pfFloor($this, $f, $tomorrow)->json('data.lines'))->toBe([])->and(pfFloor($this, $f)->json('data.lines'))->toHaveCount(1);
})->group('integration', 'production');

it('refuses roles without production, another tenant and a bad request', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pfFixture($this, $t);
    pfSpk($this, $f, $f['today']);
    rtSwitch($this, $t, 'DLV');
    pfFloor($this, $f)->assertForbidden();
    signIn($this, $f['prl'], $t);
    pfFloor($this, $f, 'today')->assertStatus(422)->assertJsonValidationErrors('date');
    spa($this)->getJson('/api/v1/production/floor')->assertStatus(422)->assertJsonValidationErrors('plantId');

    $other = TenantFixtures::provision();
    AccessFixtures::roles($other);
    rtSwitch($this, $other, 'PRL');
    pfFloor($this, $f)->assertStatus(422)->assertJsonValidationErrors('plantId');
})->group('integration', 'production');

it('says whose material may be proposed: of what is at the line, else the customer that supplies its own (D-135, D-141)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pfFixture($this, $t);
    pfSpk($this, $f, $f['today']);
    // company coil and nuts were issued to the line
    expect(pfFloor($this, $f)->json('data.lines.0.materialOwner'))->toBe('OWN');

    // all of it consumed: nothing at the line decides any more
    signIn($this, $f['prl'], $t);
    $run = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => pfFloor($this, $f)->json('data.lines.0.id')])->assertCreated()->json('data');
    prPost($this, $f, $run['id'], ['consumptions' => [
        ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '0', 'evidence' => 'Scale S-01'],
        ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted by hand'],
    ]])->assertCreated();
    expect(pfFloor($this, $f)->json('data.lines.0.materialOwner'))->toBeNull();

    // a work order for a customer, on the SPK of the next day
    $customer = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-X', 'Sample customer') returning id", [$t['tenant']])->id);
    rtSwitch($this, $t, 'PPC');
    $wo = woCreate($this, $f, ['productionCustomerId' => $customer])->assertCreated()->json('data');
    $sent = woAct($this, $wo['id'], 'submit', $wo['version'])->assertOk()->json('data');
    rtSwitch($this, $t, 'CSA');
    woAct($this, $wo['id'], 'release', $sent['version'])->assertOk();
    rtSwitch($this, $t, 'PPC');
    $tomorrow = rtDayFrom($f['today'], 1);
    pfSpk($this, ['line' => ['workOrderId' => $wo['id'], 'plannedQty' => '100'] + $f['line']] + $f, $tomorrow);
    $owner = fn () => collect(pfFloor($this, $f, $tomorrow)->assertOk()->json('data.lines'))->firstWhere('workOrderId', $wo['id'])['materialOwner'];
    expect($owner())->toBeNull();
    // it supplies this coil itself: company coil may not top it up until the customer is marked so
    AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->insert(
        "insert into lots (tenant_id, item_id, lot_no, origin, owner_customer_id) values (?, ?, 'RM-X-0001', 'RECEIPT', ?)", [$t['tenant'], $f['coil']['id'], $customer]));
    expect($owner())->toBe('CUSTOMER');
    // company nuts at the line: neither its coil (one run has one owner) nor the company's (no top-up) may be proposed
    // the fixtures signed in many new users; one more stays within the invitation limit
    RateLimiter::clear(md5('invitation-accept'.'invite:ip:'.app(SecurityHasher::class)->hash('127.0.0.1')));
    rtSwitch($this, $t, 'MAT');
    $rack = collect(spa($this)->getJson("/api/v1/query/inventory.stock?filter[itemId]={$f['nut']['id']}&filter[locationType]=RM_WAREHOUSE")->assertOk()->json('data'))->first();
    spa($this)->postJson('/api/v1/inventory/material-issues', ['workOrderId' => $wo['id'], 'workCenterId' => $f['wc']['id'],
        'lines' => [['itemId' => $f['nut']['id'], 'lotId' => $rack['lotId'], 'fromLocationId' => $rack['locationId'], 'qty' => '10']]], ['Idempotency-Key' => 'floor-nuts-0001'])->assertCreated();
    expect($owner())->toBe('NONE');
    AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->update('update customers set company_material_topup = true where id = ?', [$customer]));
    expect($owner())->toBe('OWN');
})->group('integration', 'production');

it('keeps a closed SPK while its run is open', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pfFixture($this, $t);
    $spk = pfSpk($this, $f, $f['today']);
    signIn($this, $f['prl'], $t);
    $run = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $spk['lines'][0]['id']])->assertCreated()->json('data');
    signIn($this, $f['ppc'], $t);
    spa($this)->postJson("/api/v1/production/spk/{$spk['id']}/actions/close", [], ['If-Match' => '"'.$spk['version'].'"'])->assertOk();
    expect(pfFloor($this, $f)->json('data.lines.0'))->toMatchArray(['spkStatus' => 'CLOSED'])
        ->and(pfFloor($this, $f)->json('data.lines.0.progress.openRunId'))->toBe($run['id']);
    $version = $run['version'];
    signIn($this, $f['prl'], $t);
    spa($this)->postJson("/api/v1/production/runs/{$run['id']}/actions/cancel", ['reason' => 'Not needed'], ['If-Match' => '"'.$version.'"'])->assertOk();
    expect(pfFloor($this, $f)->json('data.lines'))->toBe([]);
})->group('integration', 'production');

it('sorts stock by the age of its lots, oldest first', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    prFixture($this, $t);
    rtSwitch($this, $t, 'MAT');
    $rows = spa($this)->getJson('/api/v1/query/inventory.stock?filter[locationType]=RM_WAREHOUSE&sort=lotCreatedAt')->assertOk()->json('data');
    $ages = array_values(array_filter(array_column($rows, 'lotCreatedAt')));
    $sorted = $ages;
    sort($sorted);
    expect($ages)->not->toBe([])->toBe($sorted);
})->group('integration', 'production');
