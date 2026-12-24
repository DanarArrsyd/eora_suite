<?php

declare(strict_types=1);

use App\Modules\Traceability\Variance\VarianceCalculator;
use App\Platform\Database\EoraPostgresConnection;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A22 PR-1 task 7 (doc 58 P-11, D-173): the work order of a part with several processes counts what came into it against the
 * last process's Good and every NG. A piece missing between two processes is counted once, and kilograms once.
 */

/** 363.5 KG of coil allow 1000 blanks: (363.5 / 0.0011304 - 1500) / 320. Ends signed in as the production leader. */
function pvFixture(object $test, array $t): array
{
    $f = psFixture($test, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']]);
    psIssue($test, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '363.5']], 'pv-issue-coil')->assertCreated();
    psClear();
    $f['prl'] = rtSwitch($test, $t, 'PRL');
    viEngineering($test, $t, $f);
    psClear();
    $stage = psStages($t, $f['wo']['id'])[0];

    return $f + ['blankItem' => $stage['output_item_id'], 'blankRun' => psRun($test, $t, $f, 1)->assertCreated()->json('data.id')];
}

/** The latest result of each posting of the work order, oldest first. */
function pvPostings(array $t, string $wo): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(fn (object $r) => (array) $r, $db->select(
        "select v.formula_code, trim_scale(v.t)::text as t, trim_scale(v.gyv)::text as gyv, v.pvs_status, v.umv_status, trim_scale(v.ckg)::text as ckg from variance_results v
           join inventory_documents d on d.id = v.document_id where v.work_order_id = ? and v.scope_type = 'POSTING' order by d.posted_at, v.version_no", [$wo])));
}

/** A validated net weight of 0.4 KG for the blanks. Ends signed in as the production leader. */
function pvBlankWeight(object $test, array $t, array $f): void
{
    psClear();
    rtSwitch($test, $t, 'SUP');
    $w = spa($test)->postJson('/api/v1/planning/item-weights', ['itemId' => $f['blankItem'], 'effectiveFrom' => rtDay($t), 'netWeightKg' => 0.4])->assertCreated()->json('data');
    spa($test)->postJson("/api/v1/planning/item-weights/{$w['id']}/actions/submit")->assertOk();
    rtSwitch($test, $t, 'QCS');
    spa($test)->postJson("/api/v1/planning/item-weights/{$w['id']}/actions/validate")->assertOk();
    signIn($test, $f['prl'], $t);
}

function pvReconcile(object $test, array $t, array $f): array
{
    psClear();
    rtSwitch($test, $t, 'PPC');

    return spa($test)->postJson("/api/v1/traceability/work-orders/{$f['wo']['id']}/actions/reconcile")->assertCreated()->json('data');
}

it('counts 50 missing blanks once: nothing at blanking, 50 at bending, 50 on the work order; good is 800', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pvFixture($this, $t);
    pvBlankWeight($this, $t, $f);
    $lot = psPost($this, $f['blankRun'], [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '1000'], 'pv-blank-0001')->assertCreated()->json('data.lotId');
    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    psPost($this, $bend, [$f['blankItem'] => [$lot, '150']], ['goodQty' => '800'], 'pv-bend-0001')->assertCreated()->assertJsonPath('data.difference.qty', '50');
    $rows = pvPostings($t, $f['wo']['id']);
    expect(array_column($rows, 'gyv'))->toBe(['0', '50'])->and(array_column($rows, 't'))->toBe(['1000', '850'])->and($rows[1]['formula_code'])->toBe('STAGE_V1')
        ->and(array_column($rows, 'pvs_status'))->toBe(['NOT_CALCULABLE', 'NOT_CALCULABLE'])->and(array_column($rows, 'umv_status'))->toBe(['NOT_CALCULABLE', 'NOT_CALCULABLE']);

    array_map(fn (string $r) => psCloseRun($this, $r), [$f['blankRun'], $bend]);
    $asked = psReturn($this, $f, $f['blankItem'], $lot, '150', 'pv-ret-0001')->assertCreated()->json('data.documentId');
    psClear();
    rtSwitch($this, $t, 'MAT');
    // the stored blanks leave the work order in pieces and, at their own net weight, in kilograms: 363.5 - 150 x 0.4 - 800 x 0.29
    psReceiveReturn($this, $f, $asked, '150', 'pv-rec-0001')->assertCreated();
    $r = pvReconcile($this, $t, $f);
    expect($r)->toMatchArray(['theoreticalQty' => '850', 'gyv' => '50', 'goodQty' => '800', 'umvKg' => '71.5']);
    // a result per process is calculated once, not again by every reconciliation
    expect(pvPostings($t, $f['wo']['id']))->toHaveCount(2);

    psClear();
    rtSwitch($this, $t, 'QCI');
    $pending = (string) AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne("select id from stock_balances where item_id = ? and stock_status = 'PENDING_QC' and qty > 0", [$f['item']['id']])->id);
    qcDispose($this, $pending, [['outcome' => 'RELEASE', 'qty' => '800']], 'pv-qc-0001')->assertCreated();
    rtSwitch($this, $t, 'PPC');
    // beyond the strict tolerance: one case at the close, not one per process
    $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->json('data');
    woAct($this, $wo['id'], 'close', $wo['version'])->assertOk();
    $case = spa($this)->getJson('/api/v1/query/recon.cases?filter[caseType]=VARIANCE_BREACH')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($case['summary'])->toContain('GYV 50 pcs');
})->group('integration', 'production', 'recon');

