<?php

declare(strict_types=1);

use App\Modules\Core\Queries\PartIdentity;
use App\Platform\Database\EoraPostgresConnection;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A21 PR-1 (D-171, doc 57 §3): a part is found by its code, name, customer part number or material, and one row shows its
 * stock from raw material to FG with the kanban of the day.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

function psRows(object $test, string $query = '', string $resource = 'inventory.part_stock'): array
{
    return spa($test)->getJson("/api/v1/query/{$resource}".($query === '' ? '' : "?{$query}"))->assertOk()->json('data');
}

/** A confirmed order of `$qty` pieces due on `$date`; returns its schedule line. Signed in as delivery. */
function psKanban(object $test, array $f, string $po, string $date, string $qty): string
{
    $so = spa($test)->postJson('/api/v1/demand/sales-orders', ['plantId' => $f['plant'], 'customerId' => $f['customer']])->assertCreated()->json('data');
    $so = spa($test)->json('PUT', "/api/v1/demand/sales-orders/{$so['id']}/lines", ['lines' => [[
        'customerItemId' => $f['part'], 'customerPoNo' => $po, 'customerPoLine' => '10', 'schedules' => [['requirementDate' => $date, 'qty' => $qty]],
    ]]], ['If-Match' => '"'.$so['version'].'"'])->assertOk()->json('data');

    return spa($test)->json('POST', "/api/v1/demand/sales-orders/{$so['id']}/actions/confirm", [], ['If-Match' => '"'.$so['version'].'"'])
        ->assertOk()->json('data.lines.0.schedules.0.id');
}

/** An approved BOM of `$item` with one line; the Supervisor prepares it and a CSA approves. Ends signed in as the Supervisor. */
function psBom(object $test, array $t, array $f, array $sup, array $csa, string $item, array $line): void
{
    signIn($test, $sup, $t);
    $bom = spa($test)->postJson('/api/v1/planning/bom-versions', ['itemId' => $item, 'effectiveFrom' => $f['today']])->assertCreated()->json('data');
    spa($test)->putJson("/api/v1/planning/bom-versions/{$bom['id']}/lines", ['lines' => [['lineNo' => 10] + $line]], ['If-Match' => '"'.$bom['version'].'"'])->assertOk();
    spa($test)->postJson("/api/v1/planning/bom-versions/{$bom['id']}/actions/submit")->assertOk();
    viFreshLogins($sup, $csa);
    signIn($test, $csa, $t);
    spa($test)->postJson("/api/v1/planning/bom-versions/{$bom['id']}/actions/approve")->assertOk();
    signIn($test, $sup, $t);
}

it('finds a part by code, name, customer part number and material, and shows all of them in every engineering list', function () {
    $s = woFixture($this, $this->t);
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update("update items set name = 'DEMO270C 1.4 x 250 x 1219 (sheet)' where id = ?", [$s['coil']['id']]));
    rtSwitch($this, $this->t, 'SUP');
    $code = $s['item']['code'];
    foreach ([$code, 'W-100', 'w-10', 'DEMO270C', '1.4x250x1219', '1.4 x 250'] as $q) {
        $rows = psRows($this, 'filter[itemType]=FINISHED&q='.urlencode($q), 'core.items');
        expect(array_column($rows, 'code'))->toBe([$code], $q)
            ->and($rows[0])->toMatchArray(['partNo' => 'W-100', 'customerCodes' => 'OEM-W', 'spec' => 'DEMO270C 1.4 x 250 x 1219 (sheet) + Nut'])
            ->and(array_column(psRows($this, 'q='.urlencode($q)), 'code'))->toBe([$code], $q);
    }
    foreach (['planning.routings', 'planning.bom_versions'] as $resource) {
        $rows = psRows($this, 'q=DEMO270C', $resource);
        expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['itemCode' => $code, 'partNo' => 'W-100', 'spec' => 'DEMO270C 1.4 x 250 x 1219 (sheet) + Nut']);
    }
    expect(psRows($this, 'q=NO-SUCH-PART', 'core.items'))->toBe([]);

    // a part without a BOM has no material, and its estimate is unknown rather than zero
    $bare = spa($this)->postJson('/api/v1/core/items', ['code' => 'BARE-1', 'name' => 'No BOM yet', 'itemType' => 'FINISHED', 'baseUomId' => $s['item']['baseUomId']])->assertCreated()->json('data');
    $row = psRows($this, 'filter[itemId]='.$bare['id'])[0];
    expect([$row['spec'], $row['partNo'], $row['materialCount'], $row['rmQty'], $row['estimatedPcs'], $row['fg']])->toBe([null, null, 0, null, null, 0]);
})->group('integration', 'planning');

