<?php

declare(strict_types=1);

use App\Modules\Inventory\Application\BalanceVerification;
use App\Modules\Planning\Recovery\MaterialCapacity;
use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A16 PR-1 (doc 53, D-164): a paired output from a coil — a progressive die making RH and LH parts on every stroke (R-2).
 * Finished pairs (R-3) come with their MPS planning in PR-2 and are refused until then.
 */

/**
 * Items, an approved BOM and an approved paired primary routing for `$main` + `$other` from `$input`.
 *
 * @return array<string, array<string, mixed>> items by code
 */
function pcPair(object $test, array $tenant, array $f, array $use, string $input, string $inputUnit, string $main, string $other, string $type, string $perCycle, int $pairs): array
{
    $unit = AccessFixtures::run($tenant, fn (EoraPostgresConnection $db) => $db->selectOne('select id from uoms where code = ?', [$inputUnit])->id);
    $items = [];
    foreach ([$input => 'RAW', $main => $type, $other => $type] as $code => $itemType) {
        $items[$code] = spa($test)->postJson('/api/v1/core/items', [
            'code' => $code, 'name' => "Part {$code}", 'itemType' => $itemType, 'lotControlled' => true,
            'baseUomId' => $itemType === 'RAW' ? $unit : $f['item']['baseUomId'],
        ])->assertCreated()->json('data');
    }
    $bom = spa($test)->postJson('/api/v1/planning/bom-versions', ['itemId' => $items[$main]['id'], 'effectiveFrom' => $f['today']])->assertCreated()->json('data');
    spa($test)->putJson("/api/v1/planning/bom-versions/{$bom['id']}/lines", ['lines' => [
        ['lineNo' => 10, 'componentItemId' => $items[$input]['id'], 'grossQtyPer' => $perCycle, 'uomId' => $unit],
    ]], ['If-Match' => '"'.$bom['version'].'"'])->assertOk();
    $route = spa($test)->postJson('/api/v1/planning/routings', [
        'itemId' => $items[$main]['id'], 'plantId' => $f['plant'], 'routingCode' => 'R1', 'routingKind' => 'PRIMARY', 'effectiveFrom' => $f['today'],
    ])->assertCreated()->json('data');
    $rv = spa($test)->getJson('/api/v1/query/planning.routing_versions?filter[routingId]='.$route['id'])->assertOk()->json('data.0');
    $rv = patchWith($test, "/api/v1/planning/routing-versions/{$rv['id']}", [
        'standardYield' => 0.98, 'pairedItemId' => $items[$other]['id'], 'pairsPerSheet' => $pairs,
    ], $rv['version'])->assertOk()->json('data');
    spa($test)->putJson("/api/v1/planning/routing-versions/{$rv['id']}/operations", ['operations' => [[
        'opSeq' => 10, 'processTypeId' => $f['blank']['id'], 'workCenterId' => $f['wc']['id'],
        'stdGoodOutputPerHour' => 600, 'stdSetupMinutes' => 10, 'cycleBasis' => 'PER_STROKE', 'partsPerCycle' => 2 * $pairs,
    ]]], ['If-Match' => '"'.$rv['version'].'"'])->assertOk();
    foreach (["bom-versions/{$bom['id']}", "routing-versions/{$rv['id']}"] as $path) {
        spa($test)->postJson("/api/v1/planning/{$path}/actions/submit")->assertOk();
    }
    $use['mat']();
    foreach (["bom-versions/{$bom['id']}", "routing-versions/{$rv['id']}"] as $path) {
        spa($test)->postJson("/api/v1/planning/{$path}/actions/approve")->assertOk();
    }
    $use['prl']();

    return $items;
}

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
    $this->f = prFixture($this, $this->t);
    foreach (['SUP', 'PPC', 'INV'] as $role) {
        AccessFixtures::grant($this->t, $this->f['prl']['id'], $role);
    }
    foreach (['CSA', 'INV'] as $role) {
        AccessFixtures::grant($this->t, $this->f['mat']['id'], $role);
    }
    $sign = function (array $user): void {
        spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
        signIn($this, $user, $this->t);
    };
    $this->use = ['mat' => fn () => $sign($this->f['mat']), 'prl' => fn () => $sign($this->f['prl'])];
});

