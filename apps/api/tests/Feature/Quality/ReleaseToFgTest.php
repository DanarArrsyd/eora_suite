<?php

declare(strict_types=1);

use App\Platform\Access\SelfApprovalsQuery;
use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * QC OK to FG in one act (D-171, doc 57 R-1..R-3): one tap of the inspector posts the disposition and the FG receipt, one
 * request undoes both; two documents in the ledger, both or none (acceptance 5 and 6).
 */

/** qcFixture (90 pieces pending QC) with an FG location and the plant switched on. Signed in as an inspector. */
function rfFixture(object $test, array $t, bool $on = true, bool $location = true): array
{
    $f = qcFixture($test, $t);
    $fg = AccessFixtures::run($t, function (EoraPostgresConnection $db) use ($t, $f, $on, $location) {
        $db->update('update plants set qc_ok_to_fg = ? where id = ?', [$on ? 'true' : 'false', $f['plant']]);

        return $location ? (string) $db->selectOne(
            "insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type) values (?, ?, (select id from warehouses where plant_id = ? and code = 'RM'), 'FG-01', 'FG rack', 'FG_WAREHOUSE') returning id",
            [$t['tenant'], $f['plant'], $f['plant']])->id : null;
    });

    return $f + ['fg' => $fg];
}

/** @return list<string> "type status" of every document of the tenant with one of the types, in posting order */
function rfDocs(array $t, string ...$types): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(static fn (stdClass $d) => "{$d->doc_type} {$d->status}", $db->select(
        'select doc_type, status from inventory_documents where doc_type = any(?::text[]) order by id', ['{'.implode(',', $types).'}'])));
}

function rfReverse(object $test, string $document, string $key = 'rf-reverse-01')
{
    return spa($test)->postJson('/api/v1/inventory/reversals', ['documentId' => $document, 'reason' => 'Wrong lot decided'], ['Idempotency-Key' => $key]);
}

function rfApprove(object $test, string $reversal, string $key = 'rf-approve-01')
{
    return spa($test)->postJson("/api/v1/inventory/reversals/{$reversal}/approve", [], ['Idempotency-Key' => $key]);
}

it('puts what QC releases into FG in one act, exactly once (acceptance 5)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = rfFixture($this, $t);
    $before = prStock($t, $f['item']['id']);

    expect(spa($this)->getJson("/api/v1/quality/stock-lines/{$f['pending']}/origins")->assertOk()->json('data.releaseToFg'))->toBeTrue();
    // a mixed decision: only the released pieces become FG
    $lines = [['outcome' => 'RELEASE', 'qty' => '60'], ['outcome' => 'REWORK', 'qty' => '10', 'reasonCode' => 'BURR']];
    $posted = qcDispose($this, $f['pending'], $lines)->assertCreated()->json('data');
    expect($posted['fgReceiptNo'])->toStartWith('FGR-');
    $after = prStock($t, $f['item']['id']);
    expect($after['FG-01 / UNRESTRICTED'])->toBe('60')->and($after['QC-01 / PENDING_QC'])->toBe('20')
        ->and($after)->not->toHaveKey('QC-01 / QC_RELEASED')
        ->and(array_sum($after))->toEqual(array_sum($before));

    // a retry answers with both documents and posts nothing
    $again = qcDispose($this, $f['pending'], $lines)->assertOk()->json('data');
    expect($again)->toMatchArray(['documentId' => $posted['documentId'], 'fgReceiptId' => $posted['fgReceiptId'], 'fgReceiptNo' => $posted['fgReceiptNo'], 'replayed' => true]);
    expect(prStock($t, $f['item']['id']))->toBe($after)
        ->and(rfDocs($t, 'QC_DISPOSITION', 'FG_RECEIPT'))->toBe(['QC_DISPOSITION POSTED', 'FG_RECEIPT POSTED']);

    // nothing released, nothing received
    expect(qcDispose($this, $f['pending'], [['outcome' => 'HOLD', 'qty' => '20', 'reasonCode' => 'VISUAL']], 'rf-hold-0001')->assertCreated()->json('data.fgReceiptNo'))->toBeNull();

    // the release of the held pieces, decided by a second person, goes to FG too
    $hold = $f['line']('QC_AREA', 'HOLD');
    $asked = spa($this)->postJson('/api/v1/quality/release-requests', ['stockLineId' => $hold, 'qty' => '20', 'reason' => 'Measured again, fine'], ['Idempotency-Key' => 'rf-ask-0001'])->assertCreated()->json('data');
    rtSwitch($this, $t, 'QCS');
    $approved = spa($this)->postJson("/api/v1/quality/release-requests/{$asked['documentId']}/approve", [], ['Idempotency-Key' => 'rf-ok-00001'])->assertCreated()->json('data');
    expect($approved['fgReceiptNo'])->toStartWith('FGR-')->and(prStock($t, $f['item']['id'])['FG-01 / UNRESTRICTED'])->toBe('80');
})->group('integration', 'quality');