it('shows the ledger per stage and the kanban of the day, and hides the kanban from readers without demand', function () {
    $f = shFixture($this, $this->t);
    $id = $f['item']['id'];
    $part = psRows($this, "filter[itemId]={$id}", 'inventory.part_stock_demand')[0];
    $ledger = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select coalesce(sum(b.qty) filter (where b.stock_status = 'UNRESTRICTED'), 0)::float as fg, coalesce(sum(b.qty) filter (where b.stock_status = 'REWORK'), 0)::float as rework
           from stock_balances b where b.item_id = ?", [$id]));
    // 180 received, some of it staged but still here; two materials: no single quantity
    expect([$part['fg'], $part['inRepair'], $part['pendingQc'], $part['materialCount'], $part['rmQty'], $part['atProductionQty']])
        ->toEqual([$ledger->fg, $ledger->rework, 0, 2, null, null])->and($part['fg'])->toEqual(180)
        ->and([$part['kanbanToday'], $part['deliveredToday'], $part['remainingToday'], $part['overdue'], $part['shortForKanban']])->toEqual([0, 0, 0, 0, false]);

    // a kanban of 40 due today, of which 25 leave
    viFreshLogins($f['dlv'], $f['fgw']);
    signIn($this, $f['dlv'], $this->t);
    $today = psKanban($this, $f, 'PO-TODAY', $f['today'], '40');
    signIn($this, $f['fgw'], $this->t);
    $row = fn () => psRows($this, "filter[itemId]={$id}", 'inventory.part_stock_demand')[0];
    expect([$row()['kanbanToday'], $row()['remainingToday']])->toEqual([40, 40]);
    signIn($this, $f['dlv'], $this->t);
    $free = ($f['line'])($f['lots'][1], 'UNRESTRICTED', $f['fg2']);
    $alloc = spa($this)->postJson('/api/v1/delivery/allocations', ['scheduleLineId' => $today, 'lines' => [['stockLineId' => $free, 'qty' => '25']]], ['Idempotency-Key' => 'ps-alloc-0001'])
        ->assertCreated()->json('data.allocationIds.0');
    signIn($this, $f['fgw'], $this->t);
    spa($this)->postJson('/api/v1/delivery/picks', ['plantId' => $f['plant'], 'lines' => [['allocationId' => $alloc, 'qty' => '25']]], ['Idempotency-Key' => 'ps-pick-0001'])->assertCreated();
    shShip($this, $f, [['scheduleLineId' => $today, 'stockLineId' => ($f['line'])($f['lots'][1], 'UNRESTRICTED', $f['staging']), 'qty' => '25']], [], 'ps-ship-0001')->assertCreated();
    expect([$row()['kanbanToday'], $row()['deliveredToday'], $row()['remainingToday'], $row()['fg']])->toEqual([40, 25, 15, 155]);

    // revised after 25 left: the day still asks for what was delivered plus what is open, as the sales order says (D-122)
    viFreshLogins($f['dlv'], $f['fgw']);
    signIn($this, $f['dlv'], $this->t);
    $order = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        'select l.sales_order_id as id, h.version from delivery_schedule_lines s join sales_order_lines l on l.id = s.so_line_id join sales_order_headers h on h.id = l.sales_order_id where s.id = ?', [$today]));
    spa($this)->json('POST', "/api/v1/demand/sales-orders/{$order->id}/schedule-lines/{$today}/actions/revise",
        ['reason' => 'Customer asked for more', 'schedules' => [['requirementDate' => $f['today'], 'qty' => '20']]], ['If-Match' => '"'.$order->version.'"'])->assertSuccessful();
    expect([$row()['kanbanToday'], $row()['deliveredToday'], $row()['remainingToday'], $row()['overdue']])->toEqual([45, 25, 20, 0]);

    // a line of yesterday is overdue, apart from the kanban of today
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->insert(
        "insert into delivery_schedule_lines (tenant_id, so_line_id, plant_id, schedule_no, source_document_type, source_document_no, source_line_ref, requirement_date, required_qty, uom_id, status)
         select tenant_id, so_line_id, plant_id, 90, source_document_type, source_document_no, 'LATE', requirement_date - 1, 7, uom_id, 'FIRM' from delivery_schedule_lines where id = ?", [$today]));
    expect([$row()['kanbanToday'], $row()['remainingToday'], $row()['overdue']])->toEqual([45, 20, 7]);

    // a kanban larger than the stock is short
    signIn($this, $f['dlv'], $this->t);
    psKanban($this, $f, 'PO-BIG', $f['today'], '500');
    expect($row()['shortForKanban'])->toBeTrue()
        ->and(array_column(psRows($this, 'filter[shortForKanban]=true', 'inventory.part_stock_demand'), 'itemId'))->toBe([$id])
        ->and(psRows($this, 'filter[customerId]='.$f['customer'], 'inventory.part_stock_demand'))->toHaveCount(1);

    // the inspector reads stock, not demand
    rtSwitch($this, $this->t, 'QCI');
    spa($this)->getJson('/api/v1/query/inventory.part_stock_demand')->assertForbidden();
    expect(psRows($this, "filter[itemId]={$id}")[0])->toHaveKey('fg')->not->toHaveKey('kanbanToday');
})->group('integration', 'planning');

