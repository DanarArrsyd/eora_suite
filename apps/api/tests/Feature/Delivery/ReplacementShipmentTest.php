<?php

declare(strict_types=1);

use App\Modules\Planning\Mps\MpsInputs;
use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A10 PR-2 (doc 45 §3.3, §3.4a, D-152): goods that replace what a customer sent back. crShipped shipped 100 PCS to OEM-A;
 * five of lot A come back, and five of lot B (50 free in FG-02) replace them — never on a schedule line.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

/** crShipped with five returned; ends signed in as delivery. @return array<string, mixed> */
function rpFixture(object $test, array $t): array
{
    $f = crShipped($test, $t);
    $return = crReturn($test, $f)->assertCreated()->json('data.documentId');

    return $f + ['return' => $return, 'obligation' => spa($test)->getJson("/api/v1/delivery/customer-returns/{$return}")->json('data.obligation.id'),
        'free' => ($f['line'])($f['lots'][1], 'UNRESTRICTED')];
}

function rpAllocate(object $test, array $f, string $qty, string $key)
{
    return spa($test)->postJson('/api/v1/delivery/allocations', ['replacementObligationId' => $f['obligation'], 'lines' => [['stockLineId' => $f['free'], 'qty' => $qty]]],
        ['Idempotency-Key' => $key]);
}

function rpRead(object $test, array $f): array
{
    return spa($test)->getJson("/api/v1/delivery/replacement-obligations/{$f['obligation']}")->assertOk()->json('data');
}

function rpPick(object $test, array $f, string $qty, string $key)
{
    return spa($test)->postJson('/api/v1/delivery/picks', ['plantId' => $f['plant'], 'lines' => [['allocationId' => rpRead($test, $f)['allocations'][0]['id'], 'qty' => $qty]]],
        ['Idempotency-Key' => $key]);
}

function rpShip(object $test, array $f, string $qty, string $key)
{
    return shShip($test, $f, [['replacementObligationId' => $f['obligation'], 'stockLineId' => $f['stgB'], 'qty' => $qty]], [], $key);
}

