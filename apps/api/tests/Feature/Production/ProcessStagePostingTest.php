<?php

declare(strict_types=1);

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Contracts\GenealogyLink;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use Illuminate\Database\QueryException;
use Symfony\Component\Process\Process;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A22 PR-1 task 3 (doc 58 §4.1, P-1, P-3, P-4, P-7, P-8, P-10, D-173): each process reports its own output; only the last one
 * makes the part. BLANK and BEND are at the same line, so coil and blanks lie in one place.
 */

it('makes blanks at the next line, then the part from them, with the numbers of doc 58 §4.1', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']]);
    $b = psBlanked($this, $t, $f);
    expect($b['blankRun']['stage'])->toMatchArray(['no' => 1, 'last' => false, 'outputItemCode' => 'DMO001-BLANK']);
    expect(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '1000'])->and(psStock($t, 'DMO001'))->toBe([])->and(psStock($t, 'COIL-9'))->toBe(['RM-01 / UNRESTRICTED' => '100']);

    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data');
    expect($bend['stage'])->toMatchArray(['no' => 2, 'last' => true, 'outputItemCode' => null])->and(array_column($bend['atWorkCenter'], 'itemCode'))->toBe(['DMO001-BLANK']);
    $made = psPost($this, $bend['id'], [$b['blankItem'] => [$b['blankLot'], '200']], ['goodQty' => '790', 'ngRejectQty' => '10'], 'ps-bend-0001')->assertCreated()->json('data');
    expect(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '200'])->and(psStock($t, 'DMO001'))->toBe(['NG-01 / REJECTED' => '10', 'QC-01 / PENDING_QC' => '790']);

    // the finished lot leads back to the coil through the blanks, and the coil to the finished lot
    $edges = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(fn (object $e) => [$e->from_lot_id, $e->to_lot_id], $db->select('select from_lot_id, to_lot_id from genealogy_edges order by created_at, id')));
    expect($edges)->toBe([[$f['lot'], $b['blankLot']], [$b['blankLot'], $made['lotId']]]);

    // tomorrow the same work order goes on with the 200
    psPost($this, $bend['id'], [$b['blankItem'] => [$b['blankLot'], '0']], ['goodQty' => '200'], 'ps-bend-0002')->assertStatus(409);
    $bend = spa($this)->getJson("/api/v1/production/runs/{$bend['id']}")->json('data');
    spa($this)->postJson("/api/v1/production/runs/{$bend['id']}/actions/close", [], ['If-Match' => '"'.$bend['version'].'"'])->assertOk();
    $again = psRun($this, $t, $f, 2)->assertCreated()->json('data');
    psPost($this, $again['id'], [$b['blankItem'] => [$b['blankLot'], '0']], ['goodQty' => '200'], 'ps-bend-0003')->assertCreated();
    expect(psStock($t, 'DMO001-BLANK'))->toBe([])->and(psStock($t, 'DMO001'))->toBe(['NG-01 / REJECTED' => '10', 'QC-01 / PENDING_QC' => '990']);
})->group('integration', 'production');

