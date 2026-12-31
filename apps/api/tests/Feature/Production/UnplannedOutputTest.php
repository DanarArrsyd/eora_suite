<?php

declare(strict_types=1);

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A15 PR-1 (doc 49, D-162): production reports output made without a work order. The report drafts and releases an
 * UNPLANNED work order, re-allocates the consumed material at the work center from the running work order it was issued
 * to, posts the output through the normal production posting, closes the run and the work order; planning or another
 * production leader reviews it, never the reporter.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

/** The production fixture plus the approved BOM–routing map of the part (U-3); ends signed in as the production leader. */
function upFixture(object $test, array $t): array
{
    $f = prFixture($test, $t);
    rtSwitch($test, $t, 'SUP');
    $map = spa($test)->postJson('/api/v1/planning/bom-routing-maps', ['bomVersionId' => $f['bom']['id'], 'routingVersionId' => $f['rv']['id']])->assertCreated()->json('data');
    $detail = spa($test)->getJson("/api/v1/planning/bom-routing-maps/{$map['id']}")->assertOk()->json('data');
    $operation = $detail['operations'][0]['id'];
    spa($test)->putJson("/api/v1/planning/bom-routing-maps/{$map['id']}/lines", ['lines' => array_map(
        fn ($l) => ['bomLineId' => $l['bomLineId'], 'routingOperationId' => $operation], $detail['bomLines'])], ['If-Match' => '"'.$map['version'].'"'])->assertOk();
    spa($test)->postJson("/api/v1/planning/bom-routing-maps/{$map['id']}/actions/submit")->assertOk();
    rtSwitch($test, $t, 'CSA');
    spa($test)->postJson("/api/v1/planning/bom-routing-maps/{$map['id']}/actions/approve")->assertOk();
    signIn($test, $f['prl'], $t);

    return $f;
}

function upReport(object $test, array $f, array $body = [], string $key = 'up-report-0001')
{
    return spa($test)->postJson('/api/v1/production/unplanned-reports', $body + [
        'workCenterId' => $f['wc']['id'],
        'itemId' => $f['item']['id'],
        'reasonCode' => 'MATERIAL_REMNANT',
        'consumptions' => [
            ['sourceWorkOrderId' => $f['wo']['id'], 'itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_CONSUMED', 'qty' => '10', 'evidence' => 'Scale S-01'],
            ['sourceWorkOrderId' => $f['wo']['id'], 'itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '150', 'evidence' => 'Counted by hand'],
        ],
        'goodQty' => '20', 'ngRejectQty' => '1', 'noScrap' => true,
        // the part of the fixture has two processes, both at the press line (D-177)
        'finishedProcesses' => ['Blanking', 'Final inspection'],
    ], ['Idempotency-Key' => $key]);
}

/** @return array{int, int} unplanned work orders and reports */
function upWritten(array $t): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => [
        (int) $db->selectOne("select count(*) as n from work_orders where reason_code = 'UNPLANNED'")->n,
        (int) $db->selectOne('select count(*) as n from unplanned_output_reports')->n,
    ]);
}

/** @return array<string, string> "work order / item code" => what each work order has at Material at Production */
function upAtProduction(array $t): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column($db->select(
        "select w.wo_no || ' / ' || i.code as k, trim_scale(sum(m.qty_signed))::text as q from inventory_movements m join locations l on l.id = m.location_id
           join work_orders w on w.id = m.wo_id join items i on i.id = m.item_id where l.location_type = 'MAT_AT_PROD' group by 1 order by 1",
    ), 'q', 'k'));
}

