<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A17 PR-2, doc 54 W-11, D-165: finished goods found damaged in the FG warehouse go back to repair — asked by an inspector,
 * decided by a quality supervisor, never more than what no delivery holds.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

function frAsk(object $test, string $line, array $body = [], string $key = 'fr-ask-0001')
{
    return spa($test)->postJson('/api/v1/quality/fg-recalls', $body + ['stockLineId' => $line, 'qty' => '20', 'reasonCode' => 'VISUAL'], ['Idempotency-Key' => $key]);
}

function frApprove(object $test, string $id, string $key = 'fr-approve-0001')
{
    return spa($test)->postJson("/api/v1/quality/fg-recalls/{$id}/approve", [], ['Idempotency-Key' => $key]);
}

/** Signs in as an existing user, with the login limits cleared. */
function frAs(object $test, array $t, array $user): void
{
    viFreshLogins($user);
    spa($test)->postJson('/api/v1/auth/logout')->assertNoContent();
    signIn($test, $user, $t);
}

it('acceptance 7: FG goes back to repair by request and approval, is repaired, inspected and received again', function () {
    $f = dlFixture($this, $this->t);
    viFreshLogins();
    [$a] = $f['lots'];
    $year = substr($f['today'], 0, 4);
    $fg = ($f['line'])($a, 'UNRESTRICTED');
    frAsk($this, $fg)->assertForbidden(); // delivery does not ask

    $qci = rtSwitch($this, $this->t, 'QCI');
    frAsk($this, $fg, ['qty' => '91'])->assertStatus(422)->assertJsonValidationErrors(['qty']);
    frAsk($this, $fg, ['reasonCode' => 'OTHER'])->assertStatus(422)->assertJsonValidationErrors(['note']);
    $id = frAsk($this, $fg)->assertCreated()->assertJsonPath('data.status', 'SUBMITTED')->json('data.documentId');
    frAsk($this, $fg)->assertOk()->assertJsonPath('data.documentId', $id)->assertJsonPath('data.replayed', true);
    expect(fgStock($this->t, $f['item']['id'])['FG-01 / UNRESTRICTED'])->toBe('90'); // nothing moves yet
    frApprove($this, $id)->assertForbidden();
    // who asked never decides, also not with the approver's role
    AccessFixtures::grant($this->t, $qci['id'], 'QCS');
    frApprove($this, $id)->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');

    rtSwitch($this, $this->t, 'QCS');
    spa($this)->getJson("/api/v1/approvals/fg_recall/{$id}")->assertOk()->assertJsonPath('data.waiting', true);
    frApprove($this, $id)->assertCreated()->assertJsonPath('data.docNo', "FRC-P1-{$year}-0001");
    frApprove($this, $id)->assertOk()->assertJsonPath('data.replayed', true);
    // no repair area in this plant: the NG area
    expect(fgStock($this->t, $f['item']['id']))->toMatchArray(['FG-01 / UNRESTRICTED' => '70', 'NG-01 / REWORK' => '30']);
    spa($this)->getJson('/api/v1/query/quality.fg_recalls?filter[status]=POSTED')->assertOk()->assertJsonPath('data.0.code', "FRC-P1-{$year}-0001")
        ->assertJsonPath('data.0.qty', '20')->assertJsonPath('data.0.locationCode', 'FG-01')->assertJsonPath('data.0.repairLocationCode', 'NG-01');

    rtSwitch($this, $this->t, 'RPR');
    $rework = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select id from stock_balances where lot_id = ? and stock_status = 'REWORK'", [$a])->id);
    $order = spa($this)->postJson('/api/v1/production/rework-orders', ['stockLineId' => $rework, 'qty' => '20'], ['Idempotency-Key' => 'fr-order-0001'])->assertCreated()->json('data.id');
    spa($this)->postJson("/api/v1/production/rework-orders/{$order}/postings", ['goodQty' => '20'], ['Idempotency-Key' => 'fr-post-0001'])->assertCreated();
    frAs($this, $this->t, $qci);
    qcDispose($this, ($f['line'])($a, 'PENDING_QC'), [['outcome' => 'RELEASE', 'qty' => '20']], 'fr-qc-0001')->assertCreated();
    frAs($this, $this->t, $f['fgw']);
    fgReceive($this, $f, [['stockLineId' => ($f['line'])($a, 'QC_RELEASED'), 'qty' => '20']], ['locationId' => $f['fg1']], 'fr-fgr-0001')->assertCreated();
    expect(fgStock($this->t, $f['item']['id'])['FG-01 / UNRESTRICTED'])->toBe('90');
})->group('integration', 'quality');