it('keeps the inputs of two processes at one line apart, and asks which process a run is of', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t);
    psIssue($this, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '600']], 'ps-issue-more')->assertCreated();
    $prl = rtSwitch($this, $t, 'PRL');
    spa($this)->postJson('/api/v1/production/runs', ['workOrderId' => $f['wo']['id'], 'workCenterId' => $f['wc']['id']])->assertStatus(422)->assertJsonValidationErrors('stageId');
    // the only process at the other line needs no choice; a process of another line is no answer
    $other = psStages($t, $f['wo']['id'])[2]['id'];
    spa($this)->postJson('/api/v1/production/runs', ['workOrderId' => $f['wo']['id'], 'workCenterId' => $f['wc']['id'], 'stageId' => $other])->assertStatus(422)->assertJsonValidationErrors('stageId');
    spa($this)->postJson('/api/v1/production/runs', ['workOrderId' => $f['wo']['id'], 'workCenterId' => $f['wc2']['id']])->assertCreated()->assertJsonPath('data.stage.no', 3);

    // more blanks than the order asks for are allowed (P-7); 50 KG of coil stay beside them
    $blank = psRun($this, $t, $f, 1)->assertCreated()->json('data');
    $made = psPost($this, $blank['id'], [$f['coil']['id'] => [$f['lot'], '50']], ['goodQty' => '1100'], 'ps-blank-more')->assertCreated()->json('data');
    $item = psStages($t, $f['wo']['id'])[0]['output_item_id'];
    $see = fn (int $n) => array_column(psRun($this, $t, $f, $n)->assertCreated()->json('data.atWorkCenter'), 'qty', 'itemCode');
    expect($see(1))->toBe(['COIL-9' => '50']);
    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data');
    expect(array_column($bend['atWorkCenter'], 'qty', 'itemCode'))->toBe(['DMO001-BLANK' => '1100']);

    // a bending result takes no coil, a blanking result no blanks
    psPost($this, $bend['id'], [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '10'], 'ps-wrong-0001')->assertStatus(422)->assertJsonValidationErrors('consumptions.0.itemId');
    psPost($this, $blank['id'], [$item => [$made['lotId'], '0']], ['goodQty' => '10'], 'ps-wrong-0002')->assertStatus(422)->assertJsonValidationErrors('consumptions.0.itemId');
    // no more pieces than it used, whatever the reason
    psPost($this, $bend['id'], [$item => [$made['lotId'], '1000']], ['goodQty' => '101', 'overReportReason' => 'Counted twice'], 'ps-wrong-0003')->assertStatus(422)->assertJsonValidationErrors('goodQty');
    expect(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '1100'])->and($prl['id'])->not->toBeNull();
})->group('integration', 'production');

it('needs the pieces of the process before, not only its own material', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'WELD', 'wc' => 'wc2']], 'WELD');
    psIssue($this, $f, [['itemId' => $f['nut']['id'], 'qty' => '100']], 'ps-issue-nut', 'wc2')->assertCreated();
    rtSwitch($this, $t, 'PRL');
    $run = psRun($this, $t, $f, 2)->assertCreated()->json('data');
    psPost($this, $run['id'], [$f['nut']['id'] => [null, '0']], ['goodQty' => '100'], 'ps-no-blank')->assertStatus(422)->assertJsonValidationErrors('consumptions');
    expect(psStock($t, 'DMO001'))->toBe([]);
})->group('integration', 'production');

it('makes no good piece without every material of its process; pieces rejected before it went in need none (D-175)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'WELD', 'wc' => 'wc2']], 'WELD');
    $b = psBlanked($this, $t, $f, '200');
    $run = psRun($this, $t, $f, 2)->assertCreated()->json('data');
    psPost($this, $run['id'], [$b['blankItem'] => [$b['blankLot'], '100']], ['goodQty' => '99', 'ngRejectQty' => '1'], 'ps-no-nut')
        ->assertStatus(422)->assertJsonPath('errorMessages.consumptions.0', ['key' => 'stage.needsMaterial', 'params' => ['process' => 'Blanking (WELD)', 'materials' => 'Nut']]);
    // a piece to repair becomes a good one later
    psPost($this, $run['id'], [$b['blankItem'] => [$b['blankLot'], '190']], ['ngReworkQty' => '10'], 'ps-no-nut-rework')->assertStatus(422)->assertJsonValidationErrors('consumptions');
    expect(psStock($t, 'DMO001'))->toBe([])->and(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-WLD-01 / UNRESTRICTED' => '200']);

    psPost($this, $run['id'], [$b['blankItem'] => [$b['blankLot'], '195']], ['goodQty' => '0', 'ngRejectQty' => '5'], 'ps-reject-only')->assertCreated();
    psCloseRun($this, $run['id']);
    rtSwitch($this, $t, 'MAT');
    psClear();
    psIssue($this, $f, [['itemId' => $f['nut']['id'], 'qty' => '400']], 'ps-issue-nut', 'wc2')->assertCreated();
    rtSwitch($this, $t, 'PRL');
    $run = psRun($this, $t, $f, 2)->assertCreated()->json('data');
    psPost($this, $run['id'], [$b['blankItem'] => [$b['blankLot'], '0'], $f['nut']['id'] => [null, '10']], ['goodQty' => '195'], 'ps-with-nut')->assertCreated();
    expect(psStock($t, 'DMO001'))->toBe(['NG-01 / REJECTED' => '5', 'QC-01 / PENDING_QC' => '195']);
})->group('integration', 'production');

