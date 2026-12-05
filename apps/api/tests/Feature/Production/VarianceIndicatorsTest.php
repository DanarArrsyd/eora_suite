<?php

declare(strict_types=1);

use App\Modules\Traceability\Variance\VarianceCalculator;
use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * M5 step 8 (doc 42, D-144 B-2/B-5/B-8, doc 02, ADR-0005, BR-OUT-07): each production posting stores its theoretical
 * output T and GYV / PvS / UMV (PROVISIONAL, or NOT_CALCULABLE naming what is missing); more pieces than T need a reason
 * and open an OVER_REPORT case.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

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

it('names what is missing when there is no conversion profile, no net weight and no scrap confirmation', function () {
    $f = prFixture($this, $this->t);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    prPost($this, $f, $run['id'], ['scrap' => []])->assertCreated();
    $row = spa($this)->getJson("/api/v1/query/production.postings?filter[runId]={$run['id']}")->assertOk()->json('data.0');
    expect([$row['theoreticalQty'], $row['gyvStatus'], $row['pvsStatus'], $row['umvStatus'], $row['overReported']])
        ->toBe([null, 'NOT_CALCULABLE', 'NOT_CALCULABLE', 'NOT_CALCULABLE', false]);
    expect($row['varianceMissing'])->toContain('validated conversion profile of')->toContain('COIL-9')
        ->toContain('net weight of')->toContain('weighed scrap or "No scrap"');
})->group('integration', 'production', 'recon');

it('stores T, GYV, PvS and UMV of a posting from the ledger and the engineering data in force', function () {
    $f = prFixture($this, $this->t);
    viEngineering($this, $this->t, $f);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    // 60 KG at the work center, 12 KG left: C = 48 KG → L = 42,462.8 mm → 128 strokes → T = 128
    $posted = prPost($this, $f, $run['id'])->assertCreated()->json('data');
    $row = spa($this)->getJson("/api/v1/query/production.postings?filter[runId]={$run['id']}")->assertOk()->json('data.0');
    // GYV = 128 − (90 + 5 + 3) = 30 (23.44 %); E = floor(128 × 0.98) = 125, PvS = 90 − 125 = −35; the 200 weld nuts
    // have no weight, so their mass is unknown and UMV is not calculable (never left out of the balance)
    expect([$row['theoreticalQty'], $row['gyv'], $row['gyvPct'], $row['gyvStatus'], $row['pvs'], $row['pvsStatus'], $row['umvKg'], $row['umvStatus']])
        ->toBe(['128', '30', '23.44', 'PROVISIONAL', '-35', 'PROVISIONAL', null, 'NOT_CALCULABLE']);
    expect($row['varianceMissing'])->toBe('mass of NUT-9 (no validated net weight per PCS)');
    $vr = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select version_no, formula_code, inputs->'materials'->0->>'qty' as c, inputs->>'standardYield' as sy from variance_results where document_id = ?", [$posted['documentId']]));
    expect([$vr->version_no, $vr->formula_code, $vr->c, $vr->sy])->toBe([1, 'COIL_V1', '48', '0.98000']);
    // a result is never changed: a recalculation is a new version
    expect(fn () => asApp($this->t, (string) $f['prl']['id'], fn (EoraPostgresConnection $db) => $db->update('update variance_results set gyv = 0 where document_id = ?', [$posted['documentId']])))
        ->toThrow(QueryException::class);
})->group('integration', 'production', 'recon');

it('asks a reason for more pieces than T, then posts, marks the posting and opens an over-report case; "No scrap" makes UMV calculable', function () {
    $f = prFixture($this, $this->t);
    $year = substr($f['today'], 0, 4);
    viEngineering($this, $this->t, $f);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    $body = ['goodQty' => '130', 'ngReworkQty' => '0', 'ngRejectQty' => '0', 'scrap' => [], 'noScrap' => true,
        'consumptions' => [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '12', 'evidence' => 'S-01']]];
    prPost($this, $f, $run['id'], $body, 'vi-post-0001')->assertStatus(422)
        ->assertJsonPath('errors.overReportReason.0', '130 pcs reported, but the consumed material allows 128 pcs. Say why, or correct the quantities.');
    prPost($this, $f, $run['id'], array_merge($body, ['scrap' => [['itemId' => $f['scrapItem'], 'qty' => '1', 'reasonCode' => 'SKELETON']], 'overReportReason' => 'Counter reset']), 'vi-post-0002')
        ->assertStatus(422)->assertJsonValidationErrors(['noScrap']);
    $posted = prPost($this, $f, $run['id'], $body + ['overReportReason' => 'Pieces from the previous coil end counted here'], 'vi-post-0003')->assertCreated()->json('data');

    $row = spa($this)->getJson("/api/v1/query/production.postings?filter[runId]={$run['id']}")->assertOk()->json('data.0');
    // GYV = 128 − 130 = −2; UMV = 48 − 130 × 0.29 − 0 = 10.3 kg
    expect([$row['overReported'], $row['gyv'], $row['umvKg'], $row['umvStatus']])->toBe([true, '-2', '10.3', 'PROVISIONAL']);
    spa($this)->getJson('/api/v1/query/recon.cases?filter[caseType]=OVER_REPORT')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', "RC-P1-{$year}-0001")->assertJsonPath('data.0.documentId', $posted['documentId'])
        ->assertJsonPath('data.0.summary', 'Reported 130 pcs, the consumed material allows 128 pcs (theoretical output). Reason: Pieces from the previous coil end counted here');
})->group('integration', 'production', 'recon');