it('waits for the FG warehouse in a plant that did not switch it on, and decides nothing without an FG location', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = rfFixture($this, $t, on: false, location: false);
    expect(qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '30']])->assertCreated()->json('data.fgReceiptNo'))->toBeNull();
    expect(prStock($t, $f['item']['id'])['QC-01 / QC_RELEASED'])->toBe('30');

    // switched on by whoever keeps the plant; what was released before keeps waiting for the FG receipt
    rtSwitch($this, $t, 'SUP');
    $plant = collect(spa($this)->getJson('/api/v1/query/core.plants')->assertOk()->json('data'))->firstWhere('id', $f['plant']);
    expect($plant['qcOkToFg'])->toBeFalse();
    spa($this)->patchJson("/api/v1/core/plants/{$f['plant']}", ['name' => $plant['name'], 'qcOkToFg' => true], ['If-Match' => '"'.$plant['version'].'"'])->assertOk()->assertJsonPath('data.qcOkToFg', true);
    signIn($this, $f['qci'], $t);
    qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '30']], 'rf-no-place-1')->assertStatus(409)->assertJsonPath('code', 'NO_FG_LOCATION');
    // both or none
    expect(prStock($t, $f['item']['id'])['QC-01 / PENDING_QC'])->toBe('60')->and(rfDocs($t, 'QC_DISPOSITION', 'FG_RECEIPT'))->toBe(['QC_DISPOSITION POSTED']);
})->group('integration', 'quality');

it('keeps the output reporter out, and the receipt only with its own release in the database (SoD-01, acceptance 6)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = rfFixture($this, $t);
    signIn($this, $f['prl'], $t);
    qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '30']])->assertForbidden();
    signIn($this, $f['qci'], $t);
    // the inspector has no FG receipt of their own
    spa($this)->postJson('/api/v1/warehouse/fg-receipts', ['plantId' => $f['plant'], 'lines' => [['stockLineId' => $f['pending'], 'qty' => '1']]], ['Idempotency-Key' => 'rf-direct-01'])->assertForbidden();
    $posted = qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '30']])->assertCreated()->json('data');

    $receipt = fn (?string $source) => fn (EoraPostgresConnection $db) => $db->insert(
        "insert into inventory_documents (tenant_id, plant_id, doc_type, doc_no, status, effective_date, production_date, calendar_date, posted_at, posted_by, idempotency_key, source_type, source_id)
         values ((select c.tenant from ctx_api.context() c), ?, 'FG_RECEIPT', 'FGR-X-1', 'POSTED', ?, ?, ?, now(), (select c.actor from ctx_api.context() c), 'rf-sql-0001', ?, ?)",
        [$f['plant'], $f['today'], $f['today'], $f['today'], $source === null ? null : 'qc_disposition', $source]);
    // not alone, and not for a release of an earlier transaction
    expect(fn () => asApp($t, $f['qci']['id'], $receipt(null)))->toThrow(QueryException::class, 'posted by the FG warehouse');
    expect(fn () => asApp($t, $f['qci']['id'], $receipt($posted['documentId'])))->toThrow(QueryException::class, 'only with its own disposition');
})->group('integration', 'quality');

