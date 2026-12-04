<?php

declare(strict_types=1);

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * M5 step 7 (doc 42, D-144 B-1, ADR-0003 §3): consumption by difference takes no quantity, consumes everything the work
 * order has of the lot at the work center, needs a reason, makes the posting provisional and opens a reconciliation case
 * UNMEASURED_CONSUMPTION in the same transaction.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

it('consumes by difference everything the work order has of the lot, and opens an unmeasured consumption case', function () {
    $f = prFixture($this, $this->t);
    $year = substr($f['today'], 0, 4);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    $byDifference = fn (array $line) => ['consumptions' => [
        $line + ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'UNMEASURED_BY_DIFFERENCE', 'evidence' => 'Scale broken this shift'],
        ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted by hand'],
    ]];

    // no quantity is typed, and the reason is required
    prPost($this, $f, $run['id'], $byDifference(['qty' => '10']), 'pr-diff-0001')->assertStatus(422)->assertJsonValidationErrors(['consumptions.0.qty']);
    prPost($this, $f, $run['id'], $byDifference(['evidence' => 'no']), 'pr-diff-0002')->assertStatus(422)->assertJsonValidationErrors(['consumptions.0.evidence']);
    // a measured method still needs its quantity
    prPost($this, $f, $run['id'], ['consumptions' => [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'evidence' => 'S-01']]], 'pr-diff-0003')
        ->assertStatus(422)->assertJsonValidationErrors(['consumptions.0.qty']);

    $posted = prPost($this, $f, $run['id'], $byDifference([]), 'pr-diff-0004')->assertCreated()->json('data');
    prPost($this, $f, $run['id'], $byDifference([]), 'pr-diff-0004')->assertOk()->assertJsonPath('data.replayed', true);
    // all 60 KG the work order had at the work center are consumed: nothing of the coil is left there
    expect(prStock($this->t, $f['coil']['id']))->toBe(['RM-01 / UNRESTRICTED' => '20']);
    $leg = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select measurement_method, measured_qty, measurement_evidence, trim_scale(-qty_signed)::text as used from inventory_movements
          where document_id = ? and movement_code = 'CONSUME' and qty_signed < 0 and item_id = ?",
        [$posted['documentId'], $f['coil']['id']],
    ));
    expect([$leg->measurement_method, $leg->measured_qty, $leg->measurement_evidence, $leg->used])
        ->toBe(['UNMEASURED_BY_DIFFERENCE', null, 'Scale broken this shift', '60']);

    // the posting is provisional and names its case; the case is opened once, as required
    spa($this)->getJson("/api/v1/query/production.postings?filter[runId]={$run['id']}")->assertOk()
        ->assertJsonPath('data.0.provisional', true)->assertJsonPath('data.0.reconCaseCode', "RC-P1-{$year}-0001");
    $case = spa($this)->getJson("/api/v1/query/recon.cases?filter[workOrderId]={$f['wo']['id']}")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', "RC-P1-{$year}-0001")->assertJsonPath('data.0.caseType', 'UNMEASURED_CONSUMPTION')
        ->assertJsonPath('data.0.status', 'REQUIRED')->assertJsonPath('data.0.documentId', $posted['documentId'])->assertJsonPath('data.0.runId', $run['id'])
        ->json('data.0');
    expect($case['summary'])->toContain('COIL-9')->toContain('60 KG')->toContain('Scale broken this shift');
    // searching by case or work order number works (the count runs on the filter scope)
    spa($this)->getJson('/api/v1/query/recon.cases?q=RC-P1')->assertOk()->assertJsonCount(1, 'data');
    spa($this)->getJson('/api/v1/query/recon.cases?q='.urlencode((string) $case['workOrderCode']))->assertOk()->assertJsonCount(1, 'data');
    // a measured posting opens no case
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (int) $db->selectOne(
        "select count(*) as n from outbox_events where event_type = 'recon.case_opened' and aggregate_id = ?", [$case['id']])->n))->toBe(1);

    // who may read cases: the inventory controller yes, an operator no
    rtSwitch($this, $this->t, 'INV');
    spa($this)->getJson('/api/v1/query/recon.cases')->assertOk()->assertJsonCount(1, 'data');
    rtSwitch($this, $this->t, 'OPR');
    spa($this)->getJson('/api/v1/query/recon.cases')->assertForbidden();
})->group('integration', 'production', 'recon');