it('acceptance 4: replaced by 3 then 2 — partially replaced, replaced; never more than owed, no schedule line changes; a reversal reopens it', function () {
    $f = rpFixture($this, $this->t);
    $lines = fn () => AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => array_map(static fn ($r) => (array) $r, $db->select(
        'select s.id, s.status, eora_schedule_line_committed(s.tenant_id, s.id)::numeric::text as committed from delivery_schedule_lines s order by s.id')));
    $before = $lines();

    $proposal = spa($this)->getJson("/api/v1/delivery/replacement-obligations/{$f['obligation']}/proposal")->assertOk()->json('data');
    expect($proposal['toAllocate'])->toBe('5')->and($proposal['lines'][0]['stockLineId'])->toBe($f['free'])->and($proposal['lines'][0]['proposedQty'])->toBe('5');
    rpAllocate($this, $f, '6', 'rp-alloc-0001')->assertStatus(409)->assertJsonPath('code', 'OVER_ALLOCATION');
    // one demand, never both
    spa($this)->postJson('/api/v1/delivery/allocations', ['scheduleLineId' => $f['line2'], 'replacementObligationId' => $f['obligation'], 'lines' => [['stockLineId' => $f['free'], 'qty' => '1']]],
        ['Idempotency-Key' => 'rp-alloc-0002'])->assertStatus(422);
    rpAllocate($this, $f, '5', 'rp-alloc-0003')->assertCreated();
    rpAllocate($this, $f, '5', 'rp-alloc-0003')->assertOk();
    rpAllocate($this, $f, '1', 'rp-alloc-0004')->assertStatus(409);

    signIn($this, $f['fgw'], $this->t);
    rpPick($this, $f, '3', 'rp-pick-0001')->assertCreated();
    expect(rpRead($this, $f))->toMatchArray(['allocatedQty' => '2', 'stagedQty' => '3', 'deliveredQty' => '0', 'toAllocateQty' => '0', 'status' => 'OPEN']);
    $staged = spa($this)->getJson("/api/v1/delivery/staged-replacements?plantId={$f['plant']}&customerId={$f['customer']}")->assertOk()->json('data');
    expect($staged)->toHaveCount(1)->and($staged[0])->toMatchArray(['replacementObligationId' => $f['obligation'], 'stagedQty' => '3', 'outstandingQty' => '5', 'stockLineId' => $f['stgB']]);

    // the staged lot is shared with a schedule line of 30: each takes only what was picked for it, in a shipment of its own
    rpShip($this, $f, '4', 'rp-ship-0001')->assertStatus(422)->assertJsonValidationErrors(['lines.0.qty']);
    shShip($this, $f, [['replacementObligationId' => $f['obligation'], 'stockLineId' => $f['stgB'], 'qty' => '3'], ['scheduleLineId' => $f['line2'], 'stockLineId' => $f['stgB'], 'qty' => '30']],
        [], 'rp-ship-0002')->assertStatus(422);
    $first = rpShip($this, $f, '3', 'rp-ship-0003')->assertCreated()->json('data.documentId');
    expect(rpRead($this, $f))->toMatchArray(['status' => 'PARTIALLY_REPLACED', 'deliveredQty' => '3', 'allocatedQty' => '2']);
    rpPick($this, $f, '2', 'rp-pick-0002')->assertCreated();
    $second = rpShip($this, $f, '2', 'rp-ship-0004')->assertCreated()->json('data.documentId');
    expect(rpRead($this, $f))->toMatchArray(['status' => 'REPLACED', 'deliveredQty' => '5'])->and($lines())->toBe($before);
    spa($this)->getJson("/api/v1/query/delivery.shipments?filter[id]={$second}")->assertOk()->assertJsonPath('data.0.replacement', true)->assertJsonPath('data.0.lines', 1);
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => array_column(array_map(static fn ($r) => (array) $r,
        $db->select('select distinct movement_code from inventory_movements where document_id = any(?::uuid[])', ['{'.$first.','.$second.'}'])), 'movement_code')))->toBe(['SHIP_REPLACEMENT']);

    // §3.4a: the return waits for its replacement; reversing the replacement shipment opens what it replaced again
    rtSwitch($this, $this->t, 'INV');
    spa($this)->postJson('/api/v1/inventory/reversals', ['documentId' => $f['return'], 'reason' => 'Entered twice'], ['Idempotency-Key' => 'rp-rev-0001'])
        ->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
    $undo = spa($this)->postJson('/api/v1/inventory/reversals', ['documentId' => $second, 'reason' => 'Wrong truck'], ['Idempotency-Key' => 'rp-rev-0002'])->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    spa($this)->postJson("/api/v1/inventory/reversals/{$undo}/approve", [], ['Idempotency-Key' => 'rp-rev-0003'])->assertCreated();
    expect(rpRead($this, $f))->toMatchArray(['status' => 'PARTIALLY_REPLACED', 'deliveredQty' => '3', 'stagedQty' => '2'])->and($lines())->toBe($before);

    // the lot trace names the return it replaced instead of an order
    $lot = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne('select lot_no from lots where id = ?', [$f['lots'][1]])->lot_no);
    $shipments = collect(spa($this)->getJson("/api/v1/traceability/lot-trace?q={$lot}&direction=backward")->assertOk()->json('data.nodes'))->pluck('shipments')->flatten(1)->filter(fn ($s) => $s['replacesReturn'] !== null);
    expect($shipments)->toHaveCount(2)->and($shipments->first()['soNo'])->toBeNull()->and($shipments->first()['customerCode'])->toBe('OEM-A');
})->group('integration', 'delivery');

it('a cancellation and an allocation exclude each other, and a return with goods under way is not reversed', function () {
    $f = rpFixture($this, $this->t);
    $allocation = rpAllocate($this, $f, '5', 'rp-alloc-0001')->assertCreated()->json('data.allocationIds.0');
    $version = fn () => spa($this)->getJson("/api/v1/delivery/customer-returns/{$f['return']}")->json('data.obligation.version');
    $ask = fn () => spa($this)->postJson("/api/v1/delivery/replacement-obligations/{$f['obligation']}/actions/request-cancel", ['reason' => 'Credit note instead'], ['If-Match' => '"'.$version().'"']);
    $ask()->assertStatus(409);

    rtSwitch($this, $this->t, 'INV');
    $undo = fn (string $key) => spa($this)->postJson('/api/v1/inventory/reversals', ['documentId' => $f['return'], 'reason' => 'Entered twice'], ['Idempotency-Key' => $key]);
    $undo('rp-rev-0001')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');

    // picked and put back, then released: nothing is held for it any more
    signIn($this, $f['fgw'], $this->t);
    rpPick($this, $f, '2', 'rp-pick-0001')->assertCreated();
    spa($this)->postJson('/api/v1/delivery/unpicks', ['plantId' => $f['plant'], 'lines' => [['replacementObligationId' => $f['obligation'], 'stockLineId' => $f['stgB'], 'qty' => '2']]],
        ['Idempotency-Key' => 'rp-unpick-0001'])->assertCreated();
    signIn($this, $f['dlv'], $this->t);
    $left = rpRead($this, $f);
    expect($left)->toMatchArray(['allocatedQty' => '3', 'stagedQty' => '0', 'toAllocateQty' => '2'])->and($left['allocations'][0]['id'])->not->toBe($allocation);
    spa($this)->postJson("/api/v1/delivery/allocations/{$left['allocations'][0]['id']}/release", ['reason' => 'Customer takes a credit note'])->assertNoContent();

    $ask()->assertOk();
    rpAllocate($this, $f, '1', 'rp-alloc-0002')->assertStatus(409)->assertJsonPath('title', 'Cancellation asked');
})->group('integration', 'delivery');