it('undoes both with one request, asked for either document and decided by a quality supervisor (R-3)', function (string $asked) {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = rfFixture($this, $t);
    $before = prStock($t, $f['item']['id']);
    $posted = qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '60'], ['outcome' => 'REJECT', 'qty' => '5', 'reasonCode' => 'CRACK']])->assertCreated()->json('data');
    $document = $posted[$asked];
    $request = rfReverse($this, $document)->assertCreated()->json('data.documentId');
    expect(rfReverse($this, $document)->assertOk()->json('data.documentId'))->toBe($request);
    rfReverse($this, $posted['documentId'], 'rf-reverse-02')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_PENDING');
    rfReverse($this, $posted['fgReceiptId'], 'rf-reverse-03')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_PENDING');

    // one row to decide, naming both; its half is not decided alone
    $rows = spa($this)->getJson('/api/v1/query/inventory.reversals')->assertOk()->json('data');
    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['id' => $request, 'originalId' => $posted['documentId'], 'alsoReversesCode' => $posted['fgReceiptNo']]);
    $half = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("select id from inventory_documents where source_type = 'reversal'")->id);
    rfApprove($this, $request)->assertForbidden();
    // the inventory approver decides neither
    rtSwitch($this, $t, 'INV');
    rfApprove($this, $request)->assertForbidden();
    rfApprove($this, $half)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    expect(prStock($t, $f['item']['id'])['FG-01 / UNRESTRICTED'])->toBe('60');

    rtSwitch($this, $t, 'QCS');
    rfApprove($this, $request)->assertCreated();
    rfApprove($this, $request)->assertOk();
    expect(prStock($t, $f['item']['id']))->toBe($before)
        ->and(rfDocs($t, 'QC_DISPOSITION', 'FG_RECEIPT', 'REVERSAL'))->toBe(['QC_DISPOSITION REVERSED', 'FG_RECEIPT REVERSED', 'REVERSAL POSTED', 'REVERSAL POSTED']);

    // the lot is decided again
    signIn($this, $f['qci'], $t);
    qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '90']], 'rf-again-001')->assertCreated();
    expect(prStock($t, $f['item']['id'])['FG-01 / UNRESTRICTED'])->toBe('90');
})->with(['the release' => 'documentId', 'the receipt' => 'fgReceiptId'])->group('integration', 'quality');

it('rejects both at once, and refuses the reversal of goods that were moved, when asked and when approved', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = rfFixture($this, $t);
    $posted = qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '60']])->assertCreated()->json('data');
    $request = rfReverse($this, $posted['documentId'])->assertCreated()->json('data.documentId');
    $qcs = rtSwitch($this, $t, 'QCS');
    spa($this)->postJson("/api/v1/inventory/reversals/{$request}/reject", ['reason' => 'The decision was right'])->assertNoContent();
    spa($this)->postJson("/api/v1/inventory/reversals/{$request}/reject", ['reason' => 'The decision was right'])->assertNoContent();
    expect(rfDocs($t, 'REVERSAL'))->toBe(['REVERSAL REJECTED', 'REVERSAL REJECTED'])->and(prStock($t, $f['item']['id'])['FG-01 / UNRESTRICTED'])->toBe('60');

    // asked again while free, moved to another rack before it is decided: neither half is undone
    signIn($this, $f['qci'], $t);
    $request = rfReverse($this, $posted['fgReceiptId'], 'rf-reverse-11')->assertCreated()->json('data.documentId');
    $move = function (string $from, string $to, string $key) use ($f, $t) {
        rtSwitch($this, $t, 'FGW');
        $lot = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne("select lot_id from stock_balances where item_id = ? and stock_status = 'UNRESTRICTED' and qty > 0", [$f['item']['id']])->lot_id);

        return spa($this)->postJson('/api/v1/inventory/transfers', ['plantId' => $f['plant'], 'itemId' => $f['item']['id'], 'lotId' => $lot, 'stockStatus' => 'UNRESTRICTED',
            'fromLocationId' => $from, 'toLocationId' => $to, 'qty' => '1'], ['Idempotency-Key' => $key]);
    };
    $other = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne(
        "insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type) values (?, ?, (select id from warehouses where plant_id = ? and code = 'RM'), 'FG-02', 'FG rack 2', 'FG_WAREHOUSE') returning id",
        [$t['tenant'], $f['plant'], $f['plant']])->id);
    $move($f['fg'], $other, 'rf-move-0001')->assertCreated();
    signIn($this, $qcs, $t);
    rfApprove($this, $request, 'rf-approve-11')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
    expect(rfDocs($t, 'QC_DISPOSITION', 'FG_RECEIPT'))->toBe(['QC_DISPOSITION POSTED', 'FG_RECEIPT POSTED']);
    spa($this)->postJson("/api/v1/inventory/reversals/{$request}/reject", ['reason' => 'Moved meanwhile'])->assertNoContent();
    rfReverse($this, $posted['documentId'], 'rf-reverse-12')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
})->group('integration', 'quality');