it('asks for the nuts of a customer while it has some, and not for the company\'s beside its material (D-135, D-175)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $customer = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-X', 'Sample customer') returning id", [$t['tenant']])->id);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'WELD', 'wc' => 'wc2']], 'WELD', ['productionCustomerId' => $customer], nutLots: true);
    $coil = psReceive($this, $f, $f['coil']['id'], '500', 'ps-cust-coil', $customer);
    $nuts = psReceive($this, $f, $f['nut']['id'], '20', 'ps-cust-nut', $customer);
    $b = psBlanked($this, $t, ['lot' => $coil] + $f, '200');
    $ops = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column($db->select('select id from routing_operations where routing_version_id = ? order by op_seq', [$f['rv']['id']]), 'id'));
    $weldMachine = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("insert into machines (tenant_id, plant_id, work_center_id, code, name) values (?, ?, ?, 'W-900', 'Welder') returning id", [$t['tenant'], $f['plant'], $f['wc2']['id']])->id);
    rtSwitch($this, $t, 'PPC');
    psClear();
    $spk = spa($this)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc2']['id'], 'productionDate' => $f['today']])->assertCreated()->json('data');
    $spk = spa($this)->putJson("/api/v1/production/spk/{$spk['id']}", ['lines' => [['workOrderId' => $f['wo']['id'], 'routingOperationId' => $ops[1], 'machineId' => $weldMachine, 'plannedQty' => '1000', 'priority' => 1]]], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');
    spa($this)->postJson("/api/v1/production/spk/{$spk['id']}/actions/release", [], ['If-Match' => '"'.$spk['version'].'"'])->assertOk();
    $needed = fn () => array_column(spa($this)->getJson("/api/v1/production/floor?plantId={$f['plant']}")->assertOk()->json('data.lines.0.materials'), 'neededForResult', 'itemCode');

    // its nuts are in the rack: the screen and the result ask for them
    rtSwitch($this, $t, 'PRL');
    psClear();
    expect($needed())->toBe(['NUT-9' => true]);
    $run = psRun($this, $t, $f, 2)->assertCreated()->json('data');
    psPost($this, $run['id'], [$b['blankItem'] => [$b['blankLot'], '180']], ['goodQty' => '20'], 'ps-cust-none')->assertStatus(422)->assertJsonPath('errorMessages.consumptions.0.key', 'stage.needsMaterial');
    rtSwitch($this, $t, 'MAT');
    psIssue($this, $f, [['itemId' => $f['nut']['id'], 'lotId' => $nuts, 'qty' => '20']], 'ps-cust-issue', 'wc2')->assertCreated();
    rtSwitch($this, $t, 'PRL');
    expect($needed())->toBe(['NUT-9' => true]);
    psPost($this, $run['id'], [$b['blankItem'] => [$b['blankLot'], '180']], ['goodQty' => '20'], 'ps-cust-still')->assertStatus(422)->assertJsonPath('errorMessages.consumptions.0.key', 'stage.needsMaterial');
    psPost($this, $run['id'], [$b['blankItem'] => [$b['blankLot'], '180'], $f['nut']['id'] => [$nuts, '0']], ['goodQty' => '20'], 'ps-cust-with')->assertCreated();
    psCloseRun($this, $run['id']);

    // used up: only the company's are left, and they may not join the customer's blanks, so the job goes on without
    expect($needed())->toBe(['NUT-9' => false]);
    $run = psRun($this, $t, $f, 2)->assertCreated()->json('data');
    psPost($this, $run['id'], [$b['blankItem'] => [$b['blankLot'], '0']], ['goodQty' => '180'], 'ps-cust-without')->assertCreated();
    expect(psStock($t, 'DMO001'))->toBe(['QC-01 / PENDING_QC' => '200']);
})->group('integration', 'production');

