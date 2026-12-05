<?php

declare(strict_types=1);

use App\Modules\Inventory\Application\BalanceVerification;
use App\Modules\Planning\Recovery\MaterialCapacity;
use App\Platform\Database\EoraPostgresConnection;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

it('plans whole sheets once and traces separately counted Plate Grip sides into their respective bending orders', function () {
    $tenant = TenantFixtures::provision(2);
    AccessFixtures::roles($tenant);
    $f = prFixture($this, $tenant);
    foreach (['SUP', 'PPC', 'INV'] as $role) {
        AccessFixtures::grant($tenant, $f['prl']['id'], $role);
    }
    foreach (['CSA', 'INV'] as $role) {
        AccessFixtures::grant($tenant, $f['mat']['id'], $role);
    }
    $use = function (array $user) use ($tenant): void {
        spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
        signIn($this, $user, $tenant);
    };
    $sheetUnit = AccessFixtures::run($tenant, fn (EoraPostgresConnection $db) => $db->selectOne("select id from uoms where code = 'SHEET'")->id);
    $items = [];
    foreach (['SHEET' => 'RAW', 'BLANK-RH' => 'SEMI_FINISHED', 'BLANK-LH' => 'SEMI_FINISHED', 'RH' => 'FINISHED', 'LH' => 'FINISHED'] as $code => $type) {
        $items[$code] = spa($this)->postJson('/api/v1/core/items', [
            'code' => $code, 'name' => "Plate Grip {$code}", 'itemType' => $type, 'lotControlled' => true,
            'baseUomId' => $type === 'RAW' ? $sheetUnit : $f['item']['baseUomId'],
        ])->assertCreated()->json('data');
    }
    $pending = [];
    foreach (['BLANK-RH' => 'SHEET', 'RH' => 'BLANK-RH', 'LH' => 'BLANK-LH'] as $output => $input) {
        $isBlank = $input === 'SHEET';
        $bom = spa($this)->postJson('/api/v1/planning/bom-versions', ['itemId' => $items[$output]['id'], 'effectiveFrom' => $f['today']])->assertCreated()->json('data');
        spa($this)->putJson("/api/v1/planning/bom-versions/{$bom['id']}/lines", ['lines' => [
            ['lineNo' => 10, 'componentItemId' => $items[$input]['id'], 'grossQtyPer' => $isBlank ? '0.055556' : '1', 'uomId' => $items[$input]['baseUomId']],
        ]], ['If-Match' => '"'.$bom['version'].'"'])->assertOk();
        $route = spa($this)->postJson('/api/v1/planning/routings', [
            'itemId' => $items[$output]['id'], 'plantId' => $f['plant'], 'routingCode' => 'R1', 'routingKind' => 'PRIMARY', 'effectiveFrom' => $f['today'],
        ])->assertCreated()->json('data');
        $rv = spa($this)->getJson('/api/v1/query/planning.routing_versions?filter[routingId]='.$route['id'])->assertOk()->json('data.0');
        $rv = patchWith($this, "/api/v1/planning/routing-versions/{$rv['id']}", [
            'standardYield' => 0.98, 'pairedItemId' => $isBlank ? $items['BLANK-LH']['id'] : null, 'pairsPerSheet' => $isBlank ? 18 : null,
        ], $rv['version'])->assertOk()->json('data');
        spa($this)->putJson("/api/v1/planning/routing-versions/{$rv['id']}/operations", ['operations' => [[
            'opSeq' => 10, 'processTypeId' => $f['blank']['id'], 'workCenterId' => ($isBlank ? $f['wc'] : $f['wc2'])['id'],
            'stdGoodOutputPerHour' => $isBlank ? 550 : 450, 'stdSetupMinutes' => $isBlank ? 15 : 0,
            'cycleBasis' => $isBlank ? 'PER_STROKE' : 'PER_PIECE', 'partsPerCycle' => $isBlank ? 2 : 1,
        ]]], ['If-Match' => '"'.$rv['version'].'"'])->assertOk();
        foreach (["bom-versions/{$bom['id']}", "routing-versions/{$rv['id']}"] as $path) {
            spa($this)->postJson("/api/v1/planning/{$path}/actions/submit")->assertOk();
            $pending[] = $path;
        }
    }
    $use($f['mat']);
    foreach ($pending as $path) {
        spa($this)->postJson("/api/v1/planning/{$path}/actions/approve")->assertOk();
    }
    $use($f['prl']);
    AccessFixtures::run($tenant, function (EoraPostgresConnection $db) use ($items, $f) {
        $capacity = app(MaterialCapacity::class);
        $key = fn (string $owner, string $code): string => $owner.'|'.$items[$code]['id'];
        $pool = [$key(MaterialCapacity::COMPANY, 'SHEET') => '20'];
        expect($capacity->consume($db, $f['plant'], $items['RH']['id'], '300', $f['today'], $pool, []))->toBeTrue();
        expect($capacity->consume($db, $f['plant'], $items['LH']['id'], '350', $f['today'], $pool, []))->toBeTrue();
        expect(bccomp($pool[$key(MaterialCapacity::COMPANY, 'SHEET')], '0', 6))->toBe(0)
            ->and(bccomp($pool[$key(MaterialCapacity::COMPANY, 'BLANK-RH')], '60', 6))->toBe(0)
            ->and(bccomp($pool[$key(MaterialCapacity::COMPANY, 'BLANK-LH')], '10', 6))->toBe(0);
        // D-141: a customer's sheets make that customer's blanks, surplus included; another customer never uses them
        $dpm = '00000000-0000-7000-8000-00000000d001';
        $sjm = '00000000-0000-7000-8000-00000000d002';
        $pool = [$key($dpm, 'SHEET') => '20'];
        expect($capacity->consume($db, $f['plant'], $items['LH']['id'], '350', $f['today'], $pool, [], false, $dpm))->toBeTrue();
        expect(bccomp($pool[$key($dpm, 'BLANK-RH')], '360', 6))->toBe(0)
            ->and(bccomp($pool[$key($dpm, 'BLANK-LH')], '10', 6))->toBe(0)
            ->and($capacity->estimate($db, $f['plant'], $items['RH']['id'], $f['today'], $pool, $sjm))->toBe('0')
            ->and($capacity->estimate($db, $f['plant'], $items['RH']['id'], $f['today'], $pool, $dpm))->toBe('360');
    });
    foreach (['RH' => '300', 'LH' => '350'] as $side => $quantity) {
        spa($this)->postJson('/api/v1/planning/plan-parameters', ['plantId' => $f['plant'], 'itemId' => $items[$side]['id'], 'safetyStock' => $quantity])->assertCreated();
    }
    $mps = spa($this)->postJson('/api/v1/planning/mps-versions', ['plantId' => $f['plant']])->assertCreated()->json('data');
    $mps = mpsAct($this, $mps, 'submit')->assertOk()->json('data');
    $use($f['mat']);
    $mps = mpsAct($this, $mps, 'approve')->assertOk()->json('data');
    $use($f['prl']);
    $mrp = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data');
    $byCode = collect($mrp['items'])->keyBy('itemCode');
    $paired = $byCode['BLANK-RH']['orders'][0];
    expect($byCode['BLANK-RH']['orders'])->toHaveCount(1)
        ->and($byCode['BLANK-LH']['orders'])->toBe([])
        ->and(array_column($byCode['SHEET']['requirements'], 'qty'))->toBe(['20'])
        ->and($paired['pairedWorkload'])->toMatchArray(['pairedItemCode' => 'BLANK-LH', 'qtyPerSide' => '360', 'sheets' => '20', 'runHours' => '1.309', 'setupMinutes' => '15']);
    spa($this)->getJson("/api/v1/planning/mps-versions/{$mps['id']}")->assertOk()->assertJsonPath('data.pairedBlanking.workloads.0.sheets', '20');

    $makeIds = [$paired['id'], $byCode['RH']['orders'][0]['id'], $byCode['LH']['orders'][0]['id']];
    $mrp = spa($this)->postJson("/api/v1/planning/mrp-runs/{$mrp['id']}/actions/release", ['orderIds' => $makeIds])->assertOk()->json('data');
    $orders = [];
    foreach (['BLANK-RH', 'RH', 'LH'] as $code) {
        $id = collect($mrp['items'])->firstWhere('itemCode', $code)['orders'][0]['workOrder']['id'];
        $order = spa($this)->getJson("/api/v1/planning/work-orders/{$id}")->assertOk()->json('data');
        if ($code === 'BLANK-RH') {
            patchWith($this, "/api/v1/planning/work-orders/{$id}", ['qty' => '350'], $order['version'])
                ->assertUnprocessable()->assertJsonValidationErrors(['qty']);
        }
        $orders[$code] = woAct($this, $id, 'submit', $order['version'])->assertOk()->json('data');
    }
    $next = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data');
    expect(collect($next['items'])->firstWhere('itemCode', 'BLANK-RH')['orders'])->toBe([])
        ->and(collect($next['items'])->firstWhere('itemCode', 'BLANK-LH')['orders'])->toBe([]);
    $use($f['mat']);
    foreach ($orders as $code => $order) {
        $orders[$code] = woAct($this, $order['id'], 'release', $order['version'])->assertOk()->json('data');
    }
    expect($orders['BLANK-RH']['materials'][0]['requiredQty'])->toBe('20');
    $rawLot = spa($this)->postJson('/api/v1/inventory/receipts', [
        'plantId' => $f['plant'], 'itemId' => $items['SHEET']['id'], 'locationId' => $f['rack'], 'supplierId' => $f['supplier'],
        'supplierLotNo' => 'PLATE-HEAT', 'qty' => '20',
    ], ['Idempotency-Key' => 'paired-receive-sheets'])->assertCreated()->json('data.lotId');
    $issue = fn (string $order, array $wc, string $item, string $lot, string $rack, string $qty, string $key) => mfIssue($this, $f, [
        'workOrderId' => $orders[$order]['id'], 'workCenterId' => $wc['id'],
        'lines' => [['itemId' => $items[$item]['id'], 'lotId' => $lot, 'fromLocationId' => $rack, 'qty' => $qty]],
    ], $key);
    $issue('BLANK-RH', $f['wc'], 'SHEET', $rawLot, $f['rack'], '20', 'paired-issue-sheet')->assertCreated();
    $use($f['prl']);
    // SPK per Line (D-138, Codex on #97): the paired WO plans 360 per side, but 550/h is both sides' good output, so the
    // line is busy for 720 / 550 h + 15 min setup + 5 min QC sample = 1.642 h, as MPS capacity counts it
    $spk = spa($this)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc']['id'], 'productionDate' => $f['today']])->assertCreated()->json('data');
    $blankOp = collect(spa($this)->getJson("/api/v1/production/spk/{$spk['id']}/options")->assertOk()->json('data.operations'))
        ->firstWhere('workOrderId', $orders['BLANK-RH']['id'])['operationId'];
    $spk = spa($this)->putJson("/api/v1/production/spk/{$spk['id']}", ['lines' => [[
        'workOrderId' => $orders['BLANK-RH']['id'], 'routingOperationId' => $blankOp, 'machineId' => $f['m1']['id'], 'plannedQty' => '360', 'priority' => 1,
    ]]], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');
    expect($spk['lines'][0])->toMatchArray(['plannedQty' => '360', 'sph' => '550', 'hours' => '1.642']);
    $run = prOpen($this, $f, ['workOrderId' => $orders['BLANK-RH']['id']])->assertCreated()->assertJsonPath('data.pairedOutput.itemCode', 'BLANK-LH')->json('data');
    $post = [
        'runId' => $run['id'], 'goodQty' => '350', 'pairedGoodQty' => '340', 'pairedNgRejectQty' => '10', 'semiFinishedLocationId' => $f['rack2'],
        'consumptions' => [['itemId' => $items['SHEET']['id'], 'lotId' => $rawLot, 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Sheets counted']],
    ];
    // M5 step 8 (Codex on #108): the plate grip profile, 18 blanks per sheet, validated after the WO was released
    viFreshLogins();
    rtSwitch($this, $tenant, 'SUP');
    spa($this)->putJson('/api/v1/core/items/'.$items['SHEET']['id'].'/material-spec', ['grade' => 'SPHC', 'thicknessMm' => 3.2, 'widthMm' => 455, 'densityGCm3' => 7.85])->assertSuccessful();
    $cv = spa($this)->postJson('/api/v1/planning/conversion-profile-versions', ['itemId' => $items['BLANK-RH']['id'], 'inputItemId' => $items['SHEET']['id'], 'effectiveFrom' => $f['today']])->assertCreated()->json('data');
    $cv = patchWith($this, '/api/v1/planning/conversion-profile-versions/'.$cv['id'], ['inputs' => [
        'thickness_mm' => ['value' => '3.2', 'unit' => 'mm'], 'width_mm' => ['value' => '455', 'unit' => 'mm'], 'length_mm' => ['value' => '1219', 'unit' => 'mm'],
        'density_g_cm3' => ['value' => '7.85', 'unit' => 'g/cm3'], 'blanks_per_sheet' => ['value' => '18', 'unit' => 'blank/sheet'],
        'parts_per_blank' => ['value' => '1', 'unit' => 'pc/blank'], 'setup_sheets' => ['value' => '0', 'unit' => 'sheet'],
    ]], $cv['version'])->assertOk()->json('data');
    spa($this)->postJson("/api/v1/planning/conversion-profile-versions/{$cv['id']}/actions/submit")->assertOk();
    rtSwitch($this, $tenant, 'QCS');
    spa($this)->postJson("/api/v1/planning/conversion-profile-versions/{$cv['id']}/actions/validate")->assertOk();
    viFreshLogins($f['prl'], $f['mat']);
    $use($f['prl']);
    $result = spa($this)->postJson('/api/v1/production/postings', $post, ['Idempotency-Key' => 'paired-blanking'])->assertCreated()->json('data');
    spa($this)->postJson('/api/v1/production/postings', $post, ['Idempotency-Key' => 'paired-blanking'])->assertOk()->assertJsonPath('data.outputLots', $result['outputLots']);
    // each stroke makes one blank of each side: 20 sheets × 18 = 360 per side, T = 720 for 700 reported — not over-reported
    spa($this)->getJson("/api/v1/query/production.postings?filter[runId]={$run['id']}")->assertOk()
        ->assertJsonPath('data.0.theoreticalQty', '720')->assertJsonPath('data.0.gyv', '20')->assertJsonPath('data.0.overReported', false);
    $lots = array_column($result['outputLots'], 'id', 'itemCode');
    expect($lots)->toHaveCount(2)->and(prStock($tenant, $items['BLANK-RH']['id']))->toMatchArray(['RM-02 / UNRESTRICTED' => '350'])
        ->and(prStock($tenant, $items['BLANK-LH']['id']))->toMatchArray(['RM-02 / UNRESTRICTED' => '340', 'NG-01 / REJECTED' => '10']);
    $consumed = AccessFixtures::run($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select trim_scale(sum(-qty_signed))::text as qty from inventory_movements where document_id = ? and movement_code = 'CONSUME' and qty_signed < 0",
        [$result['documentId']],
    )->qty);
    expect($consumed)->toBe('20');

    $use($f['mat']);
    $issue('LH', $f['wc2'], 'BLANK-RH', $lots['BLANK-RH'], $f['rack2'], '350', 'paired-wrong-side')->assertUnprocessable();
    $issue('LH', $f['wc2'], 'BLANK-LH', $lots['BLANK-LH'], $f['rack2'], '350', 'paired-lh-too-many')->assertConflict();
    $issue('LH', $f['wc2'], 'BLANK-LH', $lots['BLANK-LH'], $f['rack2'], '340', 'paired-bend-lh')->assertCreated();
    $use($f['prl']);
    $bend = prOpen($this, $f, ['workOrderId' => $orders['LH']['id'], 'workCenterId' => $f['wc2']['id']])->assertCreated()->json('data');
    $formed = spa($this)->postJson('/api/v1/production/postings', [
        'runId' => $bend['id'], 'goodQty' => '340',
        'consumptions' => [['itemId' => $items['BLANK-LH']['id'], 'lotId' => $lots['BLANK-LH'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Blank count']],
    ], ['Idempotency-Key' => 'paired-post-bend'])->assertCreated()->json('data');
    $trace = spa($this)->getJson('/api/v1/traceability/lot-trace?'.http_build_query([
        'q' => $formed['lotNo'], 'lotId' => $formed['lotId'], 'direction' => 'backward',
    ]))->assertOk()->json('data.nodes');
    expect(array_column($trace, 'itemCode'))->toBe(['LH', 'BLANK-LH', 'SHEET'])
        ->and(app(BalanceVerification::class)->verify($tenant['tenant']))->toBe([]);
    $sheetNo = AccessFixtures::run($tenant, fn (EoraPostgresConnection $db) => $db->selectOne('select lot_no from lots where id = ?', [$rawLot])->lot_no);
    $forward = spa($this)->getJson('/api/v1/traceability/lot-trace?'.http_build_query([
        'q' => $sheetNo, 'lotId' => $rawLot, 'direction' => 'forward',
    ]))->assertOk()->json('data.nodes');
    expect(array_column($forward, 'itemCode'))->toContain('BLANK-RH', 'BLANK-LH', 'LH');
})->group('integration', 'production');