it('holds the two halves together in the database', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = rfFixture($this, $t);
    $posted = qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '60']])->assertCreated()->json('data');
    $insert = fn (string $document, ?string $with, string $key) => fn (EoraPostgresConnection $db) => $db->insert(
        "insert into inventory_documents (tenant_id, plant_id, doc_type, status, effective_date, requested_by, submitted_at, note, request, reverses_document_id, idempotency_key, source_type, source_id)
         values ((select c.tenant from ctx_api.context() c), ?, 'REVERSAL', 'SUBMITTED', ?, (select c.actor from ctx_api.context() c), now(), 'By hand', '{}', ?, ?, ?, ?)",
        [$f['plant'], $f['today'], $document, $key, $with === null ? null : 'reversal', $with]);
    expect(fn () => asApp($t, $f['qci']['id'], $insert($posted['fgReceiptId'], null, 'rf-sql-0011')))->toThrow(QueryException::class, 'reversed together with it');
    expect(fn () => asApp($t, $f['qci']['id'], $insert($posted['documentId'], null, 'rf-sql-0012')))->toThrow(PDOException::class, 'decided together');

    $request = rfReverse($this, $posted['documentId'])->assertCreated()->json('data.documentId');
    $half = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("select id from inventory_documents where source_type = 'reversal'")->id);
    $qcs = rtSwitch($this, $t, 'QCS');
    $inv = rtSwitch($this, $t, 'INV');
    $reject = fn (string $id) => fn (EoraPostgresConnection $db) => $db->update(
        "update inventory_documents set status = 'REJECTED', decided_by = (select c.actor from ctx_api.context() c), decided_at = now(), reject_reason = 'By hand' where id = ?", [$id]);
    expect(fn () => asApp($t, $inv['id'], $reject($half)))->toThrow(QueryException::class, 'quality supervisor');
    expect(fn () => asApp($t, $qcs['id'], $reject($half)))->toThrow(PDOException::class, 'decided together');
    expect(fn () => asApp($t, $qcs['id'], $reject($request)))->toThrow(PDOException::class, 'decided together');
})->group('integration', 'quality');

it('refuses the reversal once the goods are allocated to a delivery, when asked and when approved (R-3)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = rfFixture($this, $t);
    $posted = qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '60']])->assertCreated()->json('data');
    [$customer, $part, $stock] = AccessFixtures::run($t, function (EoraPostgresConnection $db) use ($t, $f) {
        $customer = (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-X', 'Sample customer') returning id", [$t['tenant']])->id;

        return [$customer, (string) $db->selectOne("insert into customer_items (tenant_id, customer_id, item_id, customer_part_no, effective_from) values (?, ?, ?, 'X-100', '2026-01-01') returning id", [$t['tenant'], $customer, $f['item']['id']])->id,
            (string) $db->selectOne("select id from stock_balances where location_id = ? and stock_status = 'UNRESTRICTED'", [$f['fg']])->id];
    });
    $request = rfReverse($this, $posted['documentId'])->assertCreated()->json('data.documentId');

    rtSwitch($this, $t, 'DLV');
    $so = spa($this)->postJson('/api/v1/demand/sales-orders', ['plantId' => $f['plant'], 'customerId' => $customer])->assertCreated()->json('data');
    $so = spa($this)->json('PUT', "/api/v1/demand/sales-orders/{$so['id']}/lines", ['lines' => [['customerItemId' => $part, 'customerPoNo' => 'PO-1', 'customerPoLine' => '10',
        'schedules' => [['requirementDate' => rtDayFrom($f['today'], 3), 'qty' => '10']]]]], ['If-Match' => '"'.$so['version'].'"'])->assertOk()->json('data');
    $so = spa($this)->json('POST', "/api/v1/demand/sales-orders/{$so['id']}/actions/confirm", [], ['If-Match' => '"'.$so['version'].'"'])->assertOk()->json('data');
    dlAllocate($this, ['schedule' => $so['lines'][0]['schedules'][0]['id']], [['stockLineId' => $stock, 'qty' => '10']], 'rf-alloc-001')->assertCreated();

    // all 60 are still in the rack; 10 of them are promised
    rtSwitch($this, $t, 'QCS');
    rfApprove($this, $request)->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
    spa($this)->postJson("/api/v1/inventory/reversals/{$request}/reject", ['reason' => 'Promised meanwhile'])->assertNoContent();
    signIn($this, $f['qci'], $t);
    rfReverse($this, $posted['fgReceiptId'], 'rf-reverse-21')->assertStatus(409)->assertJsonPath('code', 'REVERSAL_BLOCKED_BY_DOWNSTREAM');
    expect(prStock($t, $f['item']['id'])['FG-01 / UNRESTRICTED'])->toBe('60')
        ->and(rfDocs($t, 'QC_DISPOSITION', 'FG_RECEIPT'))->toBe(['QC_DISPOSITION POSTED', 'FG_RECEIPT POSTED']);
})->group('integration', 'quality');

