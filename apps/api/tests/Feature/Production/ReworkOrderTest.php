<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A17 PR-1, doc 54, D-165: NG goods to rework are repaired through a rework order and go back to the final QC; who
 * repaired them never releases them.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

/** The QC fixture with a repair area REPAIR-01 and 10 pcs an inspector sent there; ends as QCI. */
function rwFixture(object $test, array $t): array
{
    $f = qcFixture($test, $t);
    $f['repair'] = (string) AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type)
         select tenant_id, plant_id, warehouse_id, 'REPAIR-01', 'Repair area', 'NG_AREA' from locations where id = ? returning id", [$f['ng']])->id);
    $f['sent'] = qcDispose($test, $f['pending'], [
        ['outcome' => 'REWORK', 'qty' => '10', 'reasonCode' => 'BURR'], ['outcome' => 'REJECT', 'qty' => '2', 'reasonCode' => 'CRACK'],
    ], 'rw-qc-0001')->assertCreated()->json('data.documentId');
    $f['rework'] = (string) AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select id from stock_balances where location_id = ? and stock_status = 'REWORK'", [$f['repair']])->id);

    return $f;
}

function rwOrder(object $test, string $line, string $qty, string $key = 'rw-order-0001')
{
    return spa($test)->postJson('/api/v1/production/rework-orders', ['stockLineId' => $line, 'qty' => $qty], ['Idempotency-Key' => $key]);
}

function rwPost(object $test, string $order, array $body, string $key = 'rw-post-0001')
{
    return spa($test)->postJson("/api/v1/production/rework-orders/{$order}/postings", $body, ['Idempotency-Key' => $key]);
}

it('sends rework to the repair area, orders it, posts good and rejected pieces and completes with the last one (W-2..W-5)', function () {
    $f = rwFixture($this, $this->t);
    $year = substr($f['today'], 0, 4);
    $item = $f['item']['id'];
    expect(prStock($this->t, $item))->toBe(['NG-01 / REJECTED' => '5', 'NG-01 / REWORK' => '5', 'QC-01 / PENDING_QC' => '78', 'REPAIR-01 / REWORK' => '10']);
    rwOrder($this, $f['rework'], '1')->assertForbidden(); // an inspector sends goods to rework, but orders no repair

    rtSwitch($this, $this->t, 'RPR');
    rwOrder($this, $f['pending'], '1', 'rw-order-0009')->assertStatus(422)->assertJsonValidationErrors(['stockLineId']);
    rwOrder($this, $f['rework'], '11', 'rw-order-0008')->assertStatus(422)->assertJsonValidationErrors(['qty']);
    $order = rwOrder($this, $f['rework'], '10')->assertCreated()->assertJsonPath('data.code', "RWO-P1-{$year}-0001")->assertJsonPath('data.status', 'OPEN')
        ->assertJsonPath('data.customerReturn', false)->assertJsonPath('data.remainingQty', '10')->json('data.id');
    rwOrder($this, $f['rework'], '10')->assertOk()->assertJsonPath('data.id', $order);
    // what is ordered stays: its disposition is not reversed under the order
    rvRequest($this, $f['sent'], 'rw-rv-0009')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
    // a piece has one rework order at a time
    rwOrder($this, $f['rework'], '1', 'rw-order-0002')->assertStatus(422)->assertJsonValidationErrors(['qty']);

    rwPost($this, $order, [], 'rw-post-0009')->assertStatus(422)->assertJsonValidationErrors(['goodQty']);
    rwPost($this, $order, ['goodQty' => '6', 'rejectQty' => '2'], 'rw-post-0008')->assertStatus(422)->assertJsonValidationErrors(['rejectReasonCode']);
    rwPost($this, $order, ['goodQty' => '1', 'rejectQty' => '1', 'rejectReasonCode' => 'OTHER'], 'rw-post-0007')->assertStatus(422)->assertJsonValidationErrors(['rejectNote']);
    rwPost($this, $order, ['goodQty' => '11'], 'rw-post-0006')->assertStatus(422)->assertJsonValidationErrors(['goodQty']);
    $body = ['goodQty' => '6', 'rejectQty' => '2', 'rejectReasonCode' => 'CRACK'];
    $doc = rwPost($this, $order, $body)->assertCreated()->assertJsonPath('data.docNo', "RWK-P1-{$year}-0001")->json('data.documentId');
    rwPost($this, $order, $body)->assertOk()->assertJsonPath('data.documentId', $doc);
    expect(prStock($this->t, $item))->toBe(['NG-01 / REJECTED' => '7', 'NG-01 / REWORK' => '5', 'QC-01 / PENDING_QC' => '84', 'REPAIR-01 / REWORK' => '2']);
    spa($this)->getJson("/api/v1/production/rework-orders/{$order}")->assertOk()->assertJsonPath('data.status', 'OPEN')->assertJsonPath('data.postedQty', '8')
        ->assertJsonPath('data.remainingQty', '2')->assertJsonPath('data.results.0.goodQty', '6')->assertJsonPath('data.results.0.rejectQty', '2');

    rwPost($this, $order, ['goodQty' => '3'], 'rw-post-0005')->assertStatus(422)->assertJsonValidationErrors(['goodQty']);
    $last = rwPost($this, $order, ['goodQty' => '2'], 'rw-post-0002')->assertCreated()->json('data.documentId');
    rwPost($this, $order, ['goodQty' => '1'], 'rw-post-0003')->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    spa($this)->getJson('/api/v1/query/production.rework_orders')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'COMPLETED')
        ->assertJsonPath('data.0.goodQty', '8')->assertJsonPath('data.0.rejectQty', '2')->assertJsonPath('data.0.remainingQty', '0');

    // a reversed result opens the order again; the goods are back in the repair area
    $rv = rvRequest($this, $last, 'rw-rv-0001')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, $rv, 'rw-rv-0002')->assertCreated();
    spa($this)->getJson("/api/v1/production/rework-orders/{$order}")->assertOk()->assertJsonPath('data.status', 'OPEN')->assertJsonPath('data.remainingQty', '2');
    expect(prStock($this->t, $item)['REPAIR-01 / REWORK'])->toBe('2');
})->group('integration', 'production');

