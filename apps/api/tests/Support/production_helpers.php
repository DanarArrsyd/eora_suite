<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Security\SecurityHasher;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\AccessFixtures;

/* Production tests (M4): a released WO with issued material, QC/NG/scrap areas, runs and postings through the API. */

/**
 * mfFixture plus 60 KG of coil and 200 nuts issued to PRS-01, a QC area, NG area and scrap yard, and a scrap item.
 * Ends signed in as a production leader.
 *
 * @return array<string, mixed>
 */
function prFixture(object $test, array $t): array
{
    $f = mfFixture($test, $t);
    mfIssue($test, $f)->assertCreated();
    [$qc, $ng, $yard, $scrapItem, $map] = AccessFixtures::run($t, function (EoraPostgresConnection $db) use ($t, $f) {
        $wh = (string) $db->selectOne("select id from warehouses where plant_id = ? and code = 'RM'", [$f['plant']])->id;
        $loc = fn (string $code, string $type) => (string) $db->selectOne(
            'insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type) values (?, ?, ?, ?, ?, ?) returning id',
            [$t['tenant'], $f['plant'], $wh, $code, "Area {$code}", $type],
        )->id;
        $kg = (string) $db->selectOne("select id from uoms where code = 'KG'")->id;

        return [$loc('QC-01', 'QC_AREA'), $loc('NG-01', 'NG_AREA'), $loc('SCR-01', 'SCRAP_YARD'),
            (string) $db->selectOne("insert into items (tenant_id, code, name, item_type, base_uom_id, lot_controlled) values (?, 'SCRAP-SPCC', 'SPCC scrap', 'SCRAP', ?, false) returning id", [$t['tenant'], $kg])->id,
            (string) $db->selectOne("select id from locations where code = 'MAP-PRS-01'")->id];
    });
    $prl = rtSwitch($test, $t, 'PRL');

    return $f + compact('qc', 'ng', 'yard', 'scrapItem', 'map', 'prl');
}

function prOpen(object $test, array $f, array $body = [])
{
    return spa($test)->postJson('/api/v1/production/runs', $body + ['workOrderId' => $f['wo']['id'], 'workCenterId' => $f['wc']['id']]);
}

function prPost(object $test, array $f, string $run, array $body = [], string $key = 'pr-post-0001')
{
    return spa($test)->postJson('/api/v1/production/postings', $body + [
        'runId' => $run,
        'consumptions' => [
            ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '12', 'evidence' => 'Scale S-01'],
            ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted by hand'],
        ],
        'goodQty' => '90', 'ngReworkQty' => '5', 'ngRejectQty' => '3',
        'scrap' => [['itemId' => $f['scrapItem'], 'qty' => '6', 'reasonCode' => 'SKELETON']],
    ], ['Idempotency-Key' => $key]);
}

/** @return array<string, string> "location code / status" => quantity of the item */
function prStock(array $t, string $item): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column($db->select(
        "select l.code || ' / ' || b.stock_status as k, trim_scale(b.qty)::text as q from stock_balances b join locations l on l.id = b.location_id where b.item_id = ? and b.qty <> 0 order by 1",
        [$item],
    ), 'q', 'k'));
}

/**
 * Many sign-ins in one test: start a fresh login window for this client and the given users (as the MPS fixture does
 * for invitations).
 *
 * @param  array{email: string}  ...$users
 */
function viFreshLogins(array ...$users): void
{
    $hasher = app(SecurityHasher::class);
    foreach ($users as $u) {
        RateLimiter::clear(md5('login'.'login:account:'.$hasher->hash(mb_strtolower(trim($u['email'])))));
    }
    $ip = $hasher->hash('127.0.0.1');
    RateLimiter::clear(md5('login'.'login:ip:'.$ip));
    // each role switch accepts an invitation for a new user
    RateLimiter::clear(md5('invitation-accept'.'invite:ip:'.$ip));
}

/** The doc 02 coil profile (SPCC 1.2 × 120, pitch 320, head + tail 1,500) and net weight 0.29 kg for the WO item, validated. */
function viEngineering(object $test, array $t, array $f, bool $profile = true, string $setupMm = '0'): void
{
    rtSwitch($test, $t, 'SUP');
    if (! $profile) {
        $w = spa($test)->postJson('/api/v1/planning/item-weights', ['itemId' => $f['item']['id'], 'effectiveFrom' => rtDay($t), 'netWeightKg' => 0.29])->assertCreated()->json('data');
        spa($test)->postJson("/api/v1/planning/item-weights/{$w['id']}/actions/submit")->assertOk();
        rtSwitch($test, $t, 'QCS');
        spa($test)->postJson("/api/v1/planning/item-weights/{$w['id']}/actions/validate")->assertOk();
        signIn($test, $f['prl'], $t);

        return;
    }
    spa($test)->putJson('/api/v1/core/items/'.$f['coil']['id'].'/material-spec', ['grade' => 'SPCC', 'thicknessMm' => 1.2, 'widthMm' => 120, 'densityGCm3' => 7.85])->assertSuccessful();
    $v = spa($test)->postJson('/api/v1/planning/conversion-profile-versions', ['itemId' => $f['item']['id'], 'inputItemId' => $f['coil']['id'], 'effectiveFrom' => rtDay($t)])->assertCreated()->json('data');
    $v = patchWith($test, '/api/v1/planning/conversion-profile-versions/'.$v['id'], ['inputs' => [
        'thickness_mm' => ['value' => '1.2', 'unit' => 'mm'], 'width_mm' => ['value' => '120', 'unit' => 'mm'], 'density_g_cm3' => ['value' => '7.85', 'unit' => 'g/cm3'],
        'pitch_mm' => ['value' => '320', 'unit' => 'mm'], 'parts_per_stroke' => ['value' => '1', 'unit' => 'pc/stroke'],
        'head_tail_mm' => ['value' => '1500', 'unit' => 'mm'], 'setup_mm' => ['value' => $setupMm, 'unit' => 'mm'],
    ]], $v['version'])->assertOk()->json('data');
    spa($test)->postJson("/api/v1/planning/conversion-profile-versions/{$v['id']}/actions/submit")->assertOk();
    $w = spa($test)->postJson('/api/v1/planning/item-weights', ['itemId' => $f['item']['id'], 'effectiveFrom' => rtDay($t), 'netWeightKg' => 0.29])->assertCreated()->json('data');
    spa($test)->postJson("/api/v1/planning/item-weights/{$w['id']}/actions/submit")->assertOk();
    rtSwitch($test, $t, 'QCS');
    spa($test)->postJson("/api/v1/planning/conversion-profile-versions/{$v['id']}/actions/validate")->assertOk();
    spa($test)->postJson("/api/v1/planning/item-weights/{$w['id']}/actions/validate")->assertOk();
    signIn($test, $f['prl'], $t);
}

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