it('reports output without a work order: unplanned WO, material re-allocated, output posted, run closed, WO production complete (D-162)', function () {
    $f = upFixture($this, $this->t);
    $year = substr($f['today'], 0, 4);
    $wo = (string) $f['wo']['code'];
    // D-162 (1): an operator reports it (they cannot post a run of a planned work order)
    rtSwitch($this, $this->t, 'OPR');
    $report = upReport($this, $f)->assertCreated()
        ->assertJsonPath('data.reportNo', "UPO-P1-{$year}-0001")->assertJsonPath('data.reasonCode', 'MATERIAL_REMNANT')
        ->assertJsonPath('data.workOrderStatus', 'PRODUCTION_COMPLETE')->assertJsonPath('data.qty', '21')->assertJsonPath('data.reviewStatus', 'PENDING')
        ->json('data');
    expect($report['woNo'])->toStartWith("WO-P1-{$year}-")->and($report['runNo'])->toStartWith("RUN-P1-{$year}-")->and($report['postingDocNo'])->toStartWith("PRD-P1-{$year}-")
        ->and($report['reviewDueDate'] > $report['productionDate'])->toBeTrue();
    // a retry answers with the same report; another request under the key is refused
    upReport($this, $f)->assertOk()->assertJsonPath('data.id', $report['id']);
    upReport($this, $f, ['goodQty' => '19'])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

    // U-4: 10 KG coil and 50 nuts moved from the running WO and were consumed; what is left stays with it
    expect(upAtProduction($this->t))->toBe(["{$wo} / COIL-9" => '50', "{$wo} / NUT-9" => '150', "{$report['woNo']} / COIL-9" => '0', "{$report['woNo']} / NUT-9" => '0'])
        ->and(prStock($this->t, $f['coil']['id']))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '50', 'RM-01 / UNRESTRICTED' => '20'])
        // U-7: the output takes the normal path (not inspected: QC released; NG to the NG area)
        ->and(prStock($this->t, $f['item']['id']))->toBe(['NG-01 / REJECTED' => '1', 'QC-01 / QC_RELEASED' => '20']);
    $legs = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->select(
        "select m.movement_code, w.wo_no, trim_scale(m.qty_signed)::text as q from inventory_movements m join inventory_documents d on d.id = m.document_id
           join work_orders w on w.id = m.wo_id join items i on i.id = m.item_id where d.doc_type = 'MAT_REALLOCATE' and i.code = 'COIL-9' order by m.qty_signed",
    ));
    expect(array_map(fn ($l) => [$l->movement_code, $l->wo_no, $l->q], $legs))->toBe([['RETURN_FROM_PROD', $wo, '-10'], ['ISSUE_TO_PROD', $report['woNo'], '10']]);
    // U-8: production complete is never open supply; its reason is UNPLANNED; the RAL note keeps what was measured (ADR-0003)
    spa($this)->getJson("/api/v1/planning/work-orders/{$report['workOrderId']}")->assertOk()->assertJsonPath('data.reasonCode', 'UNPLANNED')->assertJsonPath('data.status', 'PRODUCTION_COMPLETE');
    $note = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("select note from inventory_documents where doc_type = 'MAT_REALLOCATE'")->note);
    expect($note)->toContain('COUNTED_REMAINING 150 PCS')->toContain('WEIGHED_CONSUMED 10 KG');
    // the same key from another reporter is not theirs to replay
    rtSwitch($this, $this->t, 'OPR');
    upReport($this, $f)->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    spa($this)->getJson("/api/v1/production/unplanned-reports/{$report['id']}")->assertOk()->assertJsonPath('data.postingDocumentId', $report['postingDocumentId']);
})->group('integration', 'production');

it('is reviewed once by planning or another production leader, never by the reporter (U-5)', function () {
    $f = upFixture($this, $this->t);
    $report = upReport($this, $f)->assertCreated()->json('data');
    $review = fn (array $body, ?int $version = null) => spa($this)->postJson("/api/v1/production/unplanned-reports/{$report['id']}/actions/review", $body,
        ['If-Match' => '"'.($version ?? $report['version']).'"']);
    // the reporter (production leader) does not review their own report
    $review(['decision' => 'ACCEPTED'])->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');
    rtSwitch($this, $this->t, 'QCI');
    $review(['decision' => 'ACCEPTED'])->assertForbidden();
    rtSwitch($this, $this->t, 'PPC');
    $review(['decision' => 'CORRECTION_NEEDED'])->assertStatus(422)->assertJsonValidationErrors(['note']);
    $review(['decision' => 'ACCEPTED'], $report['version'] + 5)->assertStatus(412);
    $review(['decision' => 'CORRECTION_NEEDED', 'note' => 'Good is 18, two were NG'])->assertOk()
        ->assertJsonPath('data.reviewStatus', 'CORRECTION_NEEDED')->assertJsonPath('data.reviewNote', 'Good is 18, two were NG');
    $review(['decision' => 'ACCEPTED'], $report['version'] + 1)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
})->group('integration', 'production');

