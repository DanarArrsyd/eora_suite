<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A2 / doc 39 slice 4 (D-141 D-1..D-4, D-156): owner-aware MRP and release. mpsFixture's MPS plans 270 BRK-100 for
 * OEM-A due on Monday of week B (BOM: coil 0.5 KG + nut 2 PCS). OEM-A supplies coil once it announces an inbound of it.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

/** OEM-A announces $qty KG of its own coil for the Saturday before week B (D-4). */
function mrpOwnerCoil(object $test, array $f, string $qty): void
{
    spa($test)->postJson('/api/v1/inventory/inbound-lines', ['plantId' => $f['plant'], 'supplierId' => $f['supplier'], 'itemId' => $f['coil']['id'], 'qty' => $qty,
        'expectedDate' => date('Y-m-d', strtotime($f['weekB'].' -2 days')), 'ownerCustomerId' => $f['customer']])->assertCreated();
}

/** @return list<array{0: ?string, 1: string, 2: string}> [customer code, qty, due] of the item's orders */
function mrpOwnerOrders(array $item): array
{
    return array_map(static fn (array $o) => [$o['customerCode'], $o['qty'], $o['dueDate']], $item['orders']);
}

it('acceptance 3 / D-3: customer coil short without top-up is "customer to supply"; the order and its work order are the customer\'s', function () {
    $f = mpsFixture($this, $this->t);
    mrpOwnerCoil($this, $f, '50');
    [$mps] = mrpApprovedMps($this, $this->t, $f);
    $run = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data');

    // OEM-A supplies a material of BRK-100: its MPS order is OEM-A's (its work order must take OEM-A's coil, D-135)
    $fg = mrpItem($run, 'BRK-100');
    expect(mrpOwnerOrders($fg))->toBe([['OEM-A', '270', $f['weekB']]])->and($fg['orders'][0]['customerName'])->toBe('Customer OEM-A');

    // coil: OEM-A's 135 KG use its own 50 first; company coil may not top it up, so 85 is OEM-A's to supply, never bought
    $coil = mrpItem($run, 'COIL-9');
    expect(array_column($coil['requirements'], 'customerCode'))->toBe(['OEM-A'])
        ->and(collect($coil['supplies'])->where('kind', 'INBOUND')->pluck('ownerCode')->all())->toBe(['OEM-A'])
        ->and(collect(mrpOwnerOrders($coil))->where(0, 'OEM-A')->values()->all())->toBe([['OEM-A', '85', $f['weekB']]])
        ->and(collect($coil['orders'])->whereNull('customerCode')->where('dueDate', $f['weekB'])->all())->toBe([]);
    // OEM-A does not supply nuts: company stock and company buying serve it
    expect(collect(mrpItem($run, 'NUT-9')['orders'])->pluck('customerCode')->unique()->filter()->all())->toBe([]);

    // an inactive customer gets no work order (409, not a database error)
    $status = fn (string $to) => AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update('update customers set status = ? where id = ?', [$to, $f['customer']]));
    $status('INACTIVE');
    spa($this)->postJson("/api/v1/planning/mrp-runs/{$run['id']}/actions/release", ['orderIds' => [$fg['orders'][0]['id']]])->assertStatus(409)
        ->assertJsonPath('title', 'Customer inactive');
    $status('ACTIVE');
    // the released work order carries the production customer; the same part cannot be released twice
    spa($this)->postJson("/api/v1/planning/mrp-runs/{$run['id']}/actions/release", ['orderIds' => [$fg['orders'][0]['id']]])->assertOk();
    $wo = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        'select w.production_customer_id::text as customer, w.qty from work_orders w where w.mrp_order_id = ?', [$fg['orders'][0]['id']]));
    expect($wo->customer)->toBe($f['customer']);
    spa($this)->postJson("/api/v1/planning/mrp-runs/{$run['id']}/actions/release", ['orderIds' => [$fg['orders'][0]['id']]])->assertStatus(409);

    // a later run of the same MPS sees the part released: not planned again, not exploded again
    $next = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data');
    expect(mrpItem($next, 'BRK-100')['orders'][0]['workOrder']['code'])->not->toBeNull()
        ->and(mrpItem($next, 'COIL-9')['requirements'])->toBe([]);
})->group('integration', 'planning');

