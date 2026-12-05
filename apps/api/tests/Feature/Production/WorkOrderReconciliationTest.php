<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * M5 step 9a (doc 42 §4, D-144 B-3/B-4/B-6, D-145 C-4/C-5, ADR-0005, BR-REC-01/03): a work order's result sums its
 * postings; PROVISIONAL while open, FINAL at the close; a FINAL indicator beyond its tolerance (item, else tenant, else
 * strict) opens one VARIANCE_BREACH case per work order.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

it('reconciles a work order: provisional while open, final at the close, breach against strict, tenant and item tolerance', function () {
    $f = prFixture($this, $this->t);
    $year = substr($f['today'], 0, 4);
    viEngineering($this, $this->t, $f);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    // all 60 KG used: L = 53,078.6 mm → T = 161; reported 150 + 5 + 3 = 158 → GYV 3 pcs (1.86 %); the nuts have no weight
    // → UMV not calculable; nothing is left at the work center, so the work order can close
    prPost($this, $f, $run['id'], ['goodQty' => '150', 'ngReworkQty' => '5', 'ngRejectQty' => '3', 'consumptions' => [
        ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '0', 'evidence' => 'S-01'],
        ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted'],
    ]])->assertCreated();
    $run = spa($this)->getJson("/api/v1/production/runs/{$run['id']}")->assertOk()->json('data');
    spa($this)->postJson("/api/v1/production/runs/{$run['id']}/actions/close", [], ['If-Match' => '"'.$run['version'].'"'])->assertOk();

    // the leader does not reconcile; the planner does, any time: PROVISIONAL while the WO is open
    spa($this)->postJson("/api/v1/traceability/work-orders/{$f['wo']['id']}/actions/reconcile")->assertForbidden();
    viFreshLogins($f['prl']);
    $ppc = rtSwitch($this, $this->t, 'PPC');
    spa($this)->postJson("/api/v1/traceability/work-orders/{$f['wo']['id']}/actions/reconcile")->assertCreated()
        ->assertJsonPath('data.versionNo', 1)->assertJsonPath('data.theoreticalQty', '161')->assertJsonPath('data.gyv', '3')
        ->assertJsonPath('data.gyvPct', '1.86')->assertJsonPath('data.gyvStatus', 'PROVISIONAL')->assertJsonPath('data.gyvBreach', null)
        ->assertJsonPath('data.umvStatus', 'NOT_CALCULABLE')->assertJsonPath('data.notFinalBecause', 'work order not closed');

    // the close reconciles: FINAL; nothing configured → strict default, any piece is a breach → one case
    $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->assertOk()->json('data');
    woAct($this, $wo['id'], 'close', $wo['version'])->assertOk()->assertJsonPath('data.status', 'CLOSED');
    $latest = fn () => spa($this)->getJson("/api/v1/query/recon.wo_results?filter[workOrderId]={$f['wo']['id']}")->assertOk()->json('data.0');
    expect($latest())->toMatchArray(['versionNo' => 2, 'gyvStatus' => 'FINAL', 'pvsStatus' => 'FINAL', 'gyvBreach' => true, 'notFinalBecause' => null,
        'caseCode' => "RC-P1-{$year}-0001"]);
    // searching and sorting by work order number (Codex on #109)
    spa($this)->getJson('/api/v1/query/recon.wo_results?q=WO-&sort=workOrderCode')->assertOk()->assertJsonCount(2, 'data');
    $case = spa($this)->getJson('/api/v1/query/recon.cases?filter[caseType]=VARIANCE_BREACH')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($case['summary'])->toContain('GYV 3 pcs (1.86 %) beyond the strict default (any piece)')->and($case['workOrderId'])->toBe($f['wo']['id']);

    // the controller sets a tenant tolerance of 5 pcs and 5 %: within it, no breach and no second case
    viFreshLogins($ppc);
    rtSwitch($this, $this->t, 'CSA');
    spa($this)->getJson('/api/v1/traceability/recon-settings')->assertOk()->assertJsonPath('data.version', 0)->assertJsonPath('data.scaleResolutionKg', '0.1');
    spa($this)->putJson('/api/v1/traceability/recon-settings', ['gyvAbsPcs' => 5, 'scaleResolutionKg' => '0.1'], ['If-Match' => '"0"'])
        ->assertStatus(422)->assertJsonValidationErrors(['gyvPct']);
    spa($this)->putJson('/api/v1/traceability/recon-settings', ['gyvAbsPcs' => 5, 'gyvPct' => '5', 'scaleResolutionKg' => '0.1'], ['If-Match' => '"0"'])
        ->assertOk()->assertJsonPath('data.gyvAbsPcs', '5')->assertJsonPath('data.version', 1);
    spa($this)->postJson("/api/v1/traceability/work-orders/{$f['wo']['id']}/actions/reconcile")->assertForbidden();
    signIn($this, $ppc, $this->t);
    spa($this)->putJson('/api/v1/traceability/recon-settings', ['scaleResolutionKg' => '0.1'], ['If-Match' => '"1"'])->assertForbidden();
    spa($this)->postJson("/api/v1/traceability/work-orders/{$f['wo']['id']}/actions/reconcile")->assertCreated()
        ->assertJsonPath('data.versionNo', 3)->assertJsonPath('data.gyvStatus', 'FINAL')->assertJsonPath('data.gyvBreach', false);

    // the planner tightens this item: 2 pcs and 1 % beat the tenant default → breach again, still one open case
    spa($this)->postJson('/api/v1/planning/plan-parameters', ['plantId' => $f['plant'], 'itemId' => $f['item']['id'], 'gyvTolAbsPcs' => 2])
        ->assertStatus(422)->assertJsonValidationErrors(['gyvTolPct']);
    spa($this)->postJson('/api/v1/planning/plan-parameters', ['plantId' => $f['plant'], 'itemId' => $f['item']['id'], 'gyvTolAbsPcs' => 2, 'gyvTolPct' => '1'])
        ->assertCreated()->assertJsonPath('data.gyvTolAbsPcs', '2');
    spa($this)->postJson("/api/v1/traceability/work-orders/{$f['wo']['id']}/actions/reconcile")->assertCreated()->assertJsonPath('data.gyvBreach', true)
        ->assertJsonPath('data.caseCode', null);
    spa($this)->getJson('/api/v1/query/recon.cases?filter[caseType]=VARIANCE_BREACH')->assertOk()->assertJsonCount(1, 'data');

    // results are never changed
    expect(fn () => asApp($this->t, (string) $ppc['id'], fn (EoraPostgresConnection $db) => $db->update(
        "update variance_results set gyv_breach = false where work_order_id = ? and scope_type = 'WORK_ORDER'", [$f['wo']['id']])))
        ->toThrow(QueryException::class);
})->group('integration', 'production', 'recon');

