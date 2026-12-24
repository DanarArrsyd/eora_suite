<?php

declare(strict_types=1);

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
    // the stored blanks leave the work order in pieces and, at their own net weight, in kilograms
    psReceiveReturn($this, $f, $asked, '150', 'pv-rec-0001')->assertCreated();
    $r = pvReconcile($this, $t, $f);
    expect($r)->toMatchArray(['theoreticalQty' => '850', 'gyv' => '50', 'goodQty' => '800', 'umvStatus' => 'NOT_CALCULABLE']);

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