it('takes only what no delivery holds, when asked and again when approved; picked goods are put back first', function () {
    $f = dlFixture($this, $this->t);
    [$a] = $f['lots'];
    $fg = ($f['line'])($a, 'UNRESTRICTED');
    $allocation = dlAllocate($this, $f, [['stockLineId' => $fg, 'qty' => '70']])->assertCreated()->json('data.allocationIds.0');
    viFreshLogins($f['dlv'], $f['fgw']);
    $qci = rtSwitch($this, $this->t, 'QCI');
    frAsk($this, $fg, ['qty' => '21'])->assertStatus(422)->assertJsonValidationErrors(['qty']);
    $id = frAsk($this, $fg)->assertCreated()->json('data.documentId');

    // the request reserves nothing: delivery allocates 10 more, so only 10 are left when it is decided
    frAs($this, $this->t, $f['dlv']);
    dlAllocate($this, $f, [['stockLineId' => $fg, 'qty' => '10']], 'dl-alloc-0002')->assertCreated();
    $qcs = rtSwitch($this, $this->t, 'QCS');
    frApprove($this, $id)->assertStatus(409)->assertJsonPath('code', 'INSUFFICIENT_AVAILABLE');
    spa($this)->postJson("/api/v1/quality/fg-recalls/{$id}/reject", ['reason' => 'Needed for the delivery'])->assertNoContent();
    expect(rvStatus($this->t, $id))->toBe('REJECTED')->and(fgStock($this->t, $f['item']['id'])['FG-01 / UNRESTRICTED'])->toBe('90');

    frAs($this, $this->t, $f['fgw']);
    spa($this)->postJson('/api/v1/delivery/picks', ['plantId' => $f['plant'], 'lines' => [['allocationId' => $allocation, 'qty' => '70']]], ['Idempotency-Key' => 'fr-pick-0001'])->assertCreated();
    frAs($this, $this->t, $qci);
    frAsk($this, ($f['line'])($a, 'UNRESTRICTED', $f['staging']), ['qty' => '1'], 'fr-ask-0002')->assertStatus(422)->assertJsonValidationErrors(['stockLineId']);
})->group('integration', 'quality');

it('is undone by an approved reversal, after its rework order', function () {
    $f = dlFixture($this, $this->t);
    viFreshLogins();
    [$a] = $f['lots'];
    rtSwitch($this, $this->t, 'QCI');
    $id = frAsk($this, ($f['line'])($a, 'UNRESTRICTED'))->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'QCS');
    frApprove($this, $id)->assertCreated();
    $rework = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne("select id from stock_balances where lot_id = ? and stock_status = 'REWORK'", [$a])->id);
    // the whole line: the 5 of production and the 20 pulled back
    $order = spa($this)->postJson('/api/v1/production/rework-orders', ['stockLineId' => $rework, 'qty' => '25'], ['Idempotency-Key' => 'fr-order-0001'])->assertCreated()->json('data');
    rtSwitch($this, $this->t, 'INV');
    rvRequest($this, $id, 'fr-rv-0001')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
    rtSwitch($this, $this->t, 'RPR');
    spa($this)->postJson("/api/v1/production/rework-orders/{$order['id']}/actions/cancel", ['reason' => 'Wrong lot pulled'], ['If-Match' => '"'.$order['version'].'"'])->assertOk();
    viFreshLogins();
    rtSwitch($this, $this->t, 'INV');
    $rv = rvRequest($this, $id, 'fr-rv-0002')->assertCreated()->json('data.documentId');
    // owner 2026-12-23: quality decides it, not the inventory approver — also in the database
    $csa = rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, $rv, 'fr-rv-0004')->assertForbidden();
    try {
        asApp($this->t, (string) $csa['id'], fn (EoraPostgresConnection $db) => $db->update(
            "update inventory_documents set status = 'REJECTED', decided_by = c.actor, decided_at = now(), reject_reason = 'No' from ctx_api.context() c where id = ?", [$rv]));
        $this->fail('decided the reversal of a recall without the quality permission');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('42501')->and($e->getMessage())->toContain('decided by a quality approver');
    }
    rtSwitch($this, $this->t, 'QCS');
    spa($this)->getJson("/api/v1/approvals/reversal/{$rv}")->assertOk()->assertJsonPath('data.waiting', true)->assertJsonPath('data.roles.0.code', 'QCS');
    rvApprove($this, $rv, 'fr-rv-0003')->assertCreated();
    expect(fgStock($this->t, $f['item']['id']))->toMatchArray(['FG-01 / UNRESTRICTED' => '90', 'NG-01 / REWORK' => '10']);
})->group('integration', 'quality');