it('balances coil mass without a conversion profile: UMV from weighed KG, GYV not calculable', function () {
    $f = prFixture($this, $this->t);
    viEngineering($this, $this->t, $f, profile: false);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    prPost($this, $f, $run['id'], ['consumptions' => [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '12', 'evidence' => 'S-01']]])
        ->assertCreated();
    $row = spa($this)->getJson("/api/v1/query/production.postings?filter[runId]={$run['id']}")->assertOk()->json('data.0');
    // UMV = 48 − (98 × 0.29 + 6) = 13.58 kg (28.29 %), no pitch or nesting needed (ADR-0005)
    expect([$row['gyvStatus'], $row['umvKg'], $row['umvPct'], $row['umvStatus']])->toBe(['NOT_CALCULABLE', '13.58', '28.29', 'PROVISIONAL']);
    expect($row['varianceMissing'])->toContain('validated conversion profile of')->not->toContain('mass of');
})->group('integration', 'production', 'recon');

it('takes the setup allowance once per run, and the smallest yield of required materials (never their sum)', function () {
    $f = prFixture($this, $this->t);
    // setup 3,200 mm per run: 48 KG → (42,462.8 − 1,500 − 3,200) / 320 = 118 strokes on the run's first posting
    viEngineering($this, $this->t, $f, setupMm: '3200');
    $run = prOpen($this, $f)->assertCreated()->json('data');
    prPost($this, $f, $run['id'], ['goodQty' => '100', 'ngReworkQty' => '0', 'ngRejectQty' => '0'])->assertCreated();
    spa($this)->getJson("/api/v1/query/production.postings?filter[runId]={$run['id']}")->assertOk()->assertJsonPath('data.0.theoreticalQty', '118');
    $calc = app(VarianceCalculator::class);
    $prl = (string) $f['prl']['id'];
    $coil = ['item' => $f['coil']['id'], 'qty' => '48'];
    // a next posting of the same run (another shift) does not take the setup again: 128
    expect(asApp($this->t, $prl, fn (EoraPostgresConnection $db) => $calc->theoretical($db, $f['wo']['id'], $f['today'], [$coil], $run['id'])['t']))->toBe('128')
        ->and(asApp($this->t, $prl, fn (EoraPostgresConnection $db) => $calc->theoretical($db, $f['wo']['id'], $f['today'], [$coil])['t']))->toBe('118');

    // a second required material with its own profile (pitch 640): 12 KG → 14 pieces; the piece needs both, so T = 14
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'SUP');
    $kg = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("select id from uoms where code = 'KG'")->id);
    $base = spa($this)->postJson('/api/v1/core/items', ['code' => 'COIL-B', 'name' => 'Base coil', 'itemType' => 'RAW', 'baseUomId' => $kg])->assertCreated()->json('data');
    spa($this)->putJson('/api/v1/core/items/'.$base['id'].'/material-spec', ['grade' => 'SPCC', 'thicknessMm' => 1.2, 'widthMm' => 120, 'densityGCm3' => 7.85])->assertSuccessful();
    $v = spa($this)->postJson('/api/v1/planning/conversion-profile-versions', ['itemId' => $f['item']['id'], 'inputItemId' => $base['id'], 'effectiveFrom' => $f['today']])->assertCreated()->json('data');
    $v = patchWith($this, '/api/v1/planning/conversion-profile-versions/'.$v['id'], ['inputs' => [
        'thickness_mm' => ['value' => '1.2', 'unit' => 'mm'], 'width_mm' => ['value' => '120', 'unit' => 'mm'], 'density_g_cm3' => ['value' => '7.85', 'unit' => 'g/cm3'],
        'pitch_mm' => ['value' => '640', 'unit' => 'mm'], 'parts_per_stroke' => ['value' => '1', 'unit' => 'pc/stroke'],
        'head_tail_mm' => ['value' => '1500', 'unit' => 'mm'], 'setup_mm' => ['value' => '0', 'unit' => 'mm'],
    ]], $v['version'])->assertOk()->json('data');
    spa($this)->postJson("/api/v1/planning/conversion-profile-versions/{$v['id']}/actions/submit")->assertOk();
    rtSwitch($this, $this->t, 'QCS');
    spa($this)->postJson("/api/v1/planning/conversion-profile-versions/{$v['id']}/actions/validate")->assertOk();
    $both = asApp($this->t, $prl, fn (EoraPostgresConnection $db) => $calc->theoretical($db, $f['wo']['id'], $f['today'], [$coil, ['item' => $base['id'], 'qty' => '12']]));
    expect($both['t'])->toBe('14')->and(array_column($both['materials'], 't', 'itemCode'))->toBe(['COIL-9' => '118', 'COIL-B' => '14']);
})->group('integration', 'production', 'recon');
