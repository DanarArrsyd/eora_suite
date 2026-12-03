<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * Opening balance (doc 41, D-143): stock on the floor at go-live, many lines in one request. Inventory control asks, a
 * second person approves; only then are the lots made and the stock posted from V_OPENING into each line's location.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
    $this->f = rcFixture($this->t) + rcRun($this->t, function (EoraPostgresConnection $db) {
        $plant = $this->t['plants'][0];
        $wh = $db->selectOne("insert into warehouses (tenant_id, plant_id, code, name, warehouse_type) values (?, ?, 'FG', 'Finished', 'FINISHED_GOODS') returning id", [$this->t['tenant'], $plant])->id;
        $fgRack = (string) $db->selectOne("insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type) values (?, ?, ?, 'FG-01', 'FG rack', 'FG_WAREHOUSE') returning id",
            [$this->t['tenant'], $plant, $wh])->id;
        $customer = (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-A', 'Customer OEM-A') returning id", [$this->t['tenant']])->id;

        return compact('fgRack', 'customer');
    });
});

function obLines(array $f): array
{
    return [
        ['itemId' => $f['fg'], 'locationId' => $f['fgRack'], 'qty' => '480', 'oldLotNo' => 'FG-OLD-11', 'oldLotDate' => '2026-11-20'],
        ['itemId' => $f['coil'], 'locationId' => $f['rm1'], 'qty' => '25', 'ownerCustomerId' => $f['customer'], 'oldLotNo' => 'HEAT-9'],
        ['itemId' => $f['oil'], 'locationId' => $f['rm2'], 'qty' => '12'],
    ];
}

function obRequest(object $test, array $f, array $body = [], string $key = 'opening-key-0001')
{
    return spa($test)->postJson('/api/v1/inventory/opening-balances', $body + [
        'plantId' => $f['plant'], 'effectiveDate' => $f['today'], 'note' => 'Stock count at go-live', 'lines' => obLines($f),
    ], ['Idempotency-Key' => $key]);
}

function obApprove(object $test, string $id, string $key = 'opening-approve-0001')
{
    return spa($test)->postJson("/api/v1/inventory/opening-balances/{$id}/approve", [], ['Idempotency-Key' => $key]);
}

/** @return array<string, string> "<item> <location> <status>" => qty at the plant */
function obStock(object $test, array $f): array
{
    return collect(spa($test)->getJson('/api/v1/query/inventory.stock?filter[plantId]='.$f['plant'])->assertOk()->json('data'))
        ->mapWithKeys(fn ($r) => [$r['itemCode'].' '.$r['locationCode'].' '.$r['stockStatus'] => $r['qty']])->sortKeys()->all();
}

