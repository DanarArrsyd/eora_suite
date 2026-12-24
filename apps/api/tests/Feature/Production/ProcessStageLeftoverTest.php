<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A22 PR-1 tasks 5 and 6 (doc 58 §4.2, P-5, P-6, P-8, D-173 (3), (4)): what a process leaves is stored, used again, reversed in
 * order, and repaired pieces go back to their process.
 */

it('stores 200 blanks, closes the work order and uses them for the next one', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t);
    $b = psBlanked($this, $t, $f);
    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    psPost($this, $bend, [$b['blankItem'] => [$b['blankLot'], '200']], ['goodQty' => '800'], 'pl-bend-0001')->assertCreated();
    $bent = psStages($t, $f['wo']['id'])[1]['output_item_id'];
    $lot = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne('select id from lots where item_id = ?', [$bent])->id);
    $pierce = psRun($this, $t, $f, 3)->assertCreated()->json('data.id');
    psPost($this, $pierce, [$bent => [$lot, '0']], ['goodQty' => '800'], 'pl-pierce-0001')->assertCreated();
    array_map(fn (string $r) => psCloseRun($this, $r), [$b['blankRun']['id'], $bend, $pierce]);

    // blanks at the line keep the work order open (D-063)
    rtSwitch($this, $t, 'PPC');
    $close = function () use ($f) {
        $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->json('data');

        return woAct($this, $wo['id'], 'close', $wo['version']);
    };
    $close()->assertStatus(409);
    signIn($this, $b['prl'], $t);
    $asked = psReturn($this, $f, $b['blankItem'], $b['blankLot'], '200', 'pl-ret-0001')->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'MAT');
    psClear();
    psReceiveReturn($this, $f, $asked, '200', 'pl-rec-0001')->assertCreated();
    rtSwitch($this, $t, 'PPC');
    $close()->assertOk();

    // the next work order takes them to the line that bends, and nowhere else
    $next = psOrder($this, $t, $f);
    rtSwitch($this, $t, 'MAT');
    psClear();
    $take = [['itemId' => $b['blankItem'], 'lotId' => $b['blankLot'], 'qty' => '200']];
    psIssue($this, $f, $take, 'pl-issue-wrong', 'wc2', $next['id'])->assertStatus(422)->assertJsonValidationErrors('lines.0.itemId');
    psIssue($this, $f, $take, 'pl-issue-next', 'wc', $next['id'])->assertCreated();
    rtSwitch($this, $t, 'PRL');
    $run = psRun($this, $t, $f, 2, $next['id'])->assertCreated()->json('data');
    expect(array_column($run['atWorkCenter'], 'qty', 'itemCode'))->toBe(['DMO001-BLANK' => '200']);
    psPost($this, $run['id'], [$b['blankItem'] => [$b['blankLot'], '0']], ['goodQty' => '200'], 'pl-bend-next')->assertCreated();
    expect(psStock($t, 'DMO001-BLANK'))->toBe([])->and(psStock($t, 'DMO001-BEND'))->toBe(['MAP-WLD-01 / UNRESTRICTED' => '200']);
})->group('integration', 'production');

it('reverses the blanking only after the bending that used its blanks', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']]);
    $b = psBlanked($this, $t, $f);
    $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    $used = psPost($this, $bend, [$b['blankItem'] => [$b['blankLot'], '150']], ['goodQty' => '800'], 'pl-rev-bend')->assertCreated()->json('data');
    expect(psDifferences($this))->toHaveCount(1);
    $undo = function (string $document, string $key) use ($t) {
        psClear();
        rtSwitch($this, $t, 'PRL');
        $asked = spa($this)->postJson('/api/v1/inventory/reversals', ['documentId' => $document, 'reason' => 'Wrong count'], ['Idempotency-Key' => $key]);
        if ($asked->status() !== 201) {
            return $asked;
        }
        rtSwitch($this, $t, 'INV');

        return spa($this)->postJson('/api/v1/inventory/reversals/'.$asked->json('data.documentId').'/approve', [], ['Idempotency-Key' => "{$key}-ok"]);
    };
    $undo($b['blankDoc'], 'pl-undo-0001')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
    $undo($used['documentId'], 'pl-undo-0002')->assertSuccessful();
    // the difference went with its document
    rtSwitch($this, $t, 'PRL');
    expect(psDifferences($this))->toBe([])->and(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '1000']);
    // the request made too early is still there: it can be approved now
    $waiting = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("select id from inventory_documents where doc_type = 'REVERSAL' and status = 'SUBMITTED'")->id);
    rtSwitch($this, $t, 'INV');
    rvApprove($this, $waiting, 'pl-undo-again')->assertSuccessful();
    expect(psStock($t, 'DMO001-BLANK'))->toBe([])->and(psStock($t, 'COIL-9'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '500', 'RM-01 / UNRESTRICTED' => '100']);
})->group('integration', 'production');