it('refuses what the report cannot do, and writes nothing then', function () {
    $f = upFixture($this, $this->t);
    $bare = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne(
        "insert into items (tenant_id, code, name, item_type, base_uom_id) values (?, 'FG-NOBOM', 'No BOM part', 'FINISHED', (select base_uom_id from items where id = ?)) returning id",
        [$this->t['tenant'], $f['item']['id']],
    )->id);
    upReport($this, $f, [], 'up')->assertStatus(400)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REQUIRED');
    upReport($this, $f, ['itemId' => $bare], 'up-report-0002')->assertStatus(409)->assertJsonPath('code', 'WO_MASTER_MISSING');
    upReport($this, $f, ['reasonCode' => 'OTHER'], 'up-report-0003')->assertStatus(422)->assertJsonValidationErrors(['note']);
    upReport($this, $f, ['goodQty' => '0', 'ngRejectQty' => null], 'up-report-0004')->assertStatus(422)->assertJsonValidationErrors(['goodQty']);
    upReport($this, $f, ['consumptions' => [['sourceWorkOrderId' => $f['wo']['id'], 'itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_CONSUMED', 'qty' => '61', 'evidence' => 'S-01']]],
        'up-report-0005')->assertStatus(409)->assertJsonPath('code', 'INSUFFICIENT_STOCK');
    upReport($this, $f, ['consumptions' => [['sourceWorkOrderId' => $f['wo']['id'], 'itemId' => $f['scrapItem'], 'method' => 'WEIGHED_CONSUMED', 'qty' => '1', 'evidence' => 'S-01']]],
        'up-report-0006')->assertStatus(422)->assertJsonValidationErrors(['consumptions.0.itemId']);
    rtSwitch($this, $this->t, 'QCI');
    upReport($this, $f, [], 'up-report-0007')->assertForbidden();
    $left = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => [
        (int) $db->selectOne("select count(*) as n from work_orders where reason_code = 'UNPLANNED'")->n,
        (int) $db->selectOne('select count(*) as n from unplanned_output_reports')->n,
    ]);
    expect($left)->toBe([0, 0])->and(prStock($this->t, $f['coil']['id']))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '60', 'RM-01 / UNRESTRICTED' => '20']);
})->group('integration', 'production');

it('refuses in the database an unplanned path outside the report (D-162)', function () {
    $f = upFixture($this, $this->t);
    $refused = function (Closure $attempt, string $why) {
        try {
            $attempt();
            $this->fail("accepted: {$why}");
        } catch (DomainProblem $e) {
            expect($e->errorCode)->toBe('POSTING_REFUSED', $why);
        } catch (QueryException $e) {
            expect($e->getCode())->toBeIn(['23514', '42501'], $why);
        }
    };
    $prl = (string) $f['prl']['id'];
    $insert = fn (EoraPostgresConnection $db) => $db->insert(
        "insert into work_orders (tenant_id, plant_id, wo_no, item_id, uom_id, qty, due_date, reason_code) values (?, ?, 'WO-UP-X', ?, (select base_uom_id from items where id = ?), 1, ?, 'UNPLANNED')",
        [$this->t['tenant'], $f['plant'], $f['item']['id'], $f['item']['id'], $f['today']],
    );
    // an unplanned work order never exists without its report (checked at commit)
    $refused(fn () => asApp($this->t, $prl, function (EoraPostgresConnection $db) use ($insert) {
        $insert($db);
        $db->statement('set constraints all immediate');
    }), 'unplanned WO without a report');
    // material moves to an unplanned work order only: not to a planned one, and not by someone without its report
    $post = fn (string $actor, string $target, string $key) => asApp($this->t, $actor, fn (EoraPostgresConnection $db) => app(InventoryPostingService::class)->post($db,
        new PostingCommand('MAT_REALLOCATE', $f['plant'], $key, [
            new PostingLeg('RETURN_FROM_PROD', $f['map'], $f['coil']['id'], $f['lot'], 'UNRESTRICTED', '-1', woId: $f['wo']['id']),
            new PostingLeg('ISSUE_TO_PROD', $f['map'], $f['coil']['id'], $f['lot'], 'UNRESTRICTED', '1', woId: $target),
        ], sourceType: 'work_order', sourceId: $target)));
    $unplanned = upReport($this, $f)->assertCreated()->json('data.workOrderId');
    $refused(fn () => $post($prl, $f['wo']['id'], 'up-direct-0001'), 're-allocation to a planned work order');
    $refused(fn () => $post($prl, $unplanned, 'up-direct-0002'), 're-allocation once the report is posted');
    // a report is reviewed once and keeps what was reported, straight as SQL either
    $refused(fn () => asApp($this->t, $prl, fn (EoraPostgresConnection $db) => $db->update(
        "update unplanned_output_reports set review_status = 'ACCEPTED', reviewed_by = ?, reviewed_at = now()", [$prl])), 'reporter reviews own report');
    $refused(fn () => asApp($this->t, $prl, fn (EoraPostgresConnection $db) => $db->update("update unplanned_output_reports set reason_code = 'OTHER', note = 'changed'")),
        'report changes what was reported');
    expect(upAtProduction($this->t)[$f['wo']['code'].' / COIL-9'])->toBe('50');
})->group('integration', 'production');

