<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Security\SecurityHasher;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\AccessFixtures;

/* Delivery tests (M4): received FG, a confirmed order of the item with one firm schedule line, staging. */

/**
 * fgFixture with both lots received (FG-01: 90 of lot A, FG-02: 90 of lot B), a confirmed order of the item for 100 on
 * one firm schedule line and a staging location. Ends signed in as delivery (DLV).
 *
 * @return array<string, mixed>
 */
function dlFixture(object $test, array $t): array
{
    $f = fgFixture($test, $t);
    [$a, $b] = $f['lots'];
    fgReceive($test, $f, [['stockLineId' => ($f['line'])($a), 'qty' => '90']], ['locationId' => $f['fg1']], 'dl-fgr-0001')->assertCreated();
    fgReceive($test, $f, [['stockLineId' => ($f['line'])($b), 'qty' => '90']], ['locationId' => $f['fg2']], 'dl-fgr-0002')->assertCreated();
    ['part' => $part, 'staging' => $staging, 'customer' => $customer] = AccessFixtures::run($t, function (EoraPostgresConnection $db) use ($t, $f) {
        $customer = (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-A', 'Customer OEM-A') returning id", [$t['tenant']])->id;
        $wh = (string) $db->selectOne("select id from warehouses where plant_id = ? and code = 'RM'", [$f['plant']])->id;

        return [
            'part' => (string) $db->selectOne("insert into customer_items (tenant_id, customer_id, item_id, customer_part_no, effective_from) values (?, ?, ?, 'A-100', '2026-01-01') returning id",
                [$t['tenant'], $customer, $f['item']['id']])->id,
            'staging' => (string) $db->selectOne("insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type) values (?, ?, ?, 'STG-01', 'Staging', 'STAGING') returning id",
                [$t['tenant'], $f['plant'], $wh])->id,
            'customer' => $customer,
        ];
    });
    // the planner reads demand; delivery enters and confirms it (D-127)
    $ppc = rtSwitch($test, $t, 'PPC');
    $dlv = rtSwitch($test, $t, 'DLV');
    $so = spa($test)->postJson('/api/v1/demand/sales-orders', ['plantId' => $f['plant'], 'customerId' => $customer])->assertCreated()->json('data');
    $filled = spa($test)->json('PUT', "/api/v1/demand/sales-orders/{$so['id']}/lines", ['lines' => [[
        'customerItemId' => $part, 'customerPoNo' => 'PO-1', 'customerPoLine' => '10',
        'schedules' => [['requirementDate' => date('Y-m-d', strtotime($f['today'].' +3 days')), 'qty' => '100']],
    ]]], ['If-Match' => '"'.$so['version'].'"'])->assertOk()->json('data');
    $confirmed = spa($test)->json('POST', "/api/v1/demand/sales-orders/{$so['id']}/actions/confirm", [], ['If-Match' => '"'.$filled['version'].'"'])->assertOk()->json('data');

    // the delivery keys win over earlier fixtures' keys of the same name (an earlier fixture has its own customer)
    return ['so' => $confirmed, 'schedule' => $confirmed['lines'][0]['schedules'][0]['id'], 'staging' => $staging, 'customer' => $customer, 'dlv' => $dlv, 'ppc' => $ppc, 'part' => $part] + $f;
}

function dlAllocate(object $test, array $f, array $lines, string $key = 'dl-alloc-0001')
{
    return spa($test)->postJson('/api/v1/delivery/allocations', ['scheduleLineId' => $f['schedule'], 'lines' => $lines], ['Idempotency-Key' => $key]);
}

/**
 * dlFixture plus a second order of the same customer (30 PCS on one schedule line); line 1 gets 100 allocated and picked
 * (90 of lot A, 10 of lot B), line 2 gets 30 of lot B allocated and picked. Ends signed in as the FG warehouse.
 *
 * @return array<string, mixed>
 */
function shFixture(object $test, array $t): array
{
    $f = dlFixture($test, $t);
    [$a, $b] = $f['lots'];
    signIn($test, $f['dlv'], $t);
    $so = spa($test)->postJson('/api/v1/demand/sales-orders', ['plantId' => $f['plant'], 'customerId' => $f['customer']])->assertCreated()->json('data');
    $filled = spa($test)->json('PUT', "/api/v1/demand/sales-orders/{$so['id']}/lines", ['lines' => [[
        'customerItemId' => $f['part'], 'customerPoNo' => 'PO-2', 'customerPoLine' => '10',
        'schedules' => [['requirementDate' => date('Y-m-d', strtotime($f['today'].' +4 days')), 'qty' => '30']],
    ]]], ['If-Match' => '"'.$so['version'].'"'])->assertOk()->json('data');
    $second = spa($test)->json('POST', "/api/v1/demand/sales-orders/{$so['id']}/actions/confirm", [], ['If-Match' => '"'.$filled['version'].'"'])->assertOk()->json('data');
    $line2 = $second['lines'][0]['schedules'][0]['id'];

    signIn($test, $f['dlv'], $t);
    $fgA = ($f['line'])($a, 'UNRESTRICTED');
    $fgB = ($f['line'])($b, 'UNRESTRICTED');
    $alloc1 = dlAllocate($test, $f, [['stockLineId' => $fgA, 'qty' => '90'], ['stockLineId' => $fgB, 'qty' => '10']], 'sh-alloc-0001')->assertCreated()->json('data.allocationIds');
    $alloc2 = spa($test)->postJson('/api/v1/delivery/allocations', ['scheduleLineId' => $line2, 'lines' => [['stockLineId' => $fgB, 'qty' => '30']]], ['Idempotency-Key' => 'sh-alloc-0002'])
        ->assertCreated()->json('data.allocationIds');
    signIn($test, $f['fgw'], $t);
    spa($test)->postJson('/api/v1/delivery/picks', ['plantId' => $f['plant'], 'lines' => [
        ['allocationId' => $alloc1[0], 'qty' => '90'], ['allocationId' => $alloc1[1], 'qty' => '10'], ['allocationId' => $alloc2[0], 'qty' => '30'],
    ]], ['Idempotency-Key' => 'sh-pick-0001'])->assertCreated();
    $staged = fn (string $line, string $lot) => (string) AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select b.id from stock_balances b join locations l on l.id = b.location_id where l.location_type = 'STAGING' and b.lot_id = ? and b.plant_id = ?", [$lot, $f['plant']])->id);

    return ['so2' => $second, 'line2' => $line2, 'stgA' => $staged($f['schedule'], $a), 'stgB' => $staged($line2, $b)] + $f;
}

function shShip(object $test, array $f, array $lines, array $body = [], string $key = 'sh-ship-0001')
{
    return spa($test)->postJson('/api/v1/delivery/shipments', $body + ['plantId' => $f['plant'], 'customerId' => $f['customer'], 'lines' => $lines], ['Idempotency-Key' => $key]);
}

/** shFixture with schedule line 1 shipped in full; ends signed in as delivery. @return array<string, mixed> */
function crShipped(object $test, array $t): array
{
    $f = shFixture($test, $t);
    $shipment = shShip($test, $f, [
        ['scheduleLineId' => $f['schedule'], 'stockLineId' => $f['stgA'], 'qty' => '90'],
        ['scheduleLineId' => $f['schedule'], 'stockLineId' => $f['stgB'], 'qty' => '10'],
    ])->assertCreated()->json('data.documentId');
    signIn($test, $f['dlv'], $t);
    // the fixture signed in many new users; the tests below add their own within the invitation limit
    RateLimiter::clear(md5('invitation-accept'.'invite:ip:'.app(SecurityHasher::class)->hash('127.0.0.1')));

    return $f + ['shipment' => $shipment];
}

function crReturn(object $test, array $f, array $body = [], string $key = 'cr-return-0001')
{
    return spa($test)->postJson('/api/v1/delivery/customer-returns', $body + [
        'shipmentId' => $f['shipment'], 'itemId' => $f['item']['id'], 'reasonCode' => 'RUST', 'lines' => [['lotId' => $f['lots'][0], 'qty' => '5']],
    ], ['Idempotency-Key' => $key]);
}

/** The return's held stock line at the QC area. */
function crHeld(array $t, array $f, string $lot): string
{
    return (string) AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select b.id from stock_balances b join locations l on l.id = b.location_id
          where l.location_type = 'QC_AREA' and b.stock_status = 'HOLD' and b.lot_id = ? and b.plant_id = ?", [$lot, $f['plant']])->id);
}

/** 5 pieces of the fixture's item found at stock-taking in FG-01, in a lot owned by $owner (D-135); returns its stock line. */
function dlOwnedStock(object $test, array $t, array $f, string $lotNo, string $owner): string
{
    $lot = AccessFixtures::run($t, function (EoraPostgresConnection $db) use ($t, $f, $lotNo, $owner) {
        $db->statement("insert into locations (tenant_id, plant_id, code, name, location_type) select ?, ?, 'V-ADJ', 'Adjustment', 'V_ADJUSTMENT'
                         where not exists (select 1 from locations where plant_id = ? and location_type = 'V_ADJUSTMENT')", [$t['tenant'], $f['plant'], $f['plant']]);

        return (string) $db->selectOne("insert into lots (tenant_id, item_id, lot_no, origin, owner_customer_id) values (?, ?, ?, 'RECEIPT', ?) returning id", [$t['tenant'], $f['item']['id'], $lotNo, $owner])->id;
    });
    // the fixture signed in many new users; more of them stay within the invitation limit
    RateLimiter::clear(md5('invitation-accept'.'invite:ip:'.app(SecurityHasher::class)->hash('127.0.0.1')));
    rtSwitch($test, $t, 'INV');
    $ask = adRequest($test, $f + ['rm1' => null], ['itemId' => $f['item']['id'], 'lotId' => $lot, 'locationId' => $f['fg1'], 'stockStatus' => 'UNRESTRICTED', 'direction' => 'PLUS', 'qty' => '5',
        'reasonCode' => 'FOUND', 'note' => 'Found at stock-taking'], "own-adj-{$lotNo}")->assertCreated()->json('data.documentId');
    rtSwitch($test, $t, 'CSA');
    adApprove($test, $ask, "own-ok-{$lotNo}")->assertCreated();

    return ($f['line'])($lot, 'UNRESTRICTED');
}
