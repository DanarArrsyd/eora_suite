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
 * A15 PR-1 (doc 49, D-162): production reports output made without a work order. The report drafts and releases an
 * UNPLANNED work order, re-allocates the consumed material at the work center from the running work order it was issued
 * to, posts the output through the normal production posting, closes the run and the work order; planning or another
 * production leader reviews it, never the reporter.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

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
    ], ['Idempotency-Key' => $key]);
}

/** @return array<string, string> "work order / item code" => what each work order has at Material at Production */
function upAtProduction(array $t): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column($db->select(
        "select w.wo_no || ' / ' || i.code as k, trim_scale(sum(m.qty_signed))::text as q from inventory_movements m join locations l on l.id = m.location_id
           join work_orders w on w.id = m.wo_id join items i on i.id = m.item_id where l.location_type = 'MAT_AT_PROD' group by 1 order by 1",
    ), 'q', 'k'));
}

it('reports output without a work order: unplanned WO, material re-allocated, output posted, run and WO closed (D-162)', function () {
    $f = prFixture($this, $this->t);
    $year = substr($f['today'], 0, 4);
    $wo = (string) $f['wo']['code'];
    // D-162 (1): an operator reports it (they cannot post a run of a planned work order)
    rtSwitch($this, $this->t, 'OPR');
    $report = upReport($this, $f)->assertCreated()
        ->assertJsonPath('data.reportNo', "UPO-P1-{$year}-0001")->assertJsonPath('data.reasonCode', 'MATERIAL_REMNANT')
        ->assertJsonPath('data.workOrderStatus', 'CLOSED')->assertJsonPath('data.qty', '21')->assertJsonPath('data.reviewStatus', 'PENDING')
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
    // U-8: the unplanned WO is closed, so it is never open supply; its reason is UNPLANNED
    spa($this)->getJson("/api/v1/planning/work-orders/{$report['workOrderId']}")->assertOk()->assertJsonPath('data.reasonCode', 'UNPLANNED')->assertJsonPath('data.status', 'CLOSED');
    spa($this)->getJson("/api/v1/production/unplanned-reports/{$report['id']}")->assertOk()->assertJsonPath('data.postingDocumentId', $report['postingDocumentId']);
})->group('integration', 'production');

it('is reviewed once by planning or another production leader, never by the reporter (U-5)', function () {
    $f = prFixture($this, $this->t);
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
    $f = prFixture($this, $this->t);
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
    $f = prFixture($this, $this->t);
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