it('runs a coil pair: material per stroke, one consumption, Good per side (R-2, REINF G)', function () {
    $f = $this->f;
    // 2 pieces of each side per stroke, 0.5907 kg of coil per stroke
    $items = pcPair($this, $this->t, $f, $this->use, 'COIL-G', 'KG', 'G-RH-PRG', 'G-LH-PRG', 'SEMI_FINISHED', '0.5907', 2);

    // capacity: 29.535 kg is 50 strokes, 100 of each side; a 101st piece needs a 51st stroke
    AccessFixtures::run($this->t, function (EoraPostgresConnection $db) use ($items, $f) {
        $capacity = app(MaterialCapacity::class);
        $coil = MaterialCapacity::COMPANY.'|'.$items['COIL-G']['id'];
        $pool = [$coil => '29.535'];
        expect($capacity->consume($db, $f['plant'], $items['G-RH-PRG']['id'], '100', $f['today'], $pool, []))->toBeTrue()
            ->and(bccomp($pool[$coil], '0', 6))->toBe(0)
            ->and(bccomp($pool[MaterialCapacity::COMPANY.'|'.$items['G-LH-PRG']['id']], '100', 6))->toBe(0);
        $pool = [$coil => '29.535'];
        expect($capacity->estimate($db, $f['plant'], $items['G-LH-PRG']['id'], $f['today'], $pool))->toBe('100');
        $pool = [$coil => '30.1257'];
        expect($capacity->consume($db, $f['plant'], $items['G-RH-PRG']['id'], '101', $f['today'], $pool, []))->toBeTrue()
            ->and(bccomp($pool[$coil], '0', 6))->toBe(0);
    });

    // MRP: the larger side's need in whole strokes (99 → 50 strokes = 100 per side), the coil once
    foreach (['G-RH-PRG' => '99', 'G-LH-PRG' => '80'] as $side => $quantity) {
        spa($this)->postJson('/api/v1/planning/plan-parameters', ['plantId' => $f['plant'], 'itemId' => $items[$side]['id'], 'safetyStock' => $quantity])->assertCreated();
    }
    $mps = spa($this)->postJson('/api/v1/planning/mps-versions', ['plantId' => $f['plant']])->assertCreated()->json('data');
    $mps = mpsAct($this, $mps, 'submit')->assertOk()->json('data');
    ($this->use['mat'])();
    $mps = mpsAct($this, $mps, 'approve')->assertOk()->json('data');
    ($this->use['prl'])();
    $mrp = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data');
    $byCode = collect($mrp['items'])->keyBy('itemCode');
    expect($byCode['G-RH-PRG']['orders'])->toHaveCount(1)->and($byCode['G-RH-PRG']['orders'][0]['qty'])->toBe('100')
        ->and($byCode['G-LH-PRG']['orders'])->toBe([])
        ->and(array_column($byCode['COIL-G']['requirements'], 'qty'))->toBe(['29.535']);

    // release: whole strokes only; 100 per side = 50 strokes × 0.5907 kg
    $ask = function (string $qty) use ($f, $items): array {
        $wo = woCreate($this, ['plant' => $f['plant'], 'item' => ['id' => $items['G-RH-PRG']['id']], 'today' => $f['today']], ['qty' => $qty])->assertCreated()->json('data');

        return woAct($this, $wo['id'], 'submit', $wo['version'])->assertOk()->json('data');
    };
    $odd = $ask('101');
    $wo = $ask('100');
    ($this->use['mat'])();
    woAct($this, $odd['id'], 'release', $odd['version'])->assertStatus(409)->assertJsonPath('code', 'WO_MASTER_MISSING');
    $wo = woAct($this, $wo['id'], 'release', $wo['version'])->assertOk()->json('data');
    expect($wo['materials'][0]['requiredQty'])->toBe('29.535');

    $lot = spa($this)->postJson('/api/v1/inventory/receipts', [
        'plantId' => $f['plant'], 'itemId' => $items['COIL-G']['id'], 'locationId' => $f['rack'], 'supplierId' => $f['supplier'],
        'supplierLotNo' => 'COIL-HEAT', 'qty' => '30',
    ], ['Idempotency-Key' => 'pc-receive-coil'])->assertCreated()->json('data.lotId');
    mfIssue($this, $f, ['workOrderId' => $wo['id'], 'workCenterId' => $f['wc']['id'],
        'lines' => [['itemId' => $items['COIL-G']['id'], 'lotId' => $lot, 'fromLocationId' => $f['rack'], 'qty' => '30']]], 'pc-issue-coil')->assertCreated();
    ($this->use['prl'])();
    $run = prOpen($this, $f, ['workOrderId' => $wo['id']])->assertCreated()->assertJsonPath('data.pairedOutput.itemCode', 'G-LH-PRG')->json('data');
    $result = spa($this)->postJson('/api/v1/production/postings', [
        'runId' => $run['id'], 'goodQty' => '100', 'pairedGoodQty' => '98', 'pairedNgRejectQty' => '2', 'semiFinishedLocationId' => $f['rack2'],
        'consumptions' => [['itemId' => $items['COIL-G']['id'], 'lotId' => $lot, 'method' => 'WEIGHED_REMAINING', 'qty' => '0.465', 'evidence' => 'Coil end weighed']],
    ], ['Idempotency-Key' => 'pc-post-0001'])->assertCreated()->json('data');
    expect(array_column($result['outputLots'], 'itemCode'))->toEqualCanonicalizing(['G-RH-PRG', 'G-LH-PRG'])
        ->and(prStock($this->t, $items['G-RH-PRG']['id']))->toMatchArray(['RM-02 / UNRESTRICTED' => '100'])
        ->and(prStock($this->t, $items['G-LH-PRG']['id']))->toMatchArray(['RM-02 / UNRESTRICTED' => '98', 'NG-01 / REJECTED' => '2']);
    $consumed = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select trim_scale(sum(-qty_signed))::text as qty from inventory_movements where document_id = ? and movement_code = 'CONSUME' and qty_signed < 0",
        [$result['documentId']],
    )->qty);
    expect($consumed)->toBe('29.535')->and(app(BalanceVerification::class)->verify($this->t['tenant']))->toBe([]);
})->group('integration', 'production');