it('keeps a customer\'s blanks for that customer', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    [$x, $y] = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(fn (string $c) => (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, ?, 'Sample customer') returning id", [$t['tenant'], $c])->id, ['OEM-X', 'OEM-Y']));
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']], null, ['productionCustomerId' => $x]);
    $b = psBlanked($this, $t, ['lot' => psReceive($this, $f, $f['coil']['id'], '500', 'pl-owned-coil', $x)] + $f, '1000');
    $asked = psReturn($this, $f, $b['blankItem'], $b['blankLot'], '1000', 'pl-owned-ret')->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'MAT');
    psReceiveReturn($this, $f, $asked, '1000', 'pl-owned-rec')->assertCreated();
    psClear();
    $other = psOrder($this, $t, $f, ['productionCustomerId' => $y]);
    rtSwitch($this, $t, 'MAT');
    psIssue($this, $f, [['itemId' => $b['blankItem'], 'lotId' => $b['blankLot'], 'qty' => '100']], 'pl-owned-issue', 'wc', $other['id'])->assertStatus(422)->assertJsonPath('code', 'POSTING_REFUSED');
    expect(psStock($t, 'DMO001-BLANK'))->toBe(['RM-01 / UNRESTRICTED' => '1000']);
})->group('integration', 'production');

it('sends repaired blanks back to the bending line, or to a rack once the work order is closed', function (bool $closed) {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = psFixture($this, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']]);
    psIssue($this, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '50']], 'pl-ng-issue')->assertCreated();
    $prl = rtSwitch($this, $t, 'PRL');
    $blank = psRun($this, $t, $f, 1)->assertCreated()->json('data.id');
    $lot = psPost($this, $blank, [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => '90', 'ngReworkQty' => '10'], 'pl-ng-blank')->assertCreated()->json('data.lotId');
    $item = psStages($t, $f['wo']['id'])[0]['output_item_id'];
    expect(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '90', 'REPAIR-01 / REWORK' => '10']);
    if ($closed) {
        $bend = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
        psPost($this, $bend, [$item => [$lot, '0']], ['goodQty' => '90'], 'pl-ng-bend')->assertCreated();
        psCloseRun($this, $blank);
        psCloseRun($this, $bend);
        rtSwitch($this, $t, 'PPC');
        $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->json('data');
        woAct($this, $wo['id'], 'close', $wo['version'])->assertOk();
        signIn($this, $prl, $t);
    }
    $line = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("select id from stock_balances where item_id = ? and stock_status = 'REWORK'", [$item])->id);
    $order = spa($this)->postJson('/api/v1/production/rework-orders', ['stockLineId' => $line, 'qty' => '10'], ['Idempotency-Key' => 'pl-rwo-0001'])->assertCreated()->json('data');
    spa($this)->postJson("/api/v1/production/rework-orders/{$order['id']}/postings", ['goodQty' => '8', 'rejectQty' => '2', 'rejectReasonCode' => 'CRACK'], ['Idempotency-Key' => 'pl-rwk-0001'])->assertCreated();
    expect(psStock($t, 'DMO001-BLANK'))->toBe($closed ? ['NG-01 / REJECTED' => '2', 'RM-01 / UNRESTRICTED' => '8'] : ['MAP-PRS-01 / UNRESTRICTED' => '98', 'NG-01 / REJECTED' => '2']);
    expect(spa($this)->getJson("/api/v1/query/production.rework_orders?filter[id]={$order['id']}")->json('data.0'))->toMatchArray(['status' => 'COMPLETED', 'goodQty' => '8', 'rejectQty' => '2']);
    // the order says where the good ones went
    expect(spa($this)->getJson("/api/v1/production/rework-orders/{$order['id']}")->json('data.results.0'))->toMatchArray(['goodQty' => '8', 'goodLocationCode' => $closed ? 'RM-01' : 'MAP-PRS-01']);
})->with(['work order running' => false, 'work order closed' => true])->group('integration', 'production');
