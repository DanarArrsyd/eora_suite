<?php

declare(strict_types=1);

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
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
    // the open case stays on every later version (Codex on #109)
    spa($this)->postJson("/api/v1/traceability/work-orders/{$f['wo']['id']}/actions/reconcile")->assertCreated()->assertJsonPath('data.gyvBreach', true)
        ->assertJsonPath('data.caseCode', "RC-P1-{$year}-0001");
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

it('reopens a FINAL result to PROVISIONAL when the QC release it stood on is reversed, keeping the FINAL one as history (BR-REC-05)', function () {
    $f = prFixture($this, $this->t);
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update('update items set inspection_required = true where id = ?', [$f['item']['id']]));
    viEngineering($this, $this->t, $f);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    prPost($this, $f, $run['id'], ['scrap' => [], 'consumptions' => [
        ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '0', 'evidence' => 'S-01'],
        ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted'],
    ]])->assertCreated();
    $run = spa($this)->getJson("/api/v1/production/runs/{$run['id']}")->assertOk()->json('data');
    spa($this)->postJson("/api/v1/production/runs/{$run['id']}/actions/close", [], ['If-Match' => '"'.$run['version'].'"'])->assertOk();
    // quality releases the 90 good: nothing is Pending QC any more
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'QCI');
    $pending = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select id from stock_balances where item_id = ? and stock_status = 'PENDING_QC' and qty > 0", [$f['item']['id']])->id);
    $disposition = qcDispose($this, $pending, [['outcome' => 'RELEASE', 'qty' => '90']], 'wr-qc-0001')->assertCreated()->json('data');
    rtSwitch($this, $this->t, 'PPC');
    $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->assertOk()->json('data');
    woAct($this, $wo['id'], 'close', $wo['version'])->assertOk();
    $results = fn () => spa($this)->getJson("/api/v1/query/recon.wo_results?filter[workOrderId]={$f['wo']['id']}")->assertOk()->json('data');
    expect($results()[0])->toMatchArray(['versionNo' => 1, 'notFinalBecause' => null, 'gyvStatus' => 'FINAL']);

    // the release is reversed: the 90 are Pending QC again → a new PROVISIONAL version names the reversal
    viFreshLogins();
    rtSwitch($this, $this->t, 'INV');
    $rv = rvRequest($this, $disposition['documentId'], 'wr-reverse-0001')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'QCS');
    $approved = rvApprove($this, $rv, 'wr-reverse-approve-0001')->assertCreated()->json('data');
    rtSwitch($this, $this->t, 'PPC');
    [$latest, $before] = $results();
    expect([$latest['versionNo'], $latest['gyvStatus'], $before['versionNo'], $before['gyvStatus']])->toBe([2, 'PROVISIONAL', 1, 'FINAL'])
        ->and($latest['notFinalBecause'])->toContain('90 pcs still Pending QC')->toContain("reversal {$approved['docNo']} of {$disposition['docNo']}");
})->group('integration', 'production', 'recon');

it('calculates a posting that has no result yet (posted before the indicators) instead of leaving it out of the total', function () {
    $f = prFixture($this, $this->t);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    $ids = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => [
        'consumed' => (string) $db->selectOne("select id from locations where plant_id = ? and location_type = 'V_CONSUMED'", [$f['plant']])->id,
        'produced' => (string) $db->selectOne("select id from locations where plant_id = ? and location_type = 'V_PRODUCED'", [$f['plant']])->id,
    ]);
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update('update items set lot_controlled = false where id = ?', [$f['item']['id']]));
    // straight through the posting service, as postings before migration 005800 were: no variance result
    $doc = asApp($this->t, (string) $f['prl']['id'], fn (EoraPostgresConnection $db) => app(InventoryPostingService::class)->post($db, new PostingCommand('PRODUCTION_POSTING', $f['plant'], 'wr-legacy-0001', [
        new PostingLeg('CONSUME', $f['map'], $f['coil']['id'], $f['lot'], 'UNRESTRICTED', '-10', woId: $f['wo']['id'], measurementMethod: 'WEIGHED_CONSUMED', measuredQty: '10', measurementEvidence: 'S-01'),
        new PostingLeg('CONSUME', $ids['consumed'], $f['coil']['id'], $f['lot'], 'UNRESTRICTED', '10'),
        new PostingLeg('OUTPUT_GOOD', $ids['produced'], $f['item']['id'], null, 'QC_RELEASED', '-20'),
        new PostingLeg('OUTPUT_GOOD', $f['qc'], $f['item']['id'], null, 'QC_RELEASED', '20'),
    ], sourceType: 'production_run', sourceId: $run['id']))->documentId);
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'PPC');
    spa($this)->postJson("/api/v1/traceability/work-orders/{$f['wo']['id']}/actions/reconcile")->assertCreated()
        ->assertJsonPath('data.postings', 1)->assertJsonPath('data.accountedQty', '20');
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (int) $db->selectOne(
        "select count(*) as n from variance_results where document_id = ? and scope_type = 'POSTING'", [$doc])->n))->toBe(1);
})->group('integration', 'production', 'recon');