it('keeps a measured posting final: no case, not provisional', function () {
    $f = prFixture($this, $this->t);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    prPost($this, $f, $run['id'])->assertCreated();
    spa($this)->getJson("/api/v1/query/production.postings?filter[runId]={$run['id']}")->assertOk()
        ->assertJsonPath('data.0.provisional', false)->assertJsonPath('data.0.reconCaseCode', null);
    spa($this)->getJson('/api/v1/query/recon.cases')->assertOk()->assertJsonCount(0, 'data');
})->group('integration', 'production', 'recon');

it('refuses in the database a by-difference posting without its case, a measured quantity on it, or a lot left behind', function () {
    $f = prFixture($this, $this->t);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    $ids = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => [
        'consumed' => (string) $db->selectOne("select id from locations where plant_id = ? and location_type = 'V_CONSUMED'", [$f['plant']])->id,
        'produced' => (string) $db->selectOne("select id from locations where plant_id = ? and location_type = 'V_PRODUCED'", [$f['plant']])->id,
    ]);
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update('update items set lot_controlled = false where id = ?', [$f['item']['id']]));
    $prl = (string) $f['prl']['id'];
    $legs = fn (string $qty, ?string $measured) => [
        new PostingLeg('CONSUME', $f['map'], $f['coil']['id'], $f['lot'], 'UNRESTRICTED', '-'.$qty, woId: $f['wo']['id'],
            measurementMethod: 'UNMEASURED_BY_DIFFERENCE', measuredQty: $measured, measurementEvidence: 'Scale broken'),
        new PostingLeg('CONSUME', $ids['consumed'], $f['coil']['id'], $f['lot'], 'UNRESTRICTED', $qty),
        new PostingLeg('OUTPUT_GOOD', $ids['produced'], $f['item']['id'], null, 'QC_RELEASED', '-1'),
        new PostingLeg('OUTPUT_GOOD', $f['qc'], $f['item']['id'], null, 'QC_RELEASED', '1'),
    ];
    $refused = function (array $legs, string $key, string $why) use ($f, $run, $prl) {
        try {
            asApp($this->t, $prl, fn (EoraPostgresConnection $db) => app(InventoryPostingService::class)->post($db,
                new PostingCommand('PRODUCTION_POSTING', $f['plant'], $key, $legs, sourceType: 'production_run', sourceId: $run['id'])));
            $this->fail("posted: {$why}");
        } catch (DomainProblem $e) {
            expect($e->errorCode)->toBe('POSTING_REFUSED', $why);
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23514', $why);
        }
    };
    $refused($legs('60', null), 'pr-direct-diff-0001', 'no case opened');
    $refused($legs('60', '0'), 'pr-direct-diff-0002', 'a measured quantity on a by-difference leg');
    $refused($legs('50', null), 'pr-direct-diff-0003', '10 KG left behind');
    // a case is opened as required, for a posting of its own run and work order
    $refused2 = fn (string $sql, array $bindings, string $why) => expect(fn () => asApp($this->t, $prl, fn (EoraPostgresConnection $db) => $db->insert($sql, $bindings)))
        ->toThrow(QueryException::class, null, $why);
    $refused2("insert into recon_cases (tenant_id, plant_id, case_no, case_type, status, work_order_id, run_id, document_id, summary)
               values (?, ?, 'RC-P1-2026-9999', 'UNMEASURED_CONSUMPTION', 'CLOSED', ?, ?, null, 'closed at once')",
        [$this->t['tenant'], $f['plant'], $f['wo']['id'], $run['id']], 'opened closed, without a posting');
    expect(prStock($this->t, $f['coil']['id']))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '60', 'RM-01 / UNRESTRICTED' => '20']);
})->group('integration', 'production', 'recon');