it('needs the approved BOM–routing map of the part (U-3)', function () {
    $f = prFixture($this, $this->t);
    upReport($this, $f)->assertStatus(409)->assertJsonPath('code', 'WO_MASTER_MISSING');
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (int) $db->selectOne("select count(*) as n from work_orders where reason_code = 'UNPLANNED'")->n))->toBe(0);
})->group('integration', 'production');

it('closes the work order when another production leader accepts the report (D-162 (4))', function () {
    $f = upFixture($this, $this->t);
    $report = upReport($this, $f)->assertCreated()->json('data');
    rtSwitch($this, $this->t, 'PRL');
    spa($this)->postJson("/api/v1/production/unplanned-reports/{$report['id']}/actions/review", ['decision' => 'ACCEPTED'], ['If-Match' => '"'.$report['version'].'"'])
        ->assertOk()->assertJsonPath('data.reviewStatus', 'ACCEPTED')->assertJsonPath('data.workOrderStatus', 'CLOSED');
})->group('integration', 'production');

it('corrects a report marked Correction needed: reversal, correcting posting, then the planner closes the work order', function () {
    $f = upFixture($this, $this->t);
    $report = upReport($this, $f)->assertCreated()->json('data');
    rtSwitch($this, $this->t, 'PPC');
    spa($this)->postJson("/api/v1/production/unplanned-reports/{$report['id']}/actions/review", ['decision' => 'CORRECTION_NEEDED', 'note' => 'Good is 18, three were NG'],
        ['If-Match' => '"'.$report['version'].'"'])->assertOk()->assertJsonPath('data.workOrderStatus', 'PRODUCTION_COMPLETE');
    // the posting is reversed (requested and approved by two people); its material is back with the unplanned WO
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'INV');
    $rv = rvRequest($this, $report['postingDocumentId'], 'up-reverse-0001', 'Good and NG counted wrong')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, $rv, 'up-reverse-approve-0001')->assertCreated();
    expect(upAtProduction($this->t)["{$report['woNo']} / COIL-9"])->toBe('10');
    // a production leader posts the correction on the closed run, using all that material again
    signIn($this, $f['prl'], $this->t);
    spa($this)->postJson('/api/v1/production/postings', [
        'runId' => $report['runId'], 'correctsPostingId' => $report['postingDocumentId'],
        'consumptions' => [
            ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_CONSUMED', 'qty' => '10', 'evidence' => 'Scale S-01'],
            ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted by hand'],
        ],
        'goodQty' => '18', 'ngRejectQty' => '3', 'noScrap' => true,
    ], ['Idempotency-Key' => 'up-correct-0001'])->assertCreated();
    expect(prStock($this->t, $f['item']['id']))->toBe(['NG-01 / REJECTED' => '3', 'QC-01 / QC_RELEASED' => '18']);
    // the report shows what stands now, and which posting corrected it
    $now = spa($this)->getJson("/api/v1/production/unplanned-reports/{$report['id']}")->assertOk()->assertJsonPath('data.postingStatus', 'REVERSED')->json('data');
    expect($now['correctionDocNo'])->toStartWith('PRD-')->not->toBe($report['postingDocNo'])
        ->and(array_map(fn ($o) => [$o['category'], $o['qty']], $now['output']))->toEqualCanonicalizing([['OUTPUT_GOOD', '18'], ['OUTPUT_NG_REJECT', '3']]);
    // nothing is left at production: the planner closes it as any other work order
    rtSwitch($this, $this->t, 'PPC');
    $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$report['workOrderId']}")->assertOk()->json('data');
    woAct($this, $wo['id'], 'close', $wo['version'])->assertOk()->assertJsonPath('data.status', 'CLOSED');
})->group('integration', 'production');

