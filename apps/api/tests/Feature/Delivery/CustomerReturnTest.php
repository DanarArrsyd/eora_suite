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
 * A10 PR-1 (doc 45 §3.1–§3.4a, D-152): customer returns and replacement obligations. shFixture ships schedule line 1
 * (100 PCS: 90 of lot A, 10 of lot B) to OEM-A; five of lot A come back rusty.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

it('acceptance 1–2: rusty goods come back held at QC with their lot, the delivered schedule line stays fulfilled, an obligation opens', function () {
    $f = crShipped($this, $this->t);
    [$a, $b] = $f['lots'];

    $returnable = spa($this)->getJson("/api/v1/delivery/shipments/{$f['shipment']}/returnable")->assertOk()->json('data.lines');
    expect(array_map(static fn (array $l) => [$l['lotId'], $l['shippedQty'], $l['returnableQty']], $returnable))->toBe([[$a, '90', '90'], [$b, '10', '10']]);

    // R-7: Other needs its note; only what this shipment delivered, at most what is left of it
    crReturn($this, $f, ['reasonCode' => 'OTHER'], 'cr-return-0009')->assertStatus(422)->assertJsonValidationErrors(['reasonNote']);
    crReturn($this, $f, ['lines' => [['lotId' => $a, 'qty' => '91']]], 'cr-return-0008')->assertStatus(422)->assertJsonValidationErrors(['lines.0.qty']);
    crReturn($this, $f, ['lines' => [['qty' => '1']]], 'cr-return-0007')->assertStatus(422)->assertJsonValidationErrors(['lines.0.lotId']);

    $posted = crReturn($this, $f)->assertCreated()->json('data');
    expect($posted['docNo'] ?? $posted['code'] ?? '')->toMatch('/^CRT-P1-\d{4}-0001$/');
    crReturn($this, $f)->assertOk(); // the same request again answers as it posted

    $read = spa($this)->getJson("/api/v1/delivery/customer-returns/{$posted['documentId']}")->assertOk()->json('data');
    expect($read)->toMatchArray(['status' => 'POSTED', 'customerCode' => 'OEM-A', 'reasonCode' => 'RUST', 'shipmentId' => $f['shipment']])
        ->and($read['lines'])->toHaveCount(1)->and($read['lines'][0]['qty'])->toBe('5')
        ->and($read['obligation'])->toMatchArray(['status' => 'OPEN', 'qty' => '5']);

    AccessFixtures::run($this->t, function (EoraPostgresConnection $db) use ($f, $a) {
        // R-2: the kanban stays fulfilled; R-3: the five wait at QC on hold, same lot (owner unchanged)
        expect($db->selectOne('select status from delivery_schedule_lines where id = ?', [$f['schedule']])->status)->toBe('FULFILLED')
            ->and((string) $db->selectOne("select trim_scale(b.qty)::text as q from stock_balances b join locations l on l.id = b.location_id
                                            where l.location_type = 'QC_AREA' and b.stock_status = 'HOLD' and b.lot_id = ?", [$a])->q)->toBe('5')
            ->and((string) $db->selectOne('select schedule_line_id from replacement_obligations')->schedule_line_id)->toBe($f['schedule']);
    });
    expect(spa($this)->getJson("/api/v1/delivery/shipments/{$f['shipment']}/returnable")->assertOk()->json('data.lines.0.returnableQty'))->toBe('85');
    spa($this)->getJson('/api/v1/query/delivery.customer_returns')->assertOk()->assertJsonPath('data.0.obligationStatus', 'OPEN')->assertJsonPath('data.0.qty', '5');

    // a return is posted by delivery or the FG warehouse only, also in SQL
    $ppc = rtSwitch($this, $this->t, 'PPC');
    crReturn($this, $f, [], 'cr-return-0006')->assertForbidden();
    try {
        asApp($this->t, (string) $ppc['id'], fn (EoraPostgresConnection $db) => $db->insert(
            "insert into inventory_documents (tenant_id, plant_id, doc_type, status, effective_date, posted_at, posted_by, source_type, source_id)
             values (?, ?, 'CUSTOMER_RETURN', 'POSTED', current_date, now(), ?, 'customer', ?)", [$this->t['tenant'], $f['plant'], $ppc['id'], $f['customer']]));
        $this->fail('a planner posted a customer return');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('42501');
    }
})->group('integration', 'delivery');

it('§3.4a / R-5: a shipment is reversed after its return; a return voids its obligation; a cancellation needs a second person', function () {
    $f = crShipped($this, $this->t);
    $return = crReturn($this, $f)->assertCreated()->json('data.documentId');
    $obligation = spa($this)->getJson("/api/v1/delivery/customer-returns/{$return}")->json('data.obligation');

    // the need date changes while it is open (If-Match)
    $obligation = spa($this)->patchJson("/api/v1/delivery/replacement-obligations/{$obligation['id']}", ['needDate' => date('Y-m-d', strtotime($f['today'].' +2 days'))],
        ['If-Match' => '"'.$obligation['version'].'"'])->assertOk()->json('data');

    // R-5: delivery asks to cancel, never decides it itself; a second person does
    $asked = spa($this)->postJson("/api/v1/delivery/replacement-obligations/{$obligation['id']}/actions/request-cancel", ['reason' => 'Credit note instead'],
        ['If-Match' => '"'.$obligation['version'].'"'])->assertOk()->json('data');
    AccessFixtures::grant($this->t, $f['dlv']['id'], 'CSA');
    signIn($this, $f['dlv'], $this->t);
    spa($this)->postJson("/api/v1/delivery/replacement-obligations/{$obligation['id']}/actions/approve-cancel", [], ['If-Match' => '"'.$asked['version'].'"'])
        ->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');
    rtSwitch($this, $this->t, 'CSA');
    $refused = spa($this)->postJson("/api/v1/delivery/replacement-obligations/{$obligation['id']}/actions/reject-cancel", ['reason' => 'Customer wants goods'],
        ['If-Match' => '"'.$asked['version'].'"'])->assertOk()->assertJsonPath('data.status', 'OPEN')->assertJsonPath('data.cancelReason', null)->json('data');
    // UAT V-3: who asked hears who refused and why, with the return to open
    $told = AccessFixtures::run(['tenant' => $this->t['tenant'], 'actor' => $f['dlv']['id']], fn (EoraPostgresConnection $db) => $db->select("select kind, title, body, message_key, params, deep_link, action_required from inbox_notifications where message_key = 'inbox.cancelRefused'"));
    $returnNo = spa($this)->getJson("/api/v1/delivery/customer-returns/{$return}")->json('data.code');
    expect($told)->toHaveCount(1)->and($told[0]->title)->toBe("Cancellation refused: {$returnNo}")->and($told[0]->body)->toContain('Reason: Customer wants goods')
        ->and($told[0]->deep_link)->toBe("/delivery/customer-returns?return={$return}")->and($told[0]->action_required)->toBeFalse()
        ->and(json_decode((string) $told[0]->params, true)['reason'])->toBe('Customer wants goods');

    // the shipment waits for its return to be reversed
    $inv = rtSwitch($this, $this->t, 'INV');
    spa($this)->postJson('/api/v1/inventory/reversals', ['documentId' => $f['shipment'], 'reason' => 'Wrong shipment'], ['Idempotency-Key' => 'cr-rev-0001'])
        ->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
    $undo = spa($this)->postJson('/api/v1/inventory/reversals', ['documentId' => $return, 'reason' => 'Entered twice'], ['Idempotency-Key' => 'cr-rev-0002'])
        ->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    spa($this)->postJson("/api/v1/inventory/reversals/{$undo}/approve", [], ['Idempotency-Key' => 'cr-rev-0003'])->assertCreated();
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne('select status from replacement_obligations where id = ?', [$refused['id']])->status))
        ->toBe('VOIDED');
    signIn($this, $inv, $this->t);
    spa($this)->postJson('/api/v1/inventory/reversals', ['documentId' => $f['shipment'], 'reason' => 'Wrong shipment'], ['Idempotency-Key' => 'cr-rev-0004'])->assertCreated();

})->group('integration', 'delivery');

it('R-5: a cancelled obligation is decided by a second person and then never changes', function () {
    $f = crShipped($this, $this->t);
    $return = crReturn($this, $f)->assertCreated()->json('data.documentId');
    $o = spa($this)->getJson("/api/v1/delivery/customer-returns/{$return}")->json('data.obligation');
    $o = spa($this)->postJson("/api/v1/delivery/replacement-obligations/{$o['id']}/actions/request-cancel", ['reason' => 'Credit note instead'],
        ['If-Match' => '"'.$o['version'].'"'])->assertOk()->json('data');
    rtSwitch($this, $this->t, 'CSA');
    $o = spa($this)->postJson("/api/v1/delivery/replacement-obligations/{$o['id']}/actions/approve-cancel", [], ['If-Match' => '"'.$o['version'].'"'])
        ->assertOk()->assertJsonPath('data.status', 'CANCELLED')->json('data');
    signIn($this, $f['dlv'], $this->t);
    spa($this)->patchJson("/api/v1/delivery/replacement-obligations/{$o['id']}", ['needDate' => $f['today']], ['If-Match' => '"'.$o['version'].'"'])->assertStatus(409);
})->group('integration', 'delivery');

it('R-9 / R-10: QC decides returned goods through the hold flow, marked so the work orders that made them are not reopened', function () {
    $f = crShipped($this, $this->t);
    [$a] = $f['lots'];
    $return = crReturn($this, $f)->assertCreated()->json('data.documentId');
    $held = crHeld($this->t, $f, $a);
    rtSwitch($this, $this->t, 'QCI');
    // R-9, D-165 W-6: from hold reject or rework in policy; the release is asked of QCS
    spa($this)->postJson('/api/v1/quality/dispositions', ['stockLineId' => $held, 'lines' => [['outcome' => 'RELEASE', 'qty' => '1']]],
        ['Idempotency-Key' => 'cr-qc-0001'])->assertStatus(422);
    // more than the 5 returned at once is refused: returned goods are decided on their own
    spa($this)->postJson('/api/v1/quality/dispositions', ['stockLineId' => $held, 'lines' => [['outcome' => 'REJECT', 'qty' => '6', 'reasonCode' => 'VISUAL']]],
        ['Idempotency-Key' => 'cr-qc-0005'])->assertStatus(422);
    $reject = spa($this)->postJson('/api/v1/quality/dispositions', ['stockLineId' => $held, 'lines' => [['outcome' => 'REJECT', 'qty' => '3', 'reasonCode' => 'VISUAL']]],
        ['Idempotency-Key' => 'cr-qc-0002'])->assertCreated()->json('data.documentId');
    $release = spa($this)->postJson('/api/v1/quality/release-requests', ['stockLineId' => $held, 'qty' => '2', 'reason' => 'Rust wiped off, within limits'],
        ['Idempotency-Key' => 'cr-qc-0003'])->assertCreated()->json('data.documentId');
    // the rejected returned goods stay returned goods at the NG area: their release request is marked too
    $rejected = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select b.id from stock_balances b join locations l on l.id = b.location_id
          where l.location_type = 'NG_AREA' and b.stock_status = 'REJECTED' and b.lot_id = ? and b.plant_id = ?", [$a, $f['plant']])->id);
    $again = spa($this)->postJson('/api/v1/quality/release-requests', ['stockLineId' => $rejected, 'qty' => '1', 'reason' => 'Re-checked, usable'],
        ['Idempotency-Key' => 'cr-qc-0004'])->assertCreated()->json('data.documentId');
    $marked = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => array_map(static fn ($r) => (string) $r->document_id,
        $db->select('select document_id from customer_return_dispositions order by created_at, document_id')));
    expect($marked)->toEqualCanonicalizing([$reject, $release, $again])
        ->and(spa($this)->getJson("/api/v1/query/quality.dispositions?filter[id]={$reject}")->json('data.0.fromCustomerReturn'))->toBeTrue();

    // QC decided its goods: the return is no longer reversed (the decision first)
    rtSwitch($this, $this->t, 'INV');
    spa($this)->postJson('/api/v1/inventory/reversals', ['documentId' => $return, 'reason' => 'Entered twice'], ['Idempotency-Key' => 'cr-rev-0010'])
        ->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
})->group('integration', 'delivery');

it('R-5 in the database: only shipments replace an obligation, and a cancellation is one decision by a second person', function () {
    $f = crShipped($this, $this->t);
    $return = crReturn($this, $f)->assertCreated()->json('data.documentId');
    $o = spa($this)->getJson("/api/v1/delivery/customer-returns/{$return}")->json('data.obligation');
    $csa = rtSwitch($this, $this->t, 'CSA');
    $refused = function (string $sql, string $state) use ($csa, $o) {
        try {
            asApp($this->t, (string) $csa['id'], fn (EoraPostgresConnection $db) => $db->update($sql, [$o['id']]));
            $this->fail('changed the obligation: '.$sql);
        } catch (QueryException $e) {
            expect($e->getCode())->toBe($state);
        }
    };
    $refused("update replacement_obligations set status = 'REPLACED' where id = ?", '23514');
    // no request to decide
    $refused("update replacement_obligations set status = 'CANCELLED', cancel_decided_by = (select c.actor from ctx_api.context() c), cancel_decided_at = now() where id = ?", '42501');
    // a decision without cancelling
    $refused('update replacement_obligations set cancel_decided_by = (select c.actor from ctx_api.context() c), cancel_decided_at = now() where id = ?', '42501');
})->group('integration', 'delivery');

it('D-165 W-6: goods back from the customer are repaired on their own and released only by a second person', function () {
    $f = crShipped($this, $this->t);
    [$a] = $f['lots'];
    crReturn($this, $f)->assertCreated();
    $held = crHeld($this->t, $f, $a);
    $line = fn (string $type, string $status) => (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        'select b.id from stock_balances b join locations l on l.id = b.location_id where l.location_type = ? and b.stock_status = ? and b.lot_id = ? and b.plant_id = ? and b.qty > 0',
        [$type, $status, $a, $f['plant']]))->id;
    rtSwitch($this, $this->t, 'QCI');
    qcDispose($this, $held, [['outcome' => 'REWORK', 'qty' => '4', 'reasonCode' => 'VISUAL']], 'cr-rw-0001')->assertCreated();

    rtSwitch($this, $this->t, 'RPR');
    $order = spa($this)->postJson('/api/v1/production/rework-orders', ['stockLineId' => $line('NG_AREA', 'REWORK'), 'qty' => '4'], ['Idempotency-Key' => 'cr-rw-0002'])
        ->assertCreated()->assertJsonPath('data.customerReturn', true)->json('data.id');

    // the ordered returned goods stay, although production rework of the lot lies on the same line
    $rework = $line('NG_AREA', 'REWORK');
    $ng = (array) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "with other as (insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type)
           select l.tenant_id, l.plant_id, l.warehouse_id, 'NG-02', 'Second NG area', 'NG_AREA' from locations l join stock_balances b on b.location_id = l.id where b.id = ? returning id)
         select b.plant_id as \"plantId\", b.item_id as \"itemId\", b.lot_id as \"lotId\", b.location_id as \"fromLocationId\", other.id as \"toLocationId\", trim_scale(b.qty)::text as qty
           from stock_balances b, other where b.id = ?", [$rework, $rework]));
    expect((float) $ng['qty'])->toBeGreaterThanOrEqual(8.0);
    rtSwitch($this, $this->t, 'INV');
    spa($this)->postJson('/api/v1/inventory/transfers', ['qty' => '4', 'stockStatus' => 'REWORK'] + $ng, ['Idempotency-Key' => 'cr-rw-0010'])
        ->assertStatus(422)->assertJsonValidationErrors(['qty']);

    viFreshLogins($f['dlv']);
    // a second return of the lot, posted by mistake; it is reversed at the end
    spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
    signIn($this, $f['dlv'], $this->t);
    $second = crReturn($this, $f, ['lines' => [['lotId' => $a, 'qty' => '3']]], 'cr-return-0002')->assertCreated()->json('data.documentId');

    rtSwitch($this, $this->t, 'PRL');
    // the 4 returned pieces are ordered; what is left to order is production's
    spa($this)->getJson("/api/v1/quality/stock-lines/{$rework}/origins")->assertOk()->assertJsonPath('data.customerReturnQty', '0')
        ->assertJsonPath('data.productionQty', fn ($q) => (float) $q > 0);
    spa($this)->postJson("/api/v1/production/rework-orders/{$order}/postings", ['goodQty' => '4'], ['Idempotency-Key' => 'cr-rw-0003'])->assertCreated();

    // the return keeps its mark through the repair: an inspector asks, a quality supervisor decides
    rtSwitch($this, $this->t, 'QCI');
    $pending = $line('QC_AREA', 'PENDING_QC');
    qcDispose($this, $pending, [['outcome' => 'RELEASE', 'qty' => '4']], 'cr-rw-0004')->assertStatus(422)->assertJsonValidationErrors(['stockLineId']);
    $asked = spa($this)->postJson('/api/v1/quality/release-requests', ['stockLineId' => $pending, 'qty' => '4', 'reason' => 'Repaired and checked again'],
        ['Idempotency-Key' => 'cr-rw-0005'])->assertCreated()->json('data.documentId');
    // asked for, so nothing of them is left to decide
    spa($this)->getJson("/api/v1/quality/stock-lines/{$pending}/origins")->assertOk()->assertJsonPath('data.customerReturnQty', '0');
    // the waiting request does not turn them into production goods: no direct release, no second request, no move
    qcDispose($this, $pending, [['outcome' => 'RELEASE', 'qty' => '4']], 'cr-rw-0007')->assertStatus(422)->assertJsonValidationErrors(['stockLineId']);
    spa($this)->postJson('/api/v1/quality/release-requests', ['stockLineId' => $pending, 'qty' => '1', 'reason' => 'Asked once more'],
        ['Idempotency-Key' => 'cr-rw-0008'])->assertStatus(422)->assertJsonValidationErrors(['stockLineId']);
    // nor past the API: an unmarked release of them is refused at commit
    $qci = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne('select requested_by from inventory_documents where id = ?', [$asked]))->requested_by;
    expect(fn () => asApp($this->t, $qci, function (EoraPostgresConnection $db) use ($f, $pending) {
        $b = $db->selectOne('select location_id, item_id, lot_id from stock_balances where id = ?', [$pending]);

        return app(InventoryPostingService::class)->post($db, new PostingCommand('QC_DISPOSITION', $f['plant'], 'cr-rw-0009', [
            new PostingLeg('QC_RELEASE', $b->location_id, $b->item_id, $b->lot_id, 'PENDING_QC', '-4'),
            new PostingLeg('QC_RELEASE', $b->location_id, $b->item_id, $b->lot_id, 'QC_RELEASED', '4'),
        ]));
    }))->toThrow(DomainProblem::class);
    expect(spa($this)->getJson("/api/v1/query/quality.dispositions?filter[id]={$asked}")->json('data.0'))->toMatchArray(['fromCustomerReturn' => true, 'fromRepair' => false]);
    rtSwitch($this, $this->t, 'QCS');
    spa($this)->postJson("/api/v1/quality/release-requests/{$asked}/approve", [], ['Idempotency-Key' => 'cr-rw-0006'])->assertCreated();
    viFreshLogins($f['dlv']);
    // QC decided the first return's goods, not the second's: that one is still reversed
    rtSwitch($this, $this->t, 'INV');
    rvRequest($this, $second, 'cr-rw-0011')->assertCreated();
})->group('integration', 'delivery');