it('the database holds it too: no allocation beyond what is owed or to a closed obligation, no status without a shipment', function () {
    $f = rpFixture($this, $this->t);
    $refused = function (string $sql, array $bindings) use ($f) {
        try {
            asApp($this->t, (string) $f['dlv']['id'], fn (EoraPostgresConnection $db) => $db->statement($sql, $bindings) && $db->statement('set constraints all immediate'));
            $this->fail('accepted: '.$sql);
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23514');
        }
    };
    $insert = "insert into stock_allocations (tenant_id, balance_id, demand_type, demand_id, qty) values ((select c.tenant from ctx_api.context() c), ?, 'REPLACEMENT', ?, ?)";
    $refused($insert, [$f['free'], $f['obligation'], '6']);
    $refused($insert, [$f['free'], $f['schedule'], '1']); // not an obligation
    $refused("update replacement_obligations set status = 'REPLACED' where id = ?", [$f['obligation']]);
    $refused("update replacement_obligations set status = 'PARTIALLY_REPLACED' where id = ?", [$f['obligation']]);
    $refused("update replacement_obligations set status = 'VOIDED' where id = ?", [$f['obligation']]);
})->group('integration', 'delivery');

it('FG held for a return due beyond the horizon is no supply of the MPS, staged as when allocated', function () {
    $f = rpFixture($this, $this->t);
    $version = spa($this)->getJson("/api/v1/delivery/customer-returns/{$f['return']}")->json('data.obligation.version');
    spa($this)->patchJson("/api/v1/delivery/replacement-obligations/{$f['obligation']}", ['needDate' => rtDayFrom($f['today'], 120)], ['If-Match' => '"'.$version.'"'])->assertOk();
    $monday = date('Y-m-d', strtotime('monday this week', strtotime($f['today'])));
    $held = fn () => (float) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => app(MpsInputs::class)->load($db, $f['plant'], $monday, 12)->items[$f['item']['id']]->outOfScope);
    $none = $held();
    rpAllocate($this, $f, '5', 'rp-alloc-0001')->assertCreated();
    expect($held())->toBe($none + 5);
    signIn($this, $f['fgw'], $this->t);
    rpPick($this, $f, '5', 'rp-pick-0001')->assertCreated();
    expect($held())->toBe($none + 5);
    rpShip($this, $f, '5', 'rp-ship-0001')->assertCreated();
    expect($held())->toBe($none);
})->group('integration', 'delivery', 'planning');