it('refuses a pair of finished parts until their MPS planning lands (R-3 in A16 PR-2)', function () {
    $f = $this->f;
    $make = fn (string $code, string $type) => spa($this)->postJson('/api/v1/core/items', ['code' => $code, 'name' => "Part {$code}", 'itemType' => $type,
        'lotControlled' => true, 'baseUomId' => $f['item']['baseUomId']])->assertCreated()->json('data');
    $rh = $make('NUT-RH', 'FINISHED');
    $lh = $make('NUT-LH', 'FINISHED');
    $route = spa($this)->postJson('/api/v1/planning/routings', [
        'itemId' => $rh['id'], 'plantId' => $f['plant'], 'routingCode' => 'R1', 'routingKind' => 'PRIMARY', 'effectiveFrom' => $f['today'],
    ])->assertCreated()->json('data');
    $rv = spa($this)->getJson('/api/v1/query/planning.routing_versions?filter[routingId]='.$route['id'])->assertOk()->json('data.0');
    patchWith($this, "/api/v1/planning/routing-versions/{$rv['id']}", ['pairedItemId' => $lh['id'], 'pairsPerSheet' => 19], $rv['version'])
        ->assertUnprocessable()->assertJsonValidationErrors(['pairedItemId']);
    expect(fn () => AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update(
        'update routing_versions set paired_item_id = ?, pairs_per_sheet = 19 where id = ?', [$lh['id'], $rv['id']],
    )))->toThrow(QueryException::class, 'semi-finished');
})->group('integration', 'production');