it('stays provisional while a reversal of one of its postings waits for its decision (ADR-0005 finality)', function () {
    $f = prFixture($this, $this->t);
    viEngineering($this, $this->t, $f);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    $posted = prPost($this, $f, $run['id'], ['consumptions' => [
        ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '0', 'evidence' => 'S-01'],
        ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted'],
    ]])->assertCreated()->json('data');
    $run = spa($this)->getJson("/api/v1/production/runs/{$run['id']}")->assertOk()->json('data');
    spa($this)->postJson("/api/v1/production/runs/{$run['id']}/actions/close", [], ['If-Match' => '"'.$run['version'].'"'])->assertOk();
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'INV');
    rvRequest($this, $posted['documentId'], 'wr-pending-0001')->assertCreated();
    rtSwitch($this, $this->t, 'PPC');
    $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->assertOk()->json('data');
    woAct($this, $wo['id'], 'close', $wo['version'])->assertOk();
    $row = spa($this)->getJson("/api/v1/query/recon.wo_results?filter[workOrderId]={$f['wo']['id']}")->assertOk()->json('data.0');
    expect([$row['gyvStatus'], $row['gyvBreach']])->toBe(['PROVISIONAL', null])
        ->and($row['notFinalBecause'])->toBe("reversal requested for {$posted['docNo']}, not decided yet");
    spa($this)->getJson('/api/v1/query/recon.cases?filter[caseType]=VARIANCE_BREACH')->assertOk()->assertJsonCount(0, 'data');
})->group('integration', 'production', 'recon');

it('finds Pending QC output in lots split off the output lot (a split keeps the status)', function () {
    $f = prFixture($this, $this->t);
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update('update items set inspection_required = true where id = ?', [$f['item']['id']]));
    viEngineering($this, $this->t, $f);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    $posted = prPost($this, $f, $run['id'], ['scrap' => [], 'consumptions' => [
        ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '0', 'evidence' => 'S-01'],
        ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted'],
    ]])->assertCreated()->json('data');
    $run = spa($this)->getJson("/api/v1/production/runs/{$run['id']}")->assertOk()->json('data');
    spa($this)->postJson("/api/v1/production/runs/{$run['id']}/actions/close", [], ['If-Match' => '"'.$run['version'].'"'])->assertOk();
    // the whole 90 Pending QC is split into two child lots before inspection: the output lot itself is empty
    spa($this)->postJson('/api/v1/inventory/lot-splits', [
        'plantId' => $f['plant'], 'itemId' => $f['item']['id'], 'lotId' => $posted['lotId'], 'stockStatus' => 'PENDING_QC', 'locationId' => $f['qc'],
        'children' => [['qty' => '60'], ['qty' => '30']],
    ], ['Idempotency-Key' => 'wr-split-0001'])->assertCreated();
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'PPC');
    $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->assertOk()->json('data');
    woAct($this, $wo['id'], 'close', $wo['version'])->assertOk();
    $latest = fn () => spa($this)->getJson("/api/v1/query/recon.wo_results?filter[workOrderId]={$f['wo']['id']}&sort=-versionNo")->assertOk()->json('data.0');
    expect($latest()['notFinalBecause'])->toBe('90 pcs still Pending QC');

    // Quality releases both children; a reconcile is FINAL; reversing a child's release reopens it (Codex on #109)
    rtSwitch($this, $this->t, 'QCI');
    $lines = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => array_column($db->select(
        "select b.id, trim_scale(b.qty)::text as q from stock_balances b where b.item_id = ? and b.stock_status = 'PENDING_QC' and b.qty > 0 order by b.qty desc",
        [$f['item']['id']]), 'q', 'id'));
    $released = [];
    foreach ($lines as $line => $qty) {
        $released[] = qcDispose($this, $line, [['outcome' => 'RELEASE', 'qty' => $qty]], "wr-split-qc-{$qty}")->assertCreated()->json('data');
    }
    rtSwitch($this, $this->t, 'PPC');
    spa($this)->postJson("/api/v1/traceability/work-orders/{$f['wo']['id']}/actions/reconcile")->assertCreated()->assertJsonPath('data.notFinalBecause', null);
    rtSwitch($this, $this->t, 'INV');
    $rv = rvRequest($this, $released[0]['documentId'], 'wr-split-rv-0001')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'QCS');
    rvApprove($this, $rv, 'wr-split-rv-approve-0001')->assertCreated();
    rtSwitch($this, $this->t, 'PPC');
    expect($latest()['notFinalBecause'])->toContain('60 pcs still Pending QC');
})->group('integration', 'production', 'recon');