it('asks for an opening balance that moves nothing until a second person approves it, then makes the lots (D-143)', function () {
    $f = $this->f;
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $year = substr($f['today'], 0, 4);

    $id = obRequest($this, $f)->assertCreated()->assertJsonPath('data.status', 'SUBMITTED')->json('data.documentId');
    obRequest($this, $f)->assertOk()->assertJsonPath('data.documentId', $id)->assertJsonPath('data.replayed', true);
    obRequest($this, $f, ['note' => 'Another count'])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    expect(obStock($this, $f))->toBe([]);
    spa($this)->getJson('/api/v1/query/inventory.opening_balances')->assertOk()
        ->assertJsonPath('data.0.status', 'SUBMITTED')->assertJsonPath('data.0.lineCount', 3)->assertJsonPath('data.0.itemCount', 3)->assertJsonPath('data.0.code', null);
    spa($this)->getJson("/api/v1/query/inventory.opening_balance_lines?filter[documentId]={$id}")->assertOk()
        ->assertJsonPath('data.0.itemCode', 'FG-1')->assertJsonPath('data.0.locationCode', 'FG-01')->assertJsonPath('data.0.stockStatus', 'UNRESTRICTED')
        ->assertJsonPath('data.0.oldLotNo', 'FG-OLD-11')->assertJsonPath('data.0.lotNo', null)
        ->assertJsonPath('data.1.stockStatus', 'BLOCKED')->assertJsonPath('data.1.ownerCode', 'OEM-A')->assertJsonPath('data.2.qty', '12');

    // the requester never decides, even holding the approver's role too
    $requester = rcRun($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne('select requested_by from inventory_documents where id = ?', [$id])->requested_by);
    AccessFixtures::grant($this->t, $requester, 'CSA', ['TENANT']);
    obApprove($this, $id)->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');

    rtSwitch($this, $this->t, 'CSA');
    $posted = obApprove($this, $id)->assertCreated()->assertJsonPath('data.docNo', "OB-P1-{$year}-0001")->json('data');
    obApprove($this, $id)->assertOk()->assertJsonPath('data.documentId', $posted['documentId'])->assertJsonPath('data.replayed', true);
    obApprove($this, $id, 'opening-approve-0002')->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    expect(obStock($this, $f))->toBe(['COIL-1 RM-01 BLOCKED' => '25', 'FG-1 FG-01 UNRESTRICTED' => '480', 'OIL-1 RM-02 UNRESTRICTED' => '12']);

    $lots = rcRun($this->t, fn (EoraPostgresConnection $db) => $db->select(
        "select i.code, l.lot_no, l.origin, l.supplier_lot_no, l.properties ->> 'oldLotDate' as old_date, c.code as owner, l.owner_company_id is not null as company
           from lots l join items i on i.id = l.item_id left join customers c on c.id = l.owner_customer_id order by i.code",
    ));
    expect($lots)->sequence(
        fn ($l) => $l->code->toBe('COIL-1')->origin->toBe('OPENING')->supplier_lot_no->toBe('HEAT-9')->owner->toBe('OEM-A')->company->toBeFalse()
            ->lot_no->toStartWith('OB-OEM-A-'),
        fn ($l) => $l->code->toBe('FG-1')->origin->toBe('OPENING')->supplier_lot_no->toBe('FG-OLD-11')->old_date->toBe('2026-11-20')->owner->toBeNull()->company->toBeTrue()
            ->lot_no->toStartWith('OB-'),
    );
    spa($this)->getJson("/api/v1/query/inventory.opening_balance_lines?filter[documentId]={$id}")->assertOk()
        ->assertJsonPath('data.0.lotNo', $lots[1]->lot_no)->assertJsonPath('data.1.lotNo', $lots[0]->lot_no)->assertJsonPath('data.2.lotNo', null);
    expect(rcRun($this->t, fn (EoraPostgresConnection $db) => $db->select(
        'select movement_code, l.location_type, trim_scale(qty_signed)::text as q, ownership from inventory_movements m join locations l on l.id = m.location_id where document_id = ? order by leg_no', [$id],
    )))->sequence(
        fn ($leg) => $leg->movement_code->toBe('OPENING_IN')->location_type->toBe('V_OPENING')->q->toBe('-480'),
        fn ($leg) => $leg->movement_code->toBe('OPENING_IN')->location_type->toBe('FG_WAREHOUSE')->q->toBe('480')->ownership->toBe('OWN'),
        fn ($leg) => $leg->location_type->toBe('V_OPENING')->q->toBe('-25'),
        fn ($leg) => $leg->location_type->toBe('RM_WAREHOUSE')->q->toBe('25')->ownership->toBe('CUSTOMER'),
        fn ($leg) => $leg->location_type->toBe('V_OPENING')->q->toBe('-12'),
        fn ($leg) => $leg->location_type->toBe('RM_WAREHOUSE')->q->toBe('12'),
    );
    spa($this)->getJson('/api/v1/query/inventory.opening_balances?filter[status]=POSTED')->assertOk()
        ->assertJsonPath('data.0.code', "OB-P1-{$year}-0001")->assertJsonPath('data.0.decidedByName', fn ($n) => $n !== null);
})->group('integration', 'inventory');

