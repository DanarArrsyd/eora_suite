<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * Opening balance by Excel (doc 41 §2.3, D-143): all or nothing; the rows of a plant become one opening balance request
 * in the committing user's name, still approved by a second person. Nothing moves at import.
 */

const OB_HEADER = ['Plant code', 'Cut-over date', 'Note', 'Item code', 'Location code', 'Quantity', 'Owner customer code', 'Old lot number', 'Old lot date'];

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
    Queue::fake();
    Storage::fake('imports');
    $this->f = rcFixture($this->t) + rcRun($this->t, function (EoraPostgresConnection $db) {
        $plant = $this->t['plants'][0];
        $wh = $db->selectOne("insert into warehouses (tenant_id, plant_id, code, name, warehouse_type) values (?, ?, 'FG', 'Finished', 'FINISHED_GOODS') returning id", [$this->t['tenant'], $plant])->id;
        $db->insert("insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type) values (?, ?, ?, 'FG-01', 'FG rack', 'FG_WAREHOUSE')", [$this->t['tenant'], $plant, $wh]);
        $db->insert("insert into customers (tenant_id, code, name) values (?, 'OEM-A', 'Customer OEM-A')", [$this->t['tenant']]);

        return [];
    });
});

/** @return list<string> the errors of every row of the job */
function obImportErrors(object $test, string $id): array
{
    return array_merge(...array_column(spa($test)->getJson("/api/v1/exchange/imports/{$id}/rows?status=ERROR")->json('data'), 'errors'));
}

it('imports the rows of a plant as one submitted opening balance; a second person still approves it (D-143)', function () {
    $f = $this->f;
    orgUser($this, $this->t, 'SUP');
    $rows = [
        ['P1', $f['today'], 'Count sheet 7', 'FG-1', 'FG-01', '480', 'OEM-A', 'TAG-77', '2026-11-20'],
        ['P1', $f['today'], 'Count sheet 7', 'COIL-1', 'RM-01', '25', '', 'HEAT-9', ''],
        ['p1', $f['today'], 'Count sheet 7', 'oil-1', 'rm-02', '12', '', '', ''],
    ];
    $id = impThrough($this, $this->t, impFile(OB_HEADER, $rows, 'opening.xlsx'), 'opening_balances');
    expect(impJob($this->t, $id))->status->toBe('COMMITTED')->committed_rows->toBe(3);

    $doc = spa($this)->getJson('/api/v1/query/inventory.opening_balances')->assertOk()
        ->assertJsonPath('data.0.status', 'SUBMITTED')->assertJsonPath('data.0.lineCount', 3)->assertJsonPath('data.0.note', 'Count sheet 7')
        ->assertJsonPath('data.0.effectiveDate', $f['today'])->json('data.0.id');
    spa($this)->getJson("/api/v1/query/inventory.opening_balance_lines?filter[documentId]={$doc}")->assertOk()
        ->assertJsonPath('data.0.ownerCode', 'OEM-A')->assertJsonPath('data.0.oldLotNo', 'TAG-77')->assertJsonPath('data.1.stockStatus', 'BLOCKED')
        ->assertJsonPath('data.2.locationCode', 'RM-02');
    expect(spa($this)->getJson('/api/v1/query/inventory.stock')->assertOk()->json('data'))->toBe([]);

    // the importer never approves what it imported
    spa($this)->postJson("/api/v1/inventory/opening-balances/{$doc}/approve", [], ['Idempotency-Key' => 'opening-approve-0101'])
        ->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');
    rtSwitch($this, $this->t, 'CSA');
    spa($this)->postJson("/api/v1/inventory/opening-balances/{$doc}/approve", [], ['Idempotency-Key' => 'opening-approve-0102'])->assertCreated();
    expect(collect(spa($this)->getJson('/api/v1/query/inventory.stock')->assertOk()->json('data'))
        ->mapWithKeys(fn ($r) => [$r['itemCode'].' '.$r['locationCode'] => $r['qty']])->sortKeys()->all())
        ->toBe(['COIL-1 RM-01' => '25', 'FG-1 FG-01' => '480', 'OIL-1 RM-02' => '12']);
})->group('integration', 'inventory', 'import');