it('lets quality order but not post a repair, and cancels only the rest of an open order (W-1)', function () {
    $f = rwFixture($this, $this->t);
    rtSwitch($this, $this->t, 'QCS');
    $o = rwOrder($this, $f['rework'], '10')->assertCreated()->json('data');
    rwPost($this, $o['id'], ['goodQty' => '1'])->assertForbidden();
    rtSwitch($this, $this->t, 'PRL');
    rwPost($this, $o['id'], ['goodQty' => '4'])->assertCreated();
    $cancel = fn (array $body, int $version) => spa($this)->postJson("/api/v1/production/rework-orders/{$o['id']}/actions/cancel", $body, ['If-Match' => "\"{$version}\""]);
    $cancel([], $o['version'])->assertStatus(422)->assertJsonValidationErrors(['reason']);
    $cancel(['reason' => 'Not worth repairing'], $o['version'] + 5)->assertStatus(412);
    $cancel(['reason' => 'Not worth repairing'], $o['version'])->assertOk()->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.postedQty', '4');
    rwPost($this, $o['id'], ['goodQty' => '1'], 'rw-post-0002')->assertStatus(409);
    rwOrder($this, $f['rework'], '6', 'rw-order-0002')->assertCreated(); // the rest is free for another order

    // another plant, another tenant: not there
    rtSwitch($this, $this->t, 'RPR', ['PLANT', $this->t['plants'][1]]);
    expect(spa($this)->getJson("/api/v1/production/rework-orders/{$o['id']}")->status())->toBeIn([403, 404])
        ->and(spa($this)->getJson('/api/v1/query/production.rework_orders')->assertOk()->json('data'))->toBe([]);
})->group('integration', 'production');