it('D-3: with "company may top up" the customer\'s shortfall takes company coil and the rest is a company buy', function () {
    $f = mpsFixture($this, $this->t);
    mrpOwnerCoil($this, $f, '50');
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update('update customers set company_material_topup = true where id = ?', [$f['customer']]));
    [$mps] = mrpApprovedMps($this, $this->t, $f);
    $run = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data');

    $coil = mrpItem($run, 'COIL-9');
    $free = (float) $coil['onHand'] - (float) $coil['committed'];
    // 135 − OEM-A's 50 = 85 from company coil; what company coil lacks is bought by the company
    expect(collect($coil['orders'])->pluck('customerCode')->filter()->all())->toBe([])
        // (a company position below zero is short on the first day)
        ->and((float) collect($coil['orders'])->sum(fn (array $o) => (float) $o['qty']))->toBe(max(0.0, -$free) + max(0.0, 85 - max(0.0, $free)));
})->group('integration', 'planning');

it('without customer material the run is the aggregate one: no customer on any order, supply or requirement', function () {
    $f = mpsFixture($this, $this->t);
    [$mps] = mrpApprovedMps($this, $this->t, $f);
    $run = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data');

    foreach ($run['items'] as $item) {
        expect(array_filter(array_column($item['orders'], 'customerCode')))->toBe([])
            ->and(array_filter(array_column($item['supplies'], 'ownerCode')))->toBe([])
            ->and(array_filter(array_column($item['requirements'], 'customerCode')))->toBe([]);
    }
    expect(mrpOwnerOrders(mrpItem($run, 'BRK-100')))->toBe([[null, '270', $f['weekB']]]);
})->group('integration', 'planning');

it('a semi-finished child order inherits its parent\'s customer and its work order takes it', function () {
    $f = mpsFixture($this, $this->t);
    rtSwitch($this, $this->t, 'SUP');
    $pcs = $f['nut']['baseUomId'];
    $sf = spa($this)->postJson('/api/v1/core/items', ['code' => 'SF-100', 'name' => 'Bracket blank', 'itemType' => 'SEMI_FINISHED', 'baseUomId' => $pcs])->assertCreated()->json('data');
    $tomorrow = date('Y-m-d', strtotime($f['today'].' +1 day'));
    $bom = function (string $item, array $lines, string $from) {
        $b = spa($this)->postJson('/api/v1/planning/bom-versions', ['itemId' => $item, 'effectiveFrom' => $from])->assertCreated()->json('data');
        $b = spa($this)->putJson("/api/v1/planning/bom-versions/{$b['id']}/lines", ['lines' => $lines], ['If-Match' => '"'.$b['version'].'"'])->assertOk()->json('data');
        spa($this)->postJson("/api/v1/planning/bom-versions/{$b['id']}/actions/submit")->assertOk();

        return $b;
    };
    $sfBom = $bom($sf['id'], [['lineNo' => 10, 'componentItemId' => $f['coil']['id'], 'grossQtyPer' => '0.5', 'uomId' => $f['coil']['baseUomId']]], $f['today']);
    $fgBom = $bom($f['item']['id'], [
        ['lineNo' => 10, 'componentItemId' => $sf['id'], 'grossQtyPer' => '1', 'uomId' => $pcs],
        ['lineNo' => 20, 'componentItemId' => $f['nut']['id'], 'grossQtyPer' => '2', 'uomId' => $pcs],
    ], $tomorrow);
    rtSwitch($this, $this->t, 'CSA');
    spa($this)->postJson("/api/v1/planning/bom-versions/{$sfBom['id']}/actions/approve")->assertOk();
    spa($this)->postJson("/api/v1/planning/bom-versions/{$fgBom['id']}/actions/approve")->assertOk();
    mpsAs($this, $this->t, $f['ppc']);
    mrpOwnerCoil($this, $f, '500');
    [$mps] = mrpApprovedMps($this, $this->t, $f);
    $run = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data');

    // OEM-A's coil is two levels down: the FG order and the blank order are both OEM-A's; its own coil covers the blank
    $fg = mrpItem($run, 'BRK-100');
    $blank = mrpItem($run, 'SF-100');
    expect(mrpOwnerOrders($fg))->toBe([['OEM-A', '270', $f['weekB']]])
        ->and(array_column($blank['requirements'], 'customerCode'))->toBe(['OEM-A'])
        ->and(array_column($blank['orders'], 'customerCode'))->toBe(['OEM-A'])
        ->and(collect(mrpItem($run, 'COIL-9')['orders'])->where('customerCode', 'OEM-A')->all())->toBe([]);

    spa($this)->postJson("/api/v1/planning/mrp-runs/{$run['id']}/actions/release", ['orderIds' => [$fg['orders'][0]['id'], $blank['orders'][0]['id']]])->assertOk();
    $customers = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => array_map(static fn ($r) => (string) $r->production_customer_id, $db->select(
        'select production_customer_id from work_orders where mrp_order_id in (?, ?)', [$fg['orders'][0]['id'], $blank['orders'][0]['id']])));
    expect($customers)->toBe([$f['customer'], $f['customer']]);
})->group('integration', 'planning');