it('lets the Supervisor in single-operator mode undo their own release; each decision is listed once, with a link that opens (D-167)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = rfFixture($this, $t);
    rtSwitch($this, $t, 'SUP');
    spa($this)->putJson('/api/v1/core/single-operator-mode', ['enabled' => true, 'reason' => 'Owner runs the system alone'])->assertOk();
    $posted = qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '60']])->assertCreated()->json('data');
    $first = rfReverse($this, $posted['documentId'])->assertCreated()->json('data.documentId');
    spa($this)->postJson("/api/v1/inventory/reversals/{$first}/reject", ['reason' => 'Changed my mind'])->assertNoContent();
    $second = rfReverse($this, $posted['documentId'], 'rf-reverse-31')->assertCreated()->json('data.documentId');
    rfApprove($this, $second)->assertCreated();
    expect(prStock($t, $f['item']['id'])['QC-01 / PENDING_QC'])->toBe('90');
    $query = new SelfApprovalsQuery;
    $links = array_column(spa($this)->getJson('/api/v1/query/'.$query->resource())->assertOk()->json('data'), 'link');
    $expected = ["/inventory/reversals?request={$first}", "/inventory/reversals?request={$second}"];
    expect(array_values(array_filter($links, static fn (?string $l) => str_contains((string) $l, 'reversals'))))->toEqualCanonicalizing($expected);
})->group('integration', 'quality');

it('receives a released part without lots too, and undoes it', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = prFixture($this, $t);
    AccessFixtures::run($t, function (EoraPostgresConnection $db) use ($t, $f) {
        $db->update('update items set inspection_required = true, lot_controlled = false where id = ?', [$f['item']['id']]);
        $db->update('update plants set qc_ok_to_fg = true where id = ?', [$f['plant']]);
        $db->insert("insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type) values (?, ?, (select id from warehouses where plant_id = ? and code = 'RM'), 'FG-01', 'FG rack', 'FG_WAREHOUSE')", [$t['tenant'], $f['plant'], $f['plant']]);
    });
    $run = prOpen($this, $f)->assertCreated()->json('data');
    prPost($this, $f, $run['id'])->assertCreated();
    rtSwitch($this, $t, 'QCI');
    $pending = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("select id from stock_balances where item_id = ? and stock_status = 'PENDING_QC'", [$f['item']['id']])->id);
    $posted = qcDispose($this, $pending, [['outcome' => 'RELEASE', 'qty' => '40']])->assertCreated()->json('data');
    expect(prStock($t, $f['item']['id'])['FG-01 / UNRESTRICTED'])->toBe('40');
    $request = rfReverse($this, $posted['fgReceiptId'])->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'QCS');
    rfApprove($this, $request)->assertCreated();
    expect(prStock($t, $f['item']['id']))->not->toHaveKey('FG-01 / UNRESTRICTED')->and(prStock($t, $f['item']['id'])['QC-01 / PENDING_QC'])->toBe('90');
})->group('integration', 'quality');