it('opens the reporter path only in the transaction that writes the report (D-162)', function () {
    $f = upFixture($this, $this->t);
    $prl = (string) $f['prl']['id'];
    $wo = asApp($this->t, $prl, function (EoraPostgresConnection $db) use ($f, $prl) {
        $id = (string) $db->selectOne(
            "insert into work_orders (tenant_id, plant_id, wo_no, item_id, uom_id, qty, due_date, reason_code) values (?, ?, 'WO-UP-LATER', ?, (select base_uom_id from items where id = ?), 1, ?, 'UNPLANNED') returning id",
            [$this->t['tenant'], $f['plant'], $f['item']['id'], $f['item']['id'], $f['today']],
        )->id;
        $db->insert("insert into unplanned_output_reports (tenant_id, plant_id, report_no, work_order_id, work_center_id, reason_code, production_date, review_due_date,
                       reported_by, reported_at, idempotency_key, request_hash) values (?, ?, 'UPO-LATER', ?, ?, 'TRIAL_SAMPLE', ?, ?, ?, now(), 'up-later-0001', 'x')",
            [$this->t['tenant'], $f['plant'], $id, $f['wc']['id'], $f['today'], $f['today'], $prl]);

        return $id;
    });
    // a later transaction: the report row alone gives the production leader nothing over that work order
    try {
        asApp($this->t, $prl, fn (EoraPostgresConnection $db) => $db->update(
            "update work_orders set status = 'SUBMITTED', submitted_by = ?, submitted_at = now() where id = ?", [$prl, $wo]));
        $this->fail('a later transaction submitted the unplanned work order');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('42501')->and($e->getMessage())->toContain('a release is requested by a planner of its plant');
    }
})->group('integration', 'production');

it('keeps an unplanned work order open until its review and correction, and returns re-allocated material to its source (D-162 (4))', function () {
    $f = upFixture($this, $this->t);
    $report = upReport($this, $f)->assertCreated()->json('data');
    $close = function () use ($report) {
        $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$report['workOrderId']}")->assertOk()->json('data');

        return woAct($this, $wo['id'], 'close', $wo['version']);
    };
    // a planner does not close it while the report waits for its review
    rtSwitch($this, $this->t, 'PPC');
    $close()->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    spa($this)->postJson("/api/v1/production/unplanned-reports/{$report['id']}/actions/review", ['decision' => 'CORRECTION_NEEDED', 'note' => 'Made on the wrong part'],
        ['If-Match' => '"'.$report['version'].'"'])->assertOk();
    // nor before its posting is reversed
    $close()->assertStatus(409);
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'INV');
    $rv = rvRequest($this, $report['postingDocumentId'], 'up-reverse-0002', 'Made on the wrong part')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, $rv, 'up-reverse-approve-0002')->assertCreated();
    // the re-allocation is reversed too: the material goes back to the work order it came from
    rtSwitch($this, $this->t, 'INV');
    $ral = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("select id from inventory_documents where doc_type = 'MAT_REALLOCATE'")->id);
    $rv2 = rvRequest($this, $ral, 'up-reverse-0003', 'Material back to its work order')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, $rv2, 'up-reverse-approve-0003')->assertCreated();
    expect(upAtProduction($this->t))->toBe([$f['wo']['code'].' / COIL-9' => '60', $f['wo']['code'].' / NUT-9' => '200', "{$report['woNo']} / COIL-9" => '0', "{$report['woNo']} / NUT-9" => '0']);
    // nothing is left and nothing waits: the planner closes it
    rtSwitch($this, $this->t, 'PPC');
    $close()->assertOk()->assertJsonPath('data.status', 'CLOSED');
})->group('integration', 'production');

it('offers an operator what a report can use, without reading master data (PR-2)', function () {
    $f = upFixture($this, $this->t);
    viFreshLogins();
    rtSwitch($this, $this->t, 'OPR');
    spa($this)->getJson('/api/v1/query/core.items')->assertForbidden();
    $url = '/api/v1/production/unplanned-reports/options';
    $centers = spa($this)->getJson($url)->assertOk()->assertJsonPath('data.materials', [])->json('data.workCenters');
    expect(array_column($centers, 'id'))->toContain($f['wc']['id']);
    $o = spa($this)->getJson("{$url}?workCenterId={$f['wc']['id']}")->assertOk()->json('data');
    expect(array_map(fn ($m) => [$m['workOrderCode'], $m['itemCode'], $m['qty'], $m['uomCode']], $o['materials']))->toBe([[$f['wo']['code'], 'COIL-9', '60', 'KG'], [$f['wo']['code'], 'NUT-9', '200', 'PCS']])
        ->and($o['materials'][0]['lotId'])->toBe($f['lot'])
        ->and(array_column($o['parts'], 'id'))->toBe([$f['item']['id']])->and($o['parts'][0]['pairedItemCode'])->toBeNull()
        ->and($o['parts'][0]['materialItemIds'])->toEqualCanonicalizing([$f['coil']['id'], $f['nut']['id']])
        ->and(array_column($o['scrapItems'], 'id'))->toContain($f['scrapItem']);
    spa($this)->getJson("{$url}?workCenterId=00000000-0000-7000-8000-000000000001")->assertStatus(422);
    // who only reviews reports nothing; a reporter of another plant sees no work center of this one
    rtSwitch($this, $this->t, 'PPC');
    spa($this)->getJson($url)->assertForbidden();
    rtSwitch($this, $this->t, 'OPR', ['PLANT', $this->t['plants'][1]]);
    expect(array_column(spa($this)->getJson($url)->assertOk()->json('data.workCenters'), 'id'))->not->toContain($f['wc']['id']);
    spa($this)->getJson("{$url}?workCenterId={$f['wc']['id']}")->assertStatus(422);
})->group('integration', 'production');