it('is not undone once its goods were repaired, also when other goods of the lot lie in repair', function () {
    $f = dlFixture($this, $this->t);
    viFreshLogins();
    $fg = ($f['line'])($f['lots'][0], 'UNRESTRICTED');
    $rework = fn () => (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne("select id from stock_balances where lot_id = ? and stock_status = 'REWORK'", [$f['lots'][0]])->id);
    rtSwitch($this, $this->t, 'QCI');
    $first = frAsk($this, $fg)->assertCreated()->json('data.documentId');
    $second = frAsk($this, $fg, [], 'fr-ask-0002')->assertCreated()->json('data.documentId');
    $qcs = rtSwitch($this, $this->t, 'QCS');
    frApprove($this, $first)->assertCreated();
    rtSwitch($this, $this->t, 'RPR');
    $order = spa($this)->postJson('/api/v1/production/rework-orders', ['stockLineId' => $rework(), 'qty' => '20'], ['Idempotency-Key' => 'fr-order-0001'])->assertCreated()->json('data.id');
    spa($this)->postJson("/api/v1/production/rework-orders/{$order}/postings", ['goodQty' => '20'], ['Idempotency-Key' => 'fr-post-0001'])->assertCreated();
    frAs($this, $this->t, $qcs);
    frApprove($this, $second, 'fr-approve-0002')->assertCreated(); // the line holds 25 again
    rtSwitch($this, $this->t, 'INV');
    rvRequest($this, $first, 'fr-rv-0001')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
    $rv = rvRequest($this, $second, 'fr-rv-0002')->assertCreated()->json('data.documentId');

    // moved to another repair area between the request and its approval: refused then, by the service and by the database
    $ng2 = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type)
         select tenant_id, plant_id, warehouse_id, 'REPAIR-02', 'Second repair area', 'NG_AREA' from locations where id = ? returning id", [$f['ng']])->id);
    spa($this)->postJson('/api/v1/inventory/transfers', ['plantId' => $f['plant'], 'itemId' => $f['item']['id'], 'lotId' => $f['lots'][0], 'stockStatus' => 'REWORK',
        'fromLocationId' => $f['ng'], 'toLocationId' => $ng2, 'qty' => '5'], ['Idempotency-Key' => 'fr-move-0001'])->assertCreated();
    viFreshLogins();
    $approver = rtSwitch($this, $this->t, 'QCS');
    rvApprove($this, $rv, 'fr-rv-0003')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
    try {
        asApp($this->t, (string) $approver['id'], fn (EoraPostgresConnection $db) => $db->update(
            "update inventory_documents set status = 'POSTED', decided_by = c.actor, decided_at = now(), posted_by = c.actor, posted_at = now(), doc_no = 'REV-P1-2026-9999',
                    production_date = effective_date from ctx_api.context() c where id = ?", [$rv]));
        $this->fail('reversed a recall whose goods moved on');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514')->and($e->getMessage())->toContain('repaired or moved since');
    }
})->group('integration', 'quality');

it('holds who asks and who decides in the database', function () {
    $f = dlFixture($this, $this->t);
    viFreshLogins();
    $qci = rtSwitch($this, $this->t, 'QCI');
    $id = frAsk($this, ($f['line'])($f['lots'][0], 'UNRESTRICTED'))->assertCreated()->json('data.documentId');
    $refused = function (string $user, string $sql, array $bind) {
        try {
            asApp($this->t, $user, fn (EoraPostgresConnection $db) => $db->statement($sql, $bind));
            $this->fail('accepted: '.$sql);
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('42501');
        }
    };
    $actor = '(select c.actor from ctx_api.context() c)';
    // another person without the approver's permission, and the requester
    foreach ([$f['fgw'], $qci] as $user) {
        $refused((string) $user['id'], "update inventory_documents set status = 'REJECTED', decided_by = {$actor}, decided_at = now(), reject_reason = 'No' where id = ?", [$id]);
    }
    $refused((string) $f['fgw']['id'], "insert into inventory_documents (tenant_id, plant_id, doc_type, status, effective_date, requested_by, submitted_at, reason_code, request, idempotency_key)
        select tenant_id, plant_id, doc_type, 'SUBMITTED', effective_date, {$actor}, now(), reason_code, request, 'fr-direct-0001' from inventory_documents where id = ?", [$id]);
})->group('integration', 'quality');