it('starts a run from the SPK line of a counted process only', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK', 'isCountPoint' => false], ['stepKey' => 'BEND'], ['stepKey' => 'PIERCE', 'wc' => 'wc2']]);
    rtSwitch($this, $t, 'PPC');
    $ops = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column($db->select('select id from routing_operations where routing_version_id = ? order by op_seq', [$f['rv']['id']]), 'id'));
    $spk = spa($this)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc']['id'], 'productionDate' => $f['today']])->assertCreated()->json('data');
    $line = fn (string $op, int $p) => ['workOrderId' => $f['wo']['id'], 'routingOperationId' => $op, 'machineId' => $f['m1']['id'], 'plannedQty' => '1000', 'priority' => $p];
    $spk = spa($this)->putJson("/api/v1/production/spk/{$spk['id']}", ['lines' => [$line($ops[0], 1), $line($ops[1], 2)]], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');
    $spk = spa($this)->postJson("/api/v1/production/spk/{$spk['id']}/actions/release", [], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');
    rtSwitch($this, $t, 'PRL');
    spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $spk['lines'][0]['id']])->assertStatus(409)->assertJsonPath('title', 'Process without its own result');
    spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $spk['lines'][1]['id']])->assertCreated()->assertJsonPath('data.stage.no', 1)->assertJsonPath('data.stage.outputItemCode', 'DMO001-BEND');
})->group('integration', 'production');

it('uses the same blanks once when two results are posted at the same moment (two processes)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']]);
    $b = psBlanked($this, $t, $f, '200');
    $mine = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    $theirs = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    $use = fn (string $run) => ['runId' => $run, 'goodQty' => '200', 'noScrap' => true, 'consumptions' => [['itemId' => $b['blankItem'], 'lotId' => $b['blankLot'], 'method' => 'WEIGHED_CONSUMED', 'qty' => '200', 'evidence' => 'Counted']]];
    $other = new Process([PHP_BINARY, base_path('tests/Support/stage_post_and_hold.php'), $t['tenant'], $b['prl']['id'], json_encode($use($theirs)), '1.5'], base_path(), array_filter($_ENV + getenv(), is_scalar(...)));
    $other->start();
    $other->waitUntil(fn ($type, $out) => str_contains($out, 'posted'));
    expect($other->isRunning())->toBeTrue($other->getErrorOutput().$other->getOutput());
    $answer = spa($this)->postJson('/api/v1/production/postings', $use($mine), ['Idempotency-Key' => 'ps-second-0001']);
    $other->wait();
    expect($other->getOutput())->toContain('committed');
    $answer->assertStatus(409)->assertJsonPath('code', 'INSUFFICIENT_STOCK');
    expect(psStock($t, 'DMO001-BLANK'))->toBe([])->and(psStock($t, 'DMO001'))->toBe(['QC-01 / PENDING_QC' => '200']);
})->group('integration', 'production');

it('passes a customer\'s ownership from its coil to the blanks and the part', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $customer = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-X', 'Sample customer') returning id", [$t['tenant']])->id);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']], null, ['productionCustomerId' => $customer]);
    $theirs = psReceive($this, $f, $f['coil']['id'], '500', 'ps-owned-coil', $customer);
    $b = psBlanked($this, $t, ['lot' => $theirs] + $f);
    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data');
    $made = psPost($this, $bend['id'], [$b['blankItem'] => [$b['blankLot'], '0']], ['goodQty' => '1000'], 'ps-owned-bend')->assertCreated()->json('data');
    expect(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_unique(array_column($db->select('select owner_customer_id from lots where id in (?, ?, ?)', [$theirs, $b['blankLot'], $made['lotId']]), 'owner_customer_id'))))->toBe([$customer]);
})->group('integration', 'production');