it('lists reports, tells reviewers and the reporter, and shows a late review in the Control Tower (U-5, PR-2)', function () {
    $f = upFixture($this, $this->t);
    viFreshLogins();
    $ppc = rtSwitch($this, $this->t, 'PPC');
    $opr = rtSwitch($this, $this->t, 'OPR');
    $report = upReport($this, $f)->assertCreated()->json('data');
    expect(array_map(fn ($o) => [$o['category'], $o['itemCode'], $o['qty']], $report['output']))->toEqualCanonicalizing([['OUTPUT_GOOD', $f['item']['code'], '20'], ['OUTPUT_NG_REJECT', $f['item']['code'], '1']])
        ->and(array_map(fn ($m) => [$m['itemCode'], $m['qty'], $m['workOrderCode']], $report['material']))->toBe([['COIL-9', '10', $f['wo']['code']], ['NUT-9', '50', $f['wo']['code']]])
        ->and($report['overdue'])->toBeFalse()->and($report['postingStatus'])->toBe('POSTED');
    spa($this)->getJson('/api/v1/query/production.unplanned_reports?filter[reviewStatus]=PENDING')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', $report['reportNo'])->assertJsonPath('data.0.workOrderCode', $report['woNo'])->assertJsonPath('data.0.overdue', false);
    $told = fn (string $kind) => collect(spa($this)->getJson('/api/v1/inbox')->assertOk()->json('data'))->where('kind', $kind)->values();
    spkDrainOutbox();
    expect($told('production.unplanned_reported'))->toHaveCount(0); // the reporter is not asked to review
    viFreshLogins($ppc, $opr);
    $as = function (array $user) {
        spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
        signIn($this, $user, $this->t);
    };
    $as($ppc);
    expect($told('production.unplanned_reported')[0]['deepLink'])->toBe("/production/unplanned-output?report={$report['id']}");
    $finding = fn () => collect(spa($this)->getJson('/api/v1/planning/control-tower/overview')->assertOk()->json('data.exceptions'))->firstWhere('type', 'UNPLANNED_REVIEW_OVERDUE');
    expect($finding())->toBeNull();

    // the review day passes (the report keeps what was reported, so only the owner of the table can move it here)
    $owner = DB::connection('pgsql_owner');
    $owner->transaction(function () use ($owner, $report) {
        $owner->unprepared('alter table unplanned_output_reports no force row level security, disable trigger user');
        expect($owner->update('update unplanned_output_reports set review_due_date = production_date - 1, production_date = production_date - 3 where id = ?', [$report['id']]))->toBe(1);
        $owner->unprepared('alter table unplanned_output_reports force row level security, enable trigger user');
    });
    expect($finding())->toMatchArray(['title' => "{$report['reportNo']} waits for its review", 'href' => '/production/unplanned-output?f.overdue=true'])
        ->and(spa($this)->getJson('/api/v1/query/production.unplanned_reports?filter[overdue]=true')->assertOk()->json('data.0.code'))->toBe($report['reportNo']);

    spa($this)->postJson("/api/v1/production/unplanned-reports/{$report['id']}/actions/review", ['decision' => 'CORRECTION_NEEDED', 'note' => 'Good is 18'],
        ['If-Match' => '"'.$report['version'].'"'])->assertOk()->assertJsonPath('data.reviewedByName', fn ($n) => $n !== null);
    expect($finding())->toBeNull();
    spkDrainOutbox();
    $as($opr);
    $review = $told('production.unplanned_reviewed');
    expect($review)->toHaveCount(1)->and($review[0]['title'])->toBe("Correction needed: {$report['reportNo']}")->and($review[0]['body'])->toContain('Good is 18')
        // the inbox also gives the key and values, for the reader's own language (A14)
        ->and($review[0]['message'])->toMatchArray(['key' => 'inbox.unplannedCorrectionNote'])->and($review[0]['message']['params'])->toMatchArray(['report' => $report['reportNo'], 'note' => 'Good is 18']);
})->group('integration', 'production');