it('asks only for valid lines: place by item type, unit, lots, owner and day (D-143)', function () {
    $f = $this->f;
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $line = fn (array $l) => ['lines' => [$l + ['itemId' => $f['fg'], 'locationId' => $f['fgRack'], 'qty' => '5']]];

    obRequest($this, $f, $line(['locationId' => $f['rm1']]), 'opening-key-0011')->assertStatus(422)
        ->assertJsonPath('errors', ['lines.0.locationId' => ['Put FG-1 in an active FG warehouse location of this plant.']]);
    obRequest($this, $f, $line(['itemId' => $f['coil']]), 'opening-key-0012')->assertStatus(422)
        ->assertJsonPath('errors', ['lines.0.locationId' => ['Put COIL-1 in an active raw-material location of this plant.']]);
    obRequest($this, $f, $line(['locationId' => $f['supplierLoc']]), 'opening-key-0013')->assertStatus(422)->assertJsonValidationErrors(['lines.0.locationId']);
    obRequest($this, $f, $line(['itemId' => $f['coil'], 'locationId' => $f['other']]), 'opening-key-0014')->assertStatus(422)->assertJsonValidationErrors(['lines.0.locationId']);
    obRequest($this, $f, $line(['qty' => '1.5']), 'opening-key-0015')->assertStatus(422)->assertJsonPath('errors', ['lines.0.qty' => ['Enter a whole number of PCS.']]);
    obRequest($this, $f, $line(['qty' => '0']), 'opening-key-0016')->assertStatus(422)->assertJsonValidationErrors(['lines.0.qty']);
    obRequest($this, $f, $line(['itemId' => $f['oil'], 'locationId' => $f['rm1'], 'oldLotNo' => 'X1']), 'opening-key-0017')->assertStatus(422)
        ->assertJsonPath('errors', ['lines.0.oldLotNo' => ['OIL-1 is not tracked by lot. Leave the old lot number empty.']]);
    obRequest($this, $f, $line(['itemId' => $f['oil'], 'locationId' => $f['rm1'], 'ownerCustomerId' => $f['customer']]), 'opening-key-0018')->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.ownerCustomerId']);
    obRequest($this, $f, $line(['ownerCustomerId' => '00000000-0000-7000-8000-000000000000']), 'opening-key-0019')->assertStatus(422)
        ->assertJsonPath('errors', ['lines.0.ownerCustomerId' => ['Choose an active customer as material owner.']]);
    obRequest($this, $f, $line([]) + ['effectiveDate' => '2999-01-01'], 'opening-key-0020')->assertStatus(422)->assertJsonValidationErrors(['effectiveDate']);
    obRequest($this, $f, ['lines' => []], 'opening-key-0021')->assertStatus(422)->assertJsonValidationErrors(['lines']);
    spa($this)->getJson('/api/v1/query/inventory.opening_balances')->assertOk()->assertJsonPath('data', []);
})->group('integration', 'inventory');

it('refuses an opening balance once the item has other postings at the plant, also at approval; a reversed one may be asked again', function () {
    $f = $this->f;
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $coil = ['lines' => [['itemId' => $f['coil'], 'locationId' => $f['rm1'], 'qty' => '5']]];
    $fg = ['lines' => [['itemId' => $f['fg'], 'locationId' => $f['fgRack'], 'qty' => '7']]];
    $waiting = obRequest($this, $f, $coil, 'opening-key-0031')->assertCreated()->json('data.documentId');
    $first = obRequest($this, $f, $fg, 'opening-key-0032')->assertCreated()->json('data.documentId');

    // the coil is received from a supplier meanwhile: its stock is now corrected by adjustment
    rtSwitch($this, $this->t, 'MAT');
    rcReceive($this, $f)->assertCreated();
    rtSwitch($this, $this->t, 'CSA');
    obApprove($this, $waiting, 'opening-approve-0031')->assertStatus(422)
        ->assertJsonPath('errors', ['lines.0.itemId' => ['COIL-1 already has stock postings at this plant. Correct its stock with an adjustment.']]);
    $posted = obApprove($this, $first, 'opening-approve-0032')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    obRequest($this, $f, $coil, 'opening-key-0033')->assertStatus(422)->assertJsonValidationErrors(['lines.0.itemId']);
    // a second opening balance of the same item is fine until it moves otherwise
    obRequest($this, $f, $fg, 'opening-key-0034')->assertCreated();

    // a wrong opening balance is reversed (D-101) and asked again
    rvRequest($this, $posted, 'opening-reverse-0001')->assertCreated();
    rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, rcRun($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne('select id from inventory_documents where reverses_document_id = ?', [$posted])->id),
        'opening-reverse-0002')->assertCreated();
    expect(collect(obStock($this, $f))->filter(fn ($q, $k) => str_starts_with($k, 'FG-1'))->all())->toBe([]);
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    obRequest($this, $f, $fg, 'opening-key-0035')->assertCreated();
})->group('integration', 'inventory');