it('weighs what came in as raw material against the last process, never the pieces in between', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pvFixture($this, $t);
    $lot = psPost($this, $f['blankRun'], [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '1000'], 'pv-kg-blank')->assertCreated()->json('data.lotId');
    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    psPost($this, $bend, [$f['blankItem'] => [$lot, '0']], ['goodQty' => '980', 'ngRejectQty' => '20'], 'pv-kg-bend')->assertCreated();
    // 363.5 KG in, 1000 x 0.29 KG out: 73.5 KG
    expect(pvReconcile($this, $t, $f))->toMatchArray(['theoreticalQty' => '1000', 'gyv' => '0', 'goodQty' => '980', 'umvStatus' => 'PROVISIONAL', 'umvKg' => '73.5']);
})->group('integration', 'production', 'recon');

it('has no kilograms when a rejected blank has no net weight, and says so', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pvFixture($this, $t);
    $lot = psPost($this, $f['blankRun'], [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '990', 'ngRejectQty' => '10'], 'pv-ng-blank')->assertCreated()->json('data.lotId');
    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    psPost($this, $bend, [$f['blankItem'] => [$lot, '0']], ['goodQty' => '990'], 'pv-ng-bend')->assertCreated();
    $r = pvReconcile($this, $t, $f);
    expect($r)->toMatchArray(['theoreticalQty' => '1000', 'gyv' => '0', 'goodQty' => '990', 'umvStatus' => 'NOT_CALCULABLE', 'umvKg' => null])
        ->and(json_encode($r))->toContain('net weight of DMO001-BLANK')->not->toContain('worked out for the whole work order');
})->group('integration', 'production', 'recon');

it('weighs repaired blanks once: out as NG, back at the line, out again in the part', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pvFixture($this, $t);
    pvBlankWeight($this, $t, $f);
    $lot = psPost($this, $f['blankRun'], [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '990', 'ngReworkQty' => '10'], 'pv-rw-blank')->assertCreated()->json('data.lotId');
    $line = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("select id from stock_balances where item_id = ? and stock_status = 'REWORK'", [$f['blankItem']])->id);
    $order = spa($this)->postJson('/api/v1/production/rework-orders', ['stockLineId' => $line, 'qty' => '10'], ['Idempotency-Key' => 'pv-rwo-0001'])->assertCreated()->json('data');
    spa($this)->postJson("/api/v1/production/rework-orders/{$order['id']}/postings", ['goodQty' => '10'], ['Idempotency-Key' => 'pv-rwk-0001'])->assertCreated();
    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    psPost($this, $bend, [$f['blankItem'] => [$lot, '0']], ['goodQty' => '1000'], 'pv-rw-bend')->assertCreated();
    expect(pvReconcile($this, $t, $f))->toMatchArray(['theoreticalQty' => '1000', 'gyv' => '0', 'goodQty' => '1000', 'umvKg' => '73.5']);
})->group('integration', 'production', 'recon');