it('consumes a lot, and an item without lots, taken from two running work orders as one line each (PR-2)', function () {
    $f = upFixture($this, $this->t);
    viFreshLogins();
    rtSwitch($this, $this->t, 'PPC');
    $second = woCreate($this, $f)->assertCreated()->json('data');
    $sent = woAct($this, $second['id'], 'submit', $second['version'])->assertOk()->json('data');
    rtSwitch($this, $this->t, 'CSA');
    woAct($this, $second['id'], 'release', $sent['version'])->assertOk();
    rtSwitch($this, $this->t, 'MAT');
    mfIssue($this, ['wo' => $second] + $f, ['lines' => [
        ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'fromLocationId' => $f['rack'], 'qty' => '20'],
        ['itemId' => $f['nut']['id'], 'fromLocationId' => $f['rack'], 'qty' => '100'],
    ]], 'up-issue-0002')->assertCreated();
    rtSwitch($this, $this->t, 'OPR');
    $line = fn (array $wo, array $rest) => ['sourceWorkOrderId' => $wo['id'], 'evidence' => 'Scale S-01'] + $rest;
    $report = upReport($this, $f, ['goodQty' => '40', 'ngRejectQty' => null, 'consumptions' => [
        $line($f['wo'], ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_CONSUMED', 'qty' => '8']),
        $line($second, ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '10']),
        $line($f['wo'], ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '150']),
        $line($second, ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '50']),
    ]])->assertCreated()->json('data');
    $orders = collect([$f['wo']['code'], $second['code']])->sort()->implode(', ');
    expect(array_map(fn ($m) => [$m['itemCode'], $m['qty'], $m['workOrderCode']], $report['material']))->toBe([['COIL-9', '18', $orders], ['NUT-9', '100', $orders]])
        ->and(upAtProduction($this->t))->toMatchArray(["{$f['wo']['code']} / COIL-9" => '52', "{$second['code']} / COIL-9" => '10', "{$f['wo']['code']} / NUT-9" => '150', "{$second['code']} / NUT-9" => '50',
            "{$report['woNo']} / COIL-9" => '0', "{$report['woNo']} / NUT-9" => '0']);
})->group('integration', 'production');

it('refuses a part whose processes are at several lines, at each of them, and writes nothing (D-177, BR-OUT-13)', function () {
    config(['tests.second_operation_at' => 'wc2']);
    $f = upFixture($this, $this->t);
    $before = upAtProduction($this->t);
    foreach (['wc', 'wc2'] as $i => $line) {
        $errors = upReport($this, $f, ['workCenterId' => $f[$line]['id']], "up-lines-000{$i}")->assertStatus(422)->assertJsonValidationErrors(['itemId'])->json('errors');
        expect($errors['itemId'][0])->toContain($f['item']['code'])->toContain('PRS-01, WLD-01');
        // the form shows the part, not to be chosen, with its lines
        $part = spa($this)->getJson("/api/v1/production/unplanned-reports/options?workCenterId={$f[$line]['id']}")->assertOk()->json('data.parts.0');
        expect($part)->toMatchArray(['id' => $f['item']['id'], 'reportable' => false, 'workCenterCodes' => ['PRS-01', 'WLD-01'], 'processes' => ['Blanking', 'Final inspection']]);
    }
    expect(upWritten($this->t))->toBe([0, 0])->and(upAtProduction($this->t))->toBe($before);
})->group('integration', 'production');

it('takes several processes at one line only when the reporter states that all are finished, and shows it to the reviewer (D-177, BR-OUT-13)', function () {
    $f = upFixture($this, $this->t);
    // nothing stated, or a statement read before the routing got its second process
    foreach ([null, ['Blanking']] as $i => $stated) {
        $errors = upReport($this, $f, ['finishedProcesses' => $stated], "up-stated-000{$i}")->assertStatus(422)->assertJsonValidationErrors(['finishedProcesses'])->json('errors');
        expect($errors['finishedProcesses'][0])->toContain('Blanking, Final inspection');
    }
    expect(upWritten($this->t))->toBe([0, 0]);
    expect(spa($this)->getJson("/api/v1/production/unplanned-reports/options?workCenterId={$f['wc']['id']}")->assertOk()->json('data.parts.0'))
        ->toMatchArray(['reportable' => true, 'workCenterCodes' => ['PRS-01'], 'processes' => ['Blanking', 'Final inspection']]);
    $report = upReport($this, $f, [], 'up-stated-0002')->assertCreated()->json('data');
    // a process type renamed later does not change what was stated
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update("update process_types set name = 'Cutting' where code = 'BLANK'"));
    rtSwitch($this, $this->t, 'PPC');
    spa($this)->getJson("/api/v1/production/unplanned-reports/{$report['id']}")->assertOk()->assertJsonPath('data.finishedStatement', 'Blanking, Final inspection');
    // kept with the run too
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne('select note from production_runs where id = ?', [$report['runId']])->note))
        ->toContain('Blanking, Final inspection');
})->group('integration', 'production');