it('rejects a request with its reason and moves nothing', function () {
    $f = $this->f;
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $id = obRequest($this, $f)->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    spa($this)->postJson("/api/v1/inventory/opening-balances/{$id}/reject", ['reason' => 'x'])->assertStatus(422)->assertJsonValidationErrors(['reason']);
    spa($this)->postJson("/api/v1/inventory/opening-balances/{$id}/reject", ['reason' => 'Count sheet not signed'])->assertNoContent();
    spa($this)->postJson("/api/v1/inventory/opening-balances/{$id}/reject", ['reason' => 'Count sheet not signed'])->assertNoContent();
    obApprove($this, $id)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    spa($this)->getJson('/api/v1/query/inventory.opening_balances?filter[status]=REJECTED')->assertOk()
        ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.rejectReason', 'Count sheet not signed');
    expect(obStock($this, $f))->toBe([]);
    expect(rcRun($this->t, fn (EoraPostgresConnection $db) => (int) $db->selectOne('select count(*) as n from lots')->n))->toBe(0);
})->group('integration', 'inventory');

it('asks with inventory.opening.create and decides with inventory.opening.approve, inside the plant', function () {
    $f = $this->f;
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $id = obRequest($this, $f)->assertCreated()->json('data.documentId');

    foreach (['MAT', 'QCI', 'PRL', 'PPC'] as $role) {
        rtSwitch($this, $this->t, $role);
        obRequest($this, $f, [], 'opening-key-0041')->assertForbidden();
        obApprove($this, $id)->assertForbidden();
    }
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant2']]);
    obRequest($this, $f, [], 'opening-key-0042')->assertForbidden();
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    obApprove($this, $id)->assertForbidden();
    rtSwitch($this, $this->t, 'CSA', ['PLANT', $f['plant2']]);
    obApprove($this, $id)->assertForbidden();
    spa($this)->getJson('/api/v1/query/inventory.opening_balances')->assertOk()->assertJsonPath('data', []);
    obApprove($this, '00000000-0000-7000-8000-000000000000')->assertNotFound();
    rtSwitch($this, $this->t, 'CSA', ['PLANT', $f['plant']]);
    obApprove($this, $id)->assertCreated();
})->group('integration', 'inventory');

it('takes the full 500 lines in one request and posts them (D-143)', function () {
    $f = $this->f;
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $lines = array_map(fn (int $i) => ['itemId' => $f['fg'], 'locationId' => $f['fgRack'], 'qty' => '1', 'oldLotNo' => sprintf('TAG-%04d-%s', $i, str_repeat('X', 40))], range(1, 500));
    $id = obRequest($this, $f, ['lines' => $lines], 'opening-key-0501')->assertCreated()->json('data.documentId');
    obRequest($this, $f, ['lines' => [...$lines, $lines[0]]], 'opening-key-0502')->assertStatus(422)->assertJsonValidationErrors(['lines']);
    rtSwitch($this, $this->t, 'CSA');
    obApprove($this, $id, 'opening-approve-0501')->assertCreated();
    // one new lot per line, 500 pieces in all
    expect(rcRun($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select count(*) as lots, trim_scale(sum(qty))::text as qty from stock_balances where item_id = ? and stock_status = 'UNRESTRICTED'", [$f['fg']],
    )))->lots->toBe(500)->qty->toBe('500');

    // and its reversal copies all 1,000 legs (D-101)
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $reversal = rvRequest($this, $id, 'opening-reverse-0501')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, $reversal, 'opening-reverse-0502')->assertCreated();
    expect(obStock($this, $f))->toBe([]);
})->group('integration', 'inventory');

it('refuses at approval a line the item no longer fits, never posting customer material as company stock', function () {
    $f = $this->f;
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $id = obRequest($this, $f, ['lines' => [['itemId' => $f['fg'], 'locationId' => $f['fgRack'], 'qty' => '5', 'ownerCustomerId' => $f['customer']]]], 'opening-key-0601')
        ->assertCreated()->json('data.documentId');
    // the item stops being lot-controlled before approval (allowed: it has no lots or stock yet)
    rcRun($this->t, fn (EoraPostgresConnection $db) => $db->update('update items set lot_controlled = false where id = ?', [$f['fg']]));
    rtSwitch($this, $this->t, 'CSA');
    obApprove($this, $id, 'opening-approve-0601')->assertStatus(422)
        ->assertJsonPath('errors', ['lines.0.ownerCustomerId' => ['Line 1 no longer fits: Customer material needs a lot-tracked item. Choose Company or another item. Reject the request and send it again.']]);
    expect(obStock($this, $f))->toBe([]);
    expect(rcRun($this->t, fn (EoraPostgresConnection $db) => $db->selectOne('select status from inventory_documents where id = ?', [$id])->status))->toBe('SUBMITTED');
})->group('integration', 'inventory');