it('counts the one material of both sides of a pair, flags it as shared, and leaves out what another customer owns', function () {
    $f = prFixture($this, $this->t);
    $mat = rtSwitch($this, $this->t, 'CSA');
    $sup = rtSwitch($this, $this->t, 'SUP');
    $items = pcPair($this, $this->t, $f, ['mat' => fn () => signIn($this, $mat, $this->t), 'prl' => fn () => signIn($this, $sup, $this->t)],
        'SHT-PS', 'SHEET', 'PS-RH', 'PS-LH', 'FINISHED', '1', 18);
    [$rack, $supplier, $other] = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => [
        (string) $db->selectOne("select id from locations where plant_id = ? and location_type = 'RM_WAREHOUSE' order by code limit 1", [$f['plant']])->id,
        (string) $db->selectOne('select id from suppliers order by code limit 1')->id,
        (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-X', 'Another customer') returning id", [$this->t['tenant']])->id,
    ]);
    $use = ['plant' => $f['plant'], 'rm1' => $rack, 'supplier' => $supplier, 'coil' => $items['SHT-PS']['id']];
    rtSwitch($this, $this->t, 'MAT');
    rcReceive($this, $use, ['qty' => '20'], 'ps-receipt-0001')->assertCreated();
    rcReceive($this, $use, ['qty' => '7', 'ownerCustomerId' => $other, 'supplierLotNo' => 'X-1'], 'ps-receipt-0002')->assertCreated();
    foreach (['PS-RH', 'PS-LH'] as $code) {
        $row = psRows($this, 'filter[itemId]='.$items[$code]['id'])[0];
        expect([$row['spec'], $row['materialUom'], $row['rmQty'], $row['estimatedPcs'], $row['materialShared']])->toEqual(['Part SHT-PS', 'SHEET', 20, 360, true], $code);
    }
    expect(array_column(psRows($this, 'q=SHT-PS'), 'code'))->toBe(['PS-LH', 'PS-RH']);
})->group('integration', 'planning');