it('keeps repaired goods apart in QC; who repaired the lot never releases it (W-4, W-7)', function () {
    $f = rwFixture($this, $this->t);
    $rpr = rtSwitch($this, $this->t, 'RPR');
    $order = rwOrder($this, $f['rework'], '10')->assertCreated()->json('data.id');
    $repair = rwPost($this, $order, ['goodQty' => '10'])->assertCreated()->json('data.documentId');

    // the repairer, also an inspector: no release of the lot, production goods included; a reject is allowed
    AccessFixtures::grant($this->t, $rpr['id'], 'QCI');
    viFreshLogins($rpr);
    spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
    signIn($this, $rpr, $this->t);
    qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '1']], 'rw-qc-0002')->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');
    qcDispose($this, $f['pending'], [['outcome' => 'REJECT', 'qty' => '1', 'reasonCode' => 'BURR']], 'rw-qc-0003')->assertCreated();

    viFreshLogins($f['qci']);
    spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
    signIn($this, $f['qci'], $this->t);
    // 78 of production and 9 repaired wait together: one decision takes one of them
    spa($this)->getJson("/api/v1/quality/stock-lines/{$f['pending']}/origins")->assertOk()
        ->assertExactJson(['data' => ['customerReturnQty' => '0', 'repairedQty' => '9', 'productionQty' => '78', 'releaseToFg' => false]]);
    qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '10']], 'rw-qc-0004')->assertStatus(422)->assertJsonValidationErrors(['stockLineId']);
    $release = qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '9']], 'rw-qc-0005')->assertCreated()->json('data.documentId');
    $own = qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '78']], 'rw-qc-0006')->assertCreated()->json('data.documentId');
    $marks = fn (string $id) => spa($this)->getJson("/api/v1/query/quality.dispositions?filter[id]={$id}")->assertOk()->json('data.0.fromRepair');
    expect([$marks($release), $marks($own)])->toBe([true, false]);

    // what quality decided or repair moved on is reversed first
    rtSwitch($this, $this->t, 'INV');
    rvRequest($this, $repair, 'rw-rv-0001')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
    rvRequest($this, $f['sent'], 'rw-rv-0002')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
})->group('integration', 'production', 'quality');

it('does not let other goods of the lot stand in for repaired goods in a reversal', function () {
    $f = rwFixture($this, $this->t);
    rtSwitch($this, $this->t, 'RPR');
    $order = rwOrder($this, $f['rework'], '10')->assertCreated()->json('data.id');
    $repair = rwPost($this, $order, ['goodQty' => '10'])->assertCreated()->json('data.documentId');
    viFreshLogins($f['qci']);
    spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
    signIn($this, $f['qci'], $this->t);
    qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '10']], 'rw-qc-0002')->assertCreated();
    // 78 of production still wait on the same line and would cover the 10
    rtSwitch($this, $this->t, 'INV');
    rvRequest($this, $repair, 'rw-rv-0001')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
})->group('integration', 'production');

it('counts the origins right when a repair is reversed after its own goods left (production does not become repaired)', function () {
    $f = rwFixture($this, $this->t);
    $rpr = rtSwitch($this, $this->t, 'RPR');
    $order = rwOrder($this, $f['rework'], '10')->assertCreated()->json('data.id');
    $first = rwPost($this, $order, ['goodQty' => '5'])->assertCreated()->json('data.documentId');
    viFreshLogins($f['qci'], $rpr);
    $as = function (array $user) {
        spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
        signIn($this, $user, $this->t);
    };
    $as($f['qci']);
    qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '5']], 'rw-qc-0002')->assertCreated();
    $as($rpr);
    rwPost($this, $order, ['goodQty' => '5'], 'rw-post-0002')->assertCreated();
    // the second repair covers the first one's reversal: nothing repaired waits any more, 78 of production do
    $rv = rvRequest($this, $first, 'rw-rv-0001')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, $rv, 'rw-rv-0002')->assertCreated();
    $line = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        'select trim_scale(b.qty)::text as qty, trim_scale(p.balance)::text as balance, trim_scale(p.repaired)::text as repaired
           from stock_balances b, eora_stock_pools(b.location_id, b.item_id, b.lot_id, b.stock_status) p where b.id = ?', [$f['pending']]));
    expect((array) $line)->toBe(['qty' => '78', 'balance' => '78', 'repaired' => '0']);
})->group('integration', 'production');