it('answers a retry of a body from before the statement existed, also after the part got a second process (D-177)', function () {
    config(['tests.second_operation_at' => null]);
    $f = upFixture($this, $this->t);
    $body = ['workCenterId' => $f['wc']['id'], 'itemId' => $f['item']['id'], 'reasonCode' => 'MATERIAL_REMNANT', 'goodQty' => '20', 'noScrap' => true, 'consumptions' => [
        ['sourceWorkOrderId' => $f['wo']['id'], 'itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_CONSUMED', 'qty' => '10', 'evidence' => 'Scale S-01'],
        ['sourceWorkOrderId' => $f['wo']['id'], 'itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '150', 'evidence' => 'Counted by hand']]];
    $send = fn (string $key) => spa($this)->postJson('/api/v1/production/unplanned-reports', $body, ['Idempotency-Key' => $key]);
    $id = $send('up-old-0001')->assertCreated()->json('data.id');
    $owner = DB::connection('pgsql_owner');
    $owner->transaction(function () use ($owner, $f) {
        $owner->unprepared('alter table routing_operations no force row level security, disable trigger user');
        expect($owner->affectingStatement('insert into routing_operations (tenant_id, plant_id, routing_version_id, op_seq, process_type_id, work_center_id, std_cycle_seconds, cycle_basis, created_at, created_by, updated_at, updated_by, version)
            select tenant_id, plant_id, routing_version_id, 20, process_type_id, work_center_id, std_cycle_seconds, cycle_basis, created_at, created_by, updated_at, updated_by, 1 from routing_operations where routing_version_id = ?', [$f['rv']['id']]))->toBe(1);
        $owner->unprepared('alter table routing_operations force row level security, enable trigger user');
    });
    $send('up-old-0001')->assertOk()->assertJsonPath('data.id', $id);
    $send('up-old-0002')->assertStatus(422)->assertJsonValidationErrors(['finishedProcesses']);
})->group('integration', 'production');

it('asks no statement for a part with one process (D-177)', function () {
    config(['tests.second_operation_at' => null]);
    $f = upFixture($this, $this->t);
    upReport($this, $f, ['finishedProcesses' => null])->assertCreated()->assertJsonPath('data.finishedStatement', null);
})->group('integration', 'production');

it('answers a retry of a report taken before the rule, which is still reviewed (D-177)', function () {
    $f = upFixture($this, $this->t);
    $report = upReport($this, $f)->assertCreated()->json('data');
    // the first process moves to the other line, as only the owner of the table can do to an approved routing
    $owner = DB::connection('pgsql_owner');
    $owner->transaction(function () use ($owner, $f) {
        $owner->unprepared('alter table routing_operations no force row level security, disable trigger user');
        expect($owner->update('update routing_operations set work_center_id = ? where routing_version_id = ? and op_seq = 10', [$f['wc2']['id'], $f['rv']['id']]))->toBe(1);
        $owner->unprepared('alter table routing_operations force row level security, enable trigger user');
    });
    upReport($this, $f)->assertOk()->assertJsonPath('data.id', $report['id']);
    upReport($this, $f, [], 'up-report-0002')->assertStatus(422)->assertJsonValidationErrors(['itemId']);
    rtSwitch($this, $this->t, 'PPC');
    spa($this)->postJson("/api/v1/production/unplanned-reports/{$report['id']}/actions/review", ['decision' => 'ACCEPTED'], ['If-Match' => '"'.$report['version'].'"'])
        ->assertOk()->assertJsonPath('data.workOrderStatus', 'CLOSED');
})->group('integration', 'production');

it('tells two processes of the same type apart by their step (D-177)', function () {
    $f = upFixture($this, $this->t);
    $owner = DB::connection('pgsql_owner');
    $owner->transaction(function () use ($owner, $f) {
        $owner->unprepared('alter table routing_operations no force row level security, disable trigger user');
        expect($owner->update('update routing_operations set process_type_id = ? where routing_version_id = ?', [$f['blank']['id'], $f['rv']['id']]))->toBe(2);
        $owner->unprepared('alter table routing_operations force row level security, enable trigger user');
    });
    expect(spa($this)->getJson("/api/v1/production/unplanned-reports/options?workCenterId={$f['wc']['id']}")->assertOk()->json('data.parts.0.processes'))->toBe(['Blanking (OP10)', 'Blanking (OP20)']);
})->group('integration', 'production');