it('follows semi-finished goods and a pair made on the way down to the raw material, per plant', function () {
    $f = prFixture($this, $this->t);
    $csa = rtSwitch($this, $this->t, 'CSA');
    $sup = rtSwitch($this, $this->t, 'SUP');
    // a coil stroke of 0.5 KG makes 2 blanks per side
    $items = pcPair($this, $this->t, $f, ['mat' => fn () => signIn($this, $csa, $this->t), 'prl' => fn () => signIn($this, $sup, $this->t)],
        'COIL-PS', 'KG', 'BLK-RH', 'BLK-LH', 'SEMI_FINISHED', '0.5', 2);
    $new = fn (string $code, string $type, string $unit) => spa($this)->postJson('/api/v1/core/items', ['code' => $code, 'name' => "Part {$code}", 'itemType' => $type, 'baseUomId' => $unit, 'lotControlled' => true])->assertCreated()->json('data');
    $pcs = $f['item']['baseUomId'];
    foreach (['RH', 'LH'] as $side) {
        $items["FG-{$side}"] = $new("FG-{$side}", 'FINISHED', $pcs);
        psBom($this, $this->t, $f, $sup, $csa, $items["FG-{$side}"]['id'], ['componentItemId' => $items["BLK-{$side}"]['id'], 'grossQtyPer' => '1', 'uomId' => $pcs]);
    }
    // the unit conversion is divided: 1 SHEET = 6 PCS, one piece per piece of the part
    $sheet = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne("select id from uoms where code = 'SHEET'")->id);
    $items['SHT-6'] = $new('SHT-6', 'RAW', $sheet);
    $items['FG-6'] = $new('FG-6', 'FINISHED', $pcs);
    spa($this)->postJson('/api/v1/core/uom-conversions', ['itemId' => $items['SHT-6']['id'], 'fromUomId' => $sheet, 'toUomId' => $pcs, 'factor' => '6', 'effectiveFrom' => $f['today']])->assertCreated();
    psBom($this, $this->t, $f, $sup, $csa, $items['FG-6']['id'], ['componentItemId' => $items['SHT-6']['id'], 'grossQtyPer' => '1', 'uomId' => $pcs]);

    [$rack, $supplier, $customer] = AccessFixtures::run($this->t, function (EoraPostgresConnection $db) use ($f, $items) {
        $customer = (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-6', 'Owner of sheets') returning id", [$this->t['tenant']])->id;
        $db->insert("insert into customer_items (tenant_id, customer_id, item_id, customer_part_no, effective_from) values (?, ?, ?, 'P-6', '2026-01-01')", [$this->t['tenant'], $customer, $items['FG-6']['id']]);

        return [
            (string) $db->selectOne("select id from locations where plant_id = ? and location_type = 'RM_WAREHOUSE' order by code limit 1", [$f['plant']])->id,
            (string) $db->selectOne('select id from suppliers order by code limit 1')->id, $customer,
        ];
    });
    rtSwitch($this, $this->t, 'MAT');
    $receive = function (string $code, string $qty, string $key, array $more = []) use (&$items, $f, $rack, $supplier): void {
        rcReceive($this, ['plant' => $f['plant'], 'rm1' => $rack, 'supplier' => $supplier, 'coil' => $items[$code]['id']], ['qty' => $qty] + $more, $key)->assertCreated();
    };
    $row = function (string $code) use (&$items, $f): array {
        return psRows($this, 'filter[itemId]='.$items[$code]['id'].'&filter[plantId]='.$f['plant'])[0];
    };
    $receive('COIL-PS', '10.4', 'ps-sf-0001');
    foreach (['FG-RH', 'FG-LH'] as $code) {
        // 20 whole strokes of 0.5 KG, 2 pieces per side; both parts use the coil
        expect([$row($code)['spec'], $row($code)['rmQty'], $row($code)['estimatedPcs'], $row($code)['materialShared']])->toEqual(['Part COIL-PS', 10.4, 40, true], $code);
    }
    expect(array_values(array_unique(array_column(psRows($this, 'q=COIL-PS'), 'code'))))->toBe(['FG-LH', 'FG-RH']);

    // one sheet makes six, not five; company sheets do not serve a customer that supplies its own (D-141)
    $receive('SHT-6', '1', 'ps-sf-0002');
    expect([$row('FG-6')['rmQty'], $row('FG-6')['estimatedPcs'], $row('FG-6')['materialShared']])->toEqual([1, 6, false]);
    $receive('SHT-6', '10', 'ps-sf-0003', ['ownerCustomerId' => $customer, 'supplierLotNo' => 'OWN-6']);
    expect([$row('FG-6')['rmQty'], $row('FG-6')['estimatedPcs']])->toEqual([11, 60]);

    // an unrelated part of the same sheet makes it shared on both rows
    signIn($this, $sup, $this->t);
    $items['FG-7'] = $new('FG-7', 'FINISHED', $pcs);
    psBom($this, $this->t, $f, $sup, $csa, $items['FG-7']['id'], ['componentItemId' => $items['SHT-6']['id'], 'grossQtyPer' => '1', 'uomId' => $pcs]);
    expect([$row('FG-6')['materialShared'], $row('FG-7')['materialShared']])->toBe([true, true]);

    // coil and nuts: once the customer supplies the coil, no run has both materials of one owner (D-135, D-141)
    viFreshLogins($sup, $csa);
    $items['BRK'] = $f['item'];
    $items['COIL-9'] = $f['coil'];
    rtSwitch($this, $this->t, 'MAT');
    rcReceive($this, ['plant' => $f['plant'], 'rm1' => $rack, 'supplier' => $supplier, 'coil' => $f['nut']['id']], ['qty' => '400', 'supplierLotNo' => null], 'ps-own-0001')->assertCreated();
    $receive('COIL-9', '50', 'ps-own-0002');
    expect($row('BRK')['estimatedPcs'])->toBeGreaterThanOrEqual(100);
    $receive('COIL-9', '50', 'ps-own-0003', ['ownerCustomerId' => $f['customer'], 'supplierLotNo' => 'OWN-9']);
    expect($row('BRK')['estimatedPcs'])->toEqual(0);

    // the pair is made at one plant only: elsewhere the second side has no material of its own
    $plants = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => array_column($db->select(
        'select distinct x.plant_id from '.PartIdentity::materials().' x where x.item_id = ?', [$items['FG-LH']['id']]), 'plant_id'));
    expect($plants)->toBe([$f['plant']]);
})->group('integration', 'planning');

it('shows only the plants and the tenant of the reader', function () {
    $f = fgFixture($this, $this->t);
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $rows = psRows($this);
    expect($rows)->not->toBe([])->and(array_unique(array_column($rows, 'plantId')))->toBe([$f['plant']]);
    $foreign = TenantFixtures::provision(2);
    AccessFixtures::roles($foreign);
    rtSwitch($this, $foreign, 'INV');
    expect(psRows($this))->toBe([])->and(psRows($this, 'filter[itemId]='.$f['item']['id']))->toBe([]);
})->group('integration', 'planning');