it('holds the rework rules in the database', function () {
    $f = rwFixture($this, $this->t);
    $rpr = rtSwitch($this, $this->t, 'RPR');
    $order = rwOrder($this, $f['rework'], '4')->assertCreated()->json('data.id');
    $refused = function (string $user, string $sql, array $bind, string $state) {
        try {
            asApp($this->t, $user, fn (EoraPostgresConnection $db) => $db->statement($sql, $bind));
            $this->fail('accepted: '.$sql);
        } catch (QueryException $e) {
            expect($e->getCode())->toBe($state);
        }
    };
    $insert = "insert into rework_orders (tenant_id, plant_id, rwo_no, item_id, lot_id, location_id, qty, customer_return, status)
               select tenant_id, plant_id, 'RWO-P1-2026-9999', item_id, lot_id, location_id, ?, ?, 'OPEN' from rework_orders where id = ?";
    $refused((string) $rpr['id'], $insert, ['7', 'false', $order], '23514');
    $refused((string) $rpr['id'], $insert, ['1', 'true', $order], '23514'); // nothing there came back from the customer
    $refused((string) $f['qci']['id'], $insert, ['1', 'false', $order], '42501');
    $refused((string) $rpr['id'], "update rework_orders set status = 'COMPLETED' where id = ?", [$order], '23514');
    $refused((string) $rpr['id'], 'update rework_orders set qty = 1 where id = ?', [$order], '23514');
    $refused((string) $rpr['id'], 'delete from rework_orders where id = ?', [$order], '42501');
    $refused((string) $rpr['id'], 'insert into repaired_stock_documents (tenant_id, document_id) select tenant_id, id from inventory_documents where id = ?', [$f['sent']], '23514');
})->group('integration', 'production');

it('gives repaired goods their origin back when an adjustment of them is reversed', function () {
    $f = rwFixture($this, $this->t);
    rtSwitch($this, $this->t, 'RPR');
    $order = rwOrder($this, $f['rework'], '10')->assertCreated()->json('data.id');
    $repair = rwPost($this, $order, ['goodQty' => '10'])->assertCreated()->json('data.documentId');
    $repaired = fn () => (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        'select trim_scale(p.repaired)::text as r from stock_balances b, eora_stock_pools(b.location_id, b.item_id, b.lot_id, b.stock_status) p where b.id = ?', [$f['pending']]))->r;
    expect($repaired())->toBe('10');
    // 78 of production and 10 repaired: 80 taken off leave 8, all of them repaired
    rtSwitch($this, $this->t, 'INV');
    $line = (array) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        'select plant_id as "plantId", item_id as "itemId", lot_id as "lotId", location_id as "locationId" from stock_balances where id = ?', [$f['pending']]));
    $adjustment = spa($this)->postJson('/api/v1/inventory/adjustments', $line + ['stockStatus' => 'PENDING_QC', 'direction' => 'MINUS', 'qty' => '80', 'reasonCode' => 'DAMAGE'],
        ['Idempotency-Key' => 'rw-adj-0001'])->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    spa($this)->postJson("/api/v1/inventory/adjustments/{$adjustment}/approve", [], ['Idempotency-Key' => 'rw-adj-0002'])->assertCreated();
    expect($repaired())->toBe('8');
    viFreshLogins();
    rtSwitch($this, $this->t, 'INV');
    $rv = rvRequest($this, $adjustment, 'rw-adj-0003')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, $rv, 'rw-adj-0004')->assertCreated();
    expect($repaired())->toBe('10');
    // so the repair itself can be reversed again
    rtSwitch($this, $this->t, 'INV');
    rvRequest($this, $repair, 'rw-adj-0005')->assertCreated();
})->group('integration', 'production');