it('D-135: a customer-owned lot replaces only for its owner, in the proposal, the allocation and the database', function () {
    $f = rpFixture($this, $this->t);
    // two FG lots found at stock-taking: one of OEM-A (who is owed), one of another customer
    ['mine' => $mine, 'other' => $other] = AccessFixtures::run($this->t, function (EoraPostgresConnection $db) use ($f) {
        $lot = fn (string $no, string $owner) => (string) $db->selectOne(
            "insert into lots (tenant_id, item_id, lot_no, origin, owner_customer_id) values (?, ?, ?, 'RECEIPT', ?) returning id", [$this->t['tenant'], $f['item']['id'], $no, $owner])->id;
        $x = (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-X', 'Customer X') returning id", [$this->t['tenant']])->id;
        $db->statement("insert into locations (tenant_id, plant_id, code, name, location_type) select ?, ?, 'V-ADJ', 'Adjustment', 'V_ADJUSTMENT'
                         where not exists (select 1 from locations where plant_id = ? and location_type = 'V_ADJUSTMENT')", [$this->t['tenant'], $f['plant'], $f['plant']]);

        return ['mine' => $lot('FG-MINE', $f['customer']), 'other' => $lot('FG-OTHER', $x)];
    });
    $line = [];
    foreach ([$mine, $other] as $i => $lot) {
        rtSwitch($this, $this->t, 'INV');
        $ask = adRequest($this, $f + ['rm1' => null], ['itemId' => $f['item']['id'], 'lotId' => $lot, 'locationId' => $f['fg1'], 'stockStatus' => 'UNRESTRICTED', 'direction' => 'PLUS', 'qty' => '5',
            'reasonCode' => 'FOUND', 'note' => 'Found at stock-taking'], "rp-adj-000{$i}")->assertCreated()->json('data.documentId');
        rtSwitch($this, $this->t, 'CSA');
        adApprove($this, $ask, "rp-adj-ok-{$i}")->assertCreated();
        $line[] = ($f['line'])($lot, 'UNRESTRICTED');
    }
    signIn($this, $f['dlv'], $this->t);
    $proposed = array_column(spa($this)->getJson("/api/v1/delivery/replacement-obligations/{$f['obligation']}/proposal")->assertOk()->json('data.lines'), 'stockLineId');
    expect($proposed)->toContain($line[0])->not->toContain($line[1]);
    rpAllocate($this, ['free' => $line[1]] + $f, '1', 'rp-own-0001')->assertStatus(422)->assertJsonValidationErrors(['lines.0.stockLineId']);
    try {
        asApp($this->t, (string) $f['dlv']['id'], fn (EoraPostgresConnection $db) => $db->insert(
            "insert into stock_allocations (tenant_id, balance_id, demand_type, demand_id, qty) values (?, ?, 'REPLACEMENT', ?, 1)", [$this->t['tenant'], $line[1], $f['obligation']]));
        $this->fail('allocated another customer\'s goods');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514')->and($e->getMessage())->toContain('owner customer');
    }
    rpAllocate($this, ['free' => $line[0]] + $f, '1', 'rp-own-0002')->assertCreated();
})->group('integration', 'delivery');

it('a reversed pick gives the goods back; a put-back is not undone into an obligation whose cancellation is asked', function () {
    $f = rpFixture($this, $this->t);
    rpAllocate($this, $f, '5', 'rp-alloc-0001')->assertCreated();
    signIn($this, $f['fgw'], $this->t);
    $pick = rpPick($this, $f, '2', 'rp-pick-0001')->assertCreated()->json('data.documentId');
    rpPick($this, $f, '3', 'rp-pick-0002')->assertCreated();
    $back = spa($this)->postJson('/api/v1/delivery/unpicks', ['plantId' => $f['plant'], 'lines' => [['replacementObligationId' => $f['obligation'], 'stockLineId' => $f['stgB'], 'qty' => '3']]],
        ['Idempotency-Key' => 'rp-unpick-0001'])->assertCreated()->json('data.documentId');
    $ids = [];
    rtSwitch($this, $this->t, 'INV');
    foreach ([$pick, $back] as $i => $document) {
        $ids[] = spa($this)->postJson('/api/v1/inventory/reversals', ['documentId' => $document, 'reason' => 'Wrong lot'], ['Idempotency-Key' => "rp-rev-000{$i}"])->assertCreated()->json('data.documentId');
    }
    rtSwitch($this, $this->t, 'CSA');
    spa($this)->postJson("/api/v1/inventory/reversals/{$ids[0]}/approve", [], ['Idempotency-Key' => 'rp-rev-ok-0'])->assertCreated();
    signIn($this, $f['dlv'], $this->t);
    expect(rpRead($this, $f))->toMatchArray(['stagedQty' => '0', 'allocatedQty' => '0', 'toAllocateQty' => '5', 'status' => 'OPEN']);
    $o = spa($this)->getJson("/api/v1/delivery/customer-returns/{$f['return']}")->json('data.obligation');
    spa($this)->postJson("/api/v1/delivery/replacement-obligations/{$o['id']}/actions/request-cancel", ['reason' => 'Credit note instead'], ['If-Match' => '"'.$o['version'].'"'])->assertOk();
    rtSwitch($this, $this->t, 'CSA');
    spa($this)->postJson("/api/v1/inventory/reversals/{$ids[1]}/approve", [], ['Idempotency-Key' => 'rp-rev-ok-1'])
        ->assertStatus(422)->assertJsonPath('code', 'POSTING_REFUSED');
})->group('integration', 'delivery');