it('keeps a closed work order provisional while its output is Pending QC or was consumed by difference', function () {
    $f = prFixture($this, $this->t);
    // inspected output without a lot (Codex on #109): its QC cannot be told apart from other orders' at the plant
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update('update items set inspection_required = true, lot_controlled = false where id = ?', [$f['item']['id']]));
    $run = prOpen($this, $f)->assertCreated()->json('data');
    prPost($this, $f, $run['id'], ['consumptions' => [
        ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'UNMEASURED_BY_DIFFERENCE', 'evidence' => 'Scale broken'],
        ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted'],
    ]])->assertCreated();
    $run = spa($this)->getJson("/api/v1/production/runs/{$run['id']}")->assertOk()->json('data');
    spa($this)->postJson("/api/v1/production/runs/{$run['id']}/actions/close", [], ['If-Match' => '"'.$run['version'].'"'])->assertOk();
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'PPC');
    $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->assertOk()->json('data');
    woAct($this, $wo['id'], 'close', $wo['version'])->assertOk();
    $row = spa($this)->getJson("/api/v1/query/recon.wo_results?filter[workOrderId]={$f['wo']['id']}")->assertOk()->json('data.0');
    expect($row['notFinalBecause'])->toContain('90 pcs of')->toContain('(not lot-tracked) still Pending QC at the plant')->toContain('consumption by difference (RC-P1-');
    expect([$row['gyvStatus'], $row['gyvBreach']])->toBe(['NOT_CALCULABLE', null]);
    spa($this)->getJson('/api/v1/query/recon.cases?filter[caseType]=VARIANCE_BREACH')->assertOk()->assertJsonCount(0, 'data');
})->group('integration', 'production', 'recon');