it('writes nothing when a row is wrong: place by item type, codes, lot fields, dates and the cut-over', function () {
    $f = $this->f;
    orgUser($this, $this->t, 'SUP');
    rcReceive($this, $f, [], 'receipt-key-0101')->assertCreated();
    $rows = [
        ['P1', $f['today'], '', 'FG-1', 'RM-01', '5', '', '', ''],
        ['P1', $f['today'], 'Other note', 'OIL-1', 'RM-02', '1', '', 'X1', ''],
        ['P1', $f['today'], '', 'NOPE', 'RM-01', '1', '', '', ''],
        ['P1', '2999-01-01', '', 'OIL-1', 'RM-02', '1', '', '', ''],
        ['P1', $f['today'], '', 'COIL-1', 'RM-01', '3', '', '', ''],
        ['P1', $f['today'], '', 'FG-1', 'FG-01', '2.5', 'NOBODY', '', ''],
        ['P9', $f['today'], '', 'FG-1', 'FG-01', '1', '', '', ''],
    ];
    $id = impUpload($this, impFile(OB_HEADER, $rows, 'opening.xlsx'), 'opening_balances')->assertCreated()->json('data.id');
    impWork($this->t, $id, 'validate');
    expect(obImportErrors($this, $id))->toEqualCanonicalizing([
        'Location code: Put FG-1 in an active FG warehouse location of this plant.',
        'Plant P1: Cut-over date and Note must be the same as on row 2.',
        'Item NOPE does not exist.',
        'Plant P1: Cut-over date and Note must be the same as on row 2.',
        'COIL-1 already has stock postings at this plant. Correct its stock with an adjustment.',
        'Customer NOBODY does not exist.',
        'Plant P9 does not exist.',
    ]);
    spa($this)->postJson("/api/v1/exchange/imports/{$id}/actions/submit")->assertStatus(422);
    expect(spa($this)->getJson('/api/v1/query/inventory.opening_balances')->assertOk()->json('data'))->toBe([]);
})->group('integration', 'inventory', 'import');

it('takes the plant production day, not the calendar date, as the latest cut-over (day start late in the day)', function () {
    $f = $this->f;
    // the plant's production day starts at 23:59: until then it is still yesterday's production day
    $now = rcRun($this->t, function (EoraPostgresConnection $db) use ($f) {
        $db->insert("insert into business_calendars (tenant_id, plant_id, timezone, production_day_starts_at, effective_from) values (?, ?, 'Asia/Jakarta', '23:59', '2026-01-01')",
            [$this->t['tenant'], $f['plant']]);

        return $db->selectOne("select (now() at time zone 'Asia/Jakarta')::time < '23:58' as before, ((now() at time zone 'Asia/Jakarta')::date - 1)::text as yesterday");
    });
    if (! $now->before) {
        $this->markTestSkipped('Runs outside the last two minutes of the day.');
    }
    orgUser($this, $this->t, 'SUP');
    spa($this)->getJson("/api/v1/inventory/opening-balances/production-day?plantId={$f['plant']}")->assertOk()->assertJsonPath('data.productionDate', $now->yesterday);

    $id = impUpload($this, impFile(OB_HEADER, [['P1', $f['today'], '', 'OIL-1', 'RM-02', '1', '', '', '']], 'opening.xlsx'), 'opening_balances')->assertCreated()->json('data.id');
    impWork($this->t, $id, 'validate');
    expect(obImportErrors($this, $id))->toBe(["Cut-over date: {$now->yesterday} (today's production day at this plant) or earlier."]);

    $ok = impThrough($this, $this->t, impFile(OB_HEADER, [['P1', $now->yesterday, '', 'OIL-1', 'RM-02', '1', '', '', '']], 'opening.xlsx'), 'opening_balances');
    expect(impJob($this->t, $ok))->status->toBe('COMMITTED')->committed_rows->toBe(1);
})->group('integration', 'inventory', 'import');