it('takes engineering data validated after the posting: a reconcile recalculates a not calculable posting', function () {
    // the balance of the coil alone: without processes the nuts, which have no weight, may be left out (D-175)
    config(['eora.process_stages' => false]);
    $f = prFixture($this, $this->t);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    // posted before any profile or net weight: everything not calculable
    prPost($this, $f, $run['id'], ['noScrap' => true, 'scrap' => [], 'consumptions' => [
        ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '12', 'evidence' => 'S-01'],
    ]])->assertCreated();
    viEngineering($this, $this->t, $f);
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'PPC');
    // C = 48 KG → T = 128; UMV = 48 − 98 × 0.29 = 19.58 kg ("No scrap" kept from the posting)
    spa($this)->postJson("/api/v1/traceability/work-orders/{$f['wo']['id']}/actions/reconcile")->assertCreated()
        ->assertJsonPath('data.theoreticalQty', '128')->assertJsonPath('data.gyvStatus', 'PROVISIONAL')
        ->assertJsonPath('data.umvKg', '19.58')->assertJsonPath('data.missing', null);
})->group('integration', 'production', 'recon');

it('D-165 W-8: a repair and the QC of repaired goods never reopen a FINAL result', function () {
    $f = prFixture($this, $this->t);
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update('update items set inspection_required = true where id = ?', [$f['item']['id']]));
    viEngineering($this, $this->t, $f);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    prPost($this, $f, $run['id'], ['scrap' => [], 'consumptions' => [
        ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '0', 'evidence' => 'S-01'],
        ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted'],
    ]])->assertCreated();
    $run = spa($this)->getJson("/api/v1/production/runs/{$run['id']}")->assertOk()->json('data');
    spa($this)->postJson("/api/v1/production/runs/{$run['id']}/actions/close", [], ['If-Match' => '"'.$run['version'].'"'])->assertOk();
    $line = fn (string $status) => (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        'select id from stock_balances where item_id = ? and stock_status = ? and qty > 0', [$f['item']['id'], $status]))->id;
    viFreshLogins($f['prl']);
    $qci = rtSwitch($this, $this->t, 'QCI');
    qcDispose($this, $line('PENDING_QC'), [['outcome' => 'RELEASE', 'qty' => '90']], 'wr-rw-0001')->assertCreated();
    $ppc = rtSwitch($this, $this->t, 'PPC');
    $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->assertOk()->json('data');
    woAct($this, $wo['id'], 'close', $wo['version'])->assertOk();
    $results = fn () => spa($this)->getJson("/api/v1/query/recon.wo_results?filter[workOrderId]={$f['wo']['id']}")->assertOk()->json('data');
    expect($results()[0])->toMatchArray(['versionNo' => 1, 'gyvStatus' => 'FINAL']);

    viFreshLogins($qci, $ppc);
    rtSwitch($this, $this->t, 'RPR');
    $order = spa($this)->postJson('/api/v1/production/rework-orders', ['stockLineId' => $line('REWORK'), 'qty' => '5'], ['Idempotency-Key' => 'wr-rw-0002'])->assertCreated()->json('data.id');
    spa($this)->postJson("/api/v1/production/rework-orders/{$order}/postings", ['goodQty' => '5'], ['Idempotency-Key' => 'wr-rw-0003'])->assertCreated();
    // repaired goods waiting for QC, then their release reversed: the work order's own output is all decided
    spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
    signIn($this, $qci, $this->t);
    $disposition = qcDispose($this, $line('PENDING_QC'), [['outcome' => 'RELEASE', 'qty' => '5']], 'wr-rw-0004')->assertCreated()->json('data.documentId');
    viFreshLogins($qci, $ppc);
    rtSwitch($this, $this->t, 'INV');
    $rv = rvRequest($this, $disposition, 'wr-rw-0005')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'QCS');
    rvApprove($this, $rv, 'wr-rw-0006')->assertCreated();
    spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
    signIn($this, $ppc, $this->t);
    expect($results())->toHaveCount(1)->and($results()[0])->toMatchArray(['gyvStatus' => 'FINAL', 'notFinalBecause' => null]);
})->group('integration', 'production', 'recon');