it('takes blanks scrapped with the close out of the pieces and the kilograms', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pvFixture($this, $t);
    pvBlankWeight($this, $t, $f);
    $lot = psPost($this, $f['blankRun'], [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '1000'], 'pv-ex-blank')->assertCreated()->json('data.lotId');
    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    psPost($this, $bend, [$f['blankItem'] => [$lot, '200']], ['goodQty' => '800'], 'pv-ex-bend')->assertCreated();
    array_map(fn (string $r) => psCloseRun($this, $r), [$f['blankRun'], $bend]);
    psClear();
    rtSwitch($this, $t, 'PPC');
    $asked = spa($this)->postJson("/api/v1/planning/work-orders/{$f['wo']['id']}/close-exceptions", ['reason' => 'Blanks are rusty'], ['Idempotency-Key' => 'pv-ex-ask-01'])->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'CSA');
    spa($this)->postJson("/api/v1/planning/wo-close-exceptions/{$asked}/approve", [], ['Idempotency-Key' => 'pv-ex-ok-001'])->assertSuccessful();
    // 363.5 - 200 x 0.4 - 800 x 0.29
    expect(pvReconcile($this, $t, $f))->toMatchArray(['theoreticalQty' => '800', 'gyv' => '0', 'goodQty' => '800', 'umvKg' => '51.5']);
})->group('integration', 'production', 'recon');

it('counts blanks adjusted at the line: found ones came in, missing ones are a difference', function (string $direction, string $good, string $t0, string $gyv, string $umv) {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pvFixture($this, $t);
    pvBlankWeight($this, $t, $f);
    $lot = psPost($this, $f['blankRun'], [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '1000'], 'pv-adj-blank')->assertCreated()->json('data.lotId');
    $line = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("select id from locations where code = 'MAP-PRS-01'")->id);
    psClear();
    rtSwitch($this, $t, 'INV');
    $asked = spa($this)->postJson('/api/v1/inventory/adjustments', ['plantId' => $f['plant'], 'itemId' => $f['blankItem'], 'lotId' => $lot, 'locationId' => $line, 'stockStatus' => 'UNRESTRICTED',
        'direction' => $direction, 'qty' => '50', 'reasonCode' => 'COUNT_CORRECTION', 'workOrderId' => $f['wo']['id']], ['Idempotency-Key' => 'pv-adj-0001'])->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'CSA');
    adApprove($this, $asked, 'pv-adj-ok-01')->assertSuccessful();
    signIn($this, $f['prl'], $t);
    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    psPost($this, $bend, [$f['blankItem'] => [$lot, '0']], ['goodQty' => $good], 'pv-adj-bend')->assertCreated();
    expect(pvReconcile($this, $t, $f))->toMatchArray(['theoreticalQty' => $t0, 'gyv' => $gyv, 'goodQty' => $good, 'umvKg' => $umv]);
})->with(['50 more' => ['PLUS', '1050', '1050', '0', '79'], '50 fewer' => ['MINUS', '950', '1000', '50', '88']])->group('integration', 'production', 'recon');

it('lets the pieces used decide what a process allows, whatever its other materials do', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pvFixture($this, $t);
    // 181.75 KG of coil alone would allow about 499
    $theory = asApp($t, (string) $f['prl']['id'], fn (EoraPostgresConnection $db) => app(VarianceCalculator::class)->theoretical($db, $f['wo']['id'], rtDay($t),
        [['item' => $f['coil']['id'], 'qty' => '181.75'], ['item' => $f['blankItem'], 'qty' => '850']]));
    expect([$theory['t'], $theory['formula'], count($theory['materials'])])->toBe(['850', 'STAGE_V1', 2]);
})->group('integration', 'production', 'recon');

it('keeps yield and kilograms per result when only one process of the part is counted', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK', 'isCountPoint' => false], ['stepKey' => 'BEND']]);
    psIssue($this, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '363.5']], 'pv-one-issue')->assertCreated();
    psClear();
    $f['prl'] = rtSwitch($this, $t, 'PRL');
    viEngineering($this, $t, $f);
    expect(psStages($t, $f['wo']['id']))->toHaveCount(1);
    $run = psRun($this, $t, $f, 1)->assertCreated()->json('data.id');
    psPost($this, $run, [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '1000'], 'pv-one-post')->assertCreated();
    expect(pvPostings($t, $f['wo']['id'])[0])->toMatchArray(['gyv' => '0', 'pvs_status' => 'PROVISIONAL', 'umv_status' => 'PROVISIONAL'])
        ->and(pvReconcile($this, $t, $f))->toMatchArray(['theoreticalQty' => '1000', 'gyv' => '0', 'goodQty' => '1000', 'umvKg' => '73.5']);
})->group('integration', 'production', 'recon');