it('refuses in the database what a process may not do', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t);
    $prl = rtSwitch($this, $t, 'PRL');
    $s = psStages($t, $f['wo']['id']);
    $run = fn (?string $stage, string $wc) => fn () => asApp($t, $prl['id'], fn (EoraPostgresConnection $db) => $db->insert(
        "insert into production_runs (tenant_id, plant_id, run_no, work_order_id, work_center_id, opened_by, opened_at, stage_id) values ((select c.tenant from ctx_api.context() c), ?, 'RUN-SQL-0001', ?, ?, (select c.actor from ctx_api.context() c), now(), ?)",
        [$f['plant'], $f['wo']['id'], $wc, $stage]));
    expect($run(null, $f['wc']['id']))->toThrow(QueryException::class, 'one counted process');
    expect($run($s[2]['id'], $f['wc']['id']))->toThrow(QueryException::class, 'one counted process');
})->group('integration', 'production');

it('lets no posting put the pieces of a process anywhere but the line of the next one, for the same work order', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t);
    psIssue($this, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '500']], 'ps-guard-issue')->assertCreated();
    $other = psOrder($this, $t, $f);
    $prl = rtSwitch($this, $t, 'PRL');
    $run = psRun($this, $t, $f, 1)->assertCreated()->json('data.id');
    $blank = psStages($t, $f['wo']['id'])[0]['output_item_id'];
    $at = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column($db->select('select code, location_type, id from locations where plant_id = ?', [$f['plant']]), 'id', 'code')
        + array_column($db->select("select location_type, id from locations where plant_id = ? and location_type like 'V\\_%'", [$f['plant']]), 'id', 'location_type'));
    $post = fn (string $key, string $item, string $to, string $status, ?string $wo) => fn () => asApp($t, $prl['id'], function (EoraPostgresConnection $db) use ($f, $run, $at, $key, $item, $to, $status, $wo) {
        $lot = (string) $db->selectOne("insert into lots (tenant_id, item_id, lot_no, origin, owner_customer_id, owner_company_id) select tenant_id, ?, ?, 'OUTPUT', owner_customer_id, owner_company_id from lots where id = ? returning id",
            [$item, strtoupper("GUARD-{$key}"), $f['lot']])->id;

        return app(InventoryPostingService::class)->post($db, new PostingCommand('PRODUCTION_POSTING', $f['plant'], "ps-guard-{$key}", [
            new PostingLeg('CONSUME', $at['MAP-PRS-01'], $f['coil']['id'], $f['lot'], 'UNRESTRICTED', '-10', woId: $f['wo']['id'], measurementMethod: 'WEIGHED_CONSUMED', measuredQty: '10', measurementEvidence: 'S-01'),
            new PostingLeg('CONSUME', $at['V_CONSUMED'], $f['coil']['id'], $f['lot'], 'UNRESTRICTED', '10'),
            new PostingLeg('OUTPUT_GOOD', $at['V_PRODUCED'], $item, $lot, $status, '-20'),
            new PostingLeg('OUTPUT_GOOD', $at[$to], $item, $lot, $status, '20', woId: $wo),
        ], [new GenealogyLink($f['lot'], $lot, '10', $f['coil']['baseUomId'], '20', $f['item']['baseUomId'])], sourceType: 'production_run', sourceId: $run));
    });
    $mine = $f['wo']['id'];
    foreach (['qc' => [$blank, 'QC-01', 'PENDING_QC', null], 'rack' => [$blank, 'RM-01', 'UNRESTRICTED', null], 'later' => [$blank, 'MAP-WLD-01', 'UNRESTRICTED', $mine],
        'other' => [$blank, 'MAP-PRS-01', 'UNRESTRICTED', $other['id']], 'part' => [$f['item']['id'], 'QC-01', 'PENDING_QC', null]] as $key => $legs) {
        try {
            $post($key, ...$legs)();
            $why = 'not refused';
        } catch (DomainProblem $e) {
            $why = (string) $e->detail;
        }
        expect([$key, $why])->toBe([$key, $key === 'other' ? 'a split or adjustment at a work center keeps one work order' : "a production posting consumes its run's measured material and makes its work order's item"]);
    }
    expect(psStock($t, 'DMO001-BLANK'))->toBe([])->and(psStock($t, 'DMO001'))->toBe([]);
    // the same posting to the right place goes through: the refusals above are of the place alone
    $post('right', $blank, 'MAP-PRS-01', 'UNRESTRICTED', $mine)();
    expect(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '20']);
})->group('integration', 'production');
