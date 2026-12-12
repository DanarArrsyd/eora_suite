<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A10 PR-4 (doc 45 §3.5, D-152 R-6): defective raw material goes back to who it came from — asked by the materials PIC,
 * decided by inventory control; a customer's lot only to that customer, a company lot to the supplier of its receipt.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
    $f = rcFixture($this->t);
    $this->f = $f + rcRun($this->t, fn (EoraPostgresConnection $db) => [
        'dpm' => (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'DPM', 'Material owner') returning id", [$this->t['tenant']])->id,
        'supplier2' => (string) $db->selectOne("insert into suppliers (tenant_id, code, name) values (?, 'SUP-2', 'Other supplier') returning id", [$this->t['tenant']])->id,
    ]);
});

/** The stock line id of a lot (or of an item without lots). */
function rsLine(array $t, string $item, ?string $lot, string $status = 'BLOCKED'): string
{
    return rcRun($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne(
        'select id from stock_balances where item_id = ? and lot_id is not distinct from ?::uuid and stock_status = ? and qty > 0', [$item, $lot, $status])->id);
}

function rsAsk(object $test, string $line, array $body = [], string $key = 'rts-key-0001')
{
    return spa($test)->postJson('/api/v1/inventory/returns-to-sender', $body + ['stockLineId' => $line, 'qty' => '4', 'reasonCode' => 'DENT'], ['Idempotency-Key' => $key]);
}

function rsApprove(object $test, string $id, string $key = 'rts-approve-0001')
{
    return spa($test)->postJson("/api/v1/inventory/returns-to-sender/{$id}/approve", [], ['Idempotency-Key' => $key]);
}

it('acceptance 6 and 7: part of a customer lot goes back to its owner only, decided by a second person', function () {
    $f = $this->f;
    $mat = orgUser($this, $this->t, 'MAT');
    $lot = rcReceive($this, $f, ['ownerCustomerId' => $f['dpm']])->assertCreated()->json('data');
    $line = rsLine($this->t, $f['coil'], $lot['lotId']);
    spa($this)->getJson("/api/v1/inventory/returns-to-sender/origin?stockLineId={$line}")->assertOk()
        ->assertJsonPath('data.to.kind', 'customer')->assertJsonPath('data.to.code', 'DPM')->assertJsonPath('data.receiptDocNo', $lot['docNo']);
    // delivered by SUP-1, owned by DPM: never to a supplier
    rsAsk($this, $line, ['supplierId' => $f['supplier']])->assertStatus(422)->assertJsonValidationErrors(['supplierId']);
    rsAsk($this, $line, ['qty' => '11'])->assertStatus(422)->assertJsonValidationErrors(['qty']);
    rsAsk($this, $line, ['reasonCode' => 'OTHER'])->assertStatus(422)->assertJsonValidationErrors(['note']);
    $id = rsAsk($this, $line)->assertCreated()->assertJsonPath('data.status', 'SUBMITTED')->json('data.documentId');
    rsAsk($this, $line)->assertOk()->assertJsonPath('data.documentId', $id)->assertJsonPath('data.replayed', true);
    rsAsk($this, $line, ['qty' => '2'])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    expect(trStock($this, $lot['lotId']))->toBe(['RM-01 BLOCKED' => '10']);

    rsApprove($this, $id)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    // also not while holding the approver's role
    AccessFixtures::grant($this->t, $mat['id'], 'INV', ['PLANT', $f['plant']]);
    rsApprove($this, $id)->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');
    spa($this)->postJson("/api/v1/inventory/returns-to-sender/{$id}/reject", ['reason' => 'Not mine'])->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');

    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $year = substr($f['today'], 0, 4);
    rsApprove($this, $id)->assertCreated()->assertJsonPath('data.docNo', "RTS-P1-{$year}-0001");
    rsApprove($this, $id)->assertOk()->assertJsonPath('data.replayed', true);
    expect(trStock($this, $lot['lotId']))->toBe(['RM-01 BLOCKED' => '6']);
    spa($this)->getJson('/api/v1/query/materials.returns_to_sender?filter[status]=POSTED')->assertOk()->assertJsonPath('data.0.code', "RTS-P1-{$year}-0001")
        ->assertJsonPath('data.0.senderKind', 'customer')->assertJsonPath('data.0.senderCode', 'DPM')->assertJsonPath('data.0.receiptCode', $lot['docNo'])
        ->assertJsonPath('data.0.qty', '4')->assertJsonPath('data.0.reasonCode', 'DENT')->assertJsonPath('data.0.lotNo', $lot['lotNo']);
    $legs = rcRun($this->t, fn (EoraPostgresConnection $db) => array_map(static fn ($m) => [$m->movement_code, $m->location_type, $m->q, $m->ownership], $db->select(
        'select m.movement_code, l.location_type, trim_scale(m.qty_signed)::text as q, m.ownership from inventory_movements m join locations l on l.id = m.location_id where m.document_id = ? order by m.leg_no', [$id])));
    expect($legs)->toBe([['RETURN_TO_SENDER', 'RM_WAREHOUSE', '-4', 'CUSTOMER'], ['RETURN_TO_SENDER', 'V_SUPPLIER', '4', 'CUSTOMER']]);

    // the replacement is a new receipt with its own lot
    rtSwitch($this, $this->t, 'MAT');
    $new = rcReceive($this, $f, ['ownerCustomerId' => $f['dpm'], 'qty' => '4'], 'receipt-key-0002')->assertCreated()->json('data.lotId');
    expect($new)->not->toBe($lot['lotId'])->and(trStock($this, $lot['lotId']))->toBe(['RM-01 BLOCKED' => '6']);
})->group('integration', 'inventory');

it('a company lot goes back to the supplier of its receipt, a split lot too; stock without a receipt names its supplier', function () {
    $f = $this->f;
    $mat = orgUser($this, $this->t, 'MAT');
    $lot = rcReceive($this, $f)->assertCreated()->json('data.lotId');
    AccessFixtures::grant($this->t, $mat['id'], 'PRL');
    lsSplit($this, $f + ['lotId' => $lot])->assertCreated();
    $child = rcRun($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne('select id from lots where parent_lot_id = ? order by lot_no limit 1', [$lot])->id);
    $line = rsLine($this->t, $f['coil'], $child);
    spa($this)->getJson("/api/v1/inventory/returns-to-sender/origin?stockLineId={$line}")->assertOk()->assertJsonPath('data.to.kind', 'supplier')->assertJsonPath('data.to.code', 'SUP-1');
    rsAsk($this, $line, ['qty' => '1', 'supplierId' => $f['supplier2']])->assertStatus(422)->assertJsonValidationErrors(['supplierId']);
    $first = rsAsk($this, $line, ['qty' => '1'])->assertCreated()->json('data.documentId');

    // an item without lots: EORA cannot tell who sent it
    rcReceive($this, $f, ['itemId' => $f['oil'], 'supplierLotNo' => null], 'receipt-key-0002')->assertCreated();
    $oil = rsLine($this->t, $f['oil'], null, 'UNRESTRICTED');
    spa($this)->getJson("/api/v1/inventory/returns-to-sender/origin?stockLineId={$oil}")->assertOk()->assertJsonPath('data.to', null);
    rsAsk($this, $oil, [], 'rts-key-0002')->assertStatus(422)->assertJsonValidationErrors(['supplierId']);
    $second = rsAsk($this, $oil, ['supplierId' => $f['supplier2']], 'rts-key-0002')->assertCreated()->json('data.documentId');

    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    rsApprove($this, $first)->assertCreated();
    spa($this)->postJson("/api/v1/inventory/returns-to-sender/{$second}/reject", ['reason' => 'Supplier takes none back'])->assertNoContent();
    expect(rvStatus($this->t, $first))->toBe('POSTED')->and(rvStatus($this->t, $second))->toBe('REJECTED')
        ->and(rcRun($this->t, fn (EoraPostgresConnection $db) => $db->selectOne('select trim_scale(qty)::text as q from stock_balances where id = ?', [$oil])->q))->toBe('10');
})->group('integration', 'inventory');

it('the stock is checked again at approval; a posted return is reversed by a second person and the material is back', function () {
    $f = $this->f;
    orgUser($this, $this->t, 'MAT');
    $lot = rcReceive($this, $f)->assertCreated()->json('data.lotId');
    $line = rsLine($this->t, $f['coil'], $lot);
    $a = rsAsk($this, $line, ['qty' => '7'])->assertCreated()->json('data.documentId');
    $b = rsAsk($this, $line, ['qty' => '7'], 'rts-key-0002')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    rsApprove($this, $a)->assertCreated();
    rsApprove($this, $b, 'rts-approve-0002')->assertStatus(409)->assertJsonPath('code', 'INSUFFICIENT_STOCK');
    expect(trStock($this, $lot))->toBe(['RM-01 BLOCKED' => '3']);
    $undo = rvRequest($this, $a, reason: 'Supplier refused the goods')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, $undo)->assertCreated();
    expect(rvStatus($this->t, $a))->toBe('REVERSED')->and(trStock($this, $lot))->toBe(['RM-01 BLOCKED' => '10']);
})->group('integration', 'inventory');

it('stock found after its receipt was reversed has no receipt any more: the request names the supplier', function () {
    $f = $this->f;
    $mat = orgUser($this, $this->t, 'MAT');
    AccessFixtures::grant($this->t, $mat['id'], 'INV');
    $receipt = rcReceive($this, $f)->assertCreated()->json('data');
    $undo = rvRequest($this, $receipt['documentId'])->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, $undo)->assertCreated();
    signIn($this, $mat, $this->t);
    $found = adRequest($this, $f + ['lotId' => $receipt['lotId']], ['direction' => 'PLUS', 'reasonCode' => 'FOUND'])->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    adApprove($this, $found)->assertCreated();
    signIn($this, $mat, $this->t);
    $line = rsLine($this->t, $f['coil'], $receipt['lotId']);
    spa($this)->getJson("/api/v1/inventory/returns-to-sender/origin?stockLineId={$line}")->assertOk()->assertJsonPath('data.to', null);
    $id = rsAsk($this, $line, ['qty' => '2', 'supplierId' => $f['supplier2']])->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    rsApprove($this, $id)->assertCreated();
})->group('integration', 'inventory');

it('tells the approvers, and keeps other tenants, roles and places out', function () {
    $f = $this->f;
    $inv = orgUser($this, $this->t, 'INV');
    $mat = rtSwitch($this, $this->t, 'MAT');
    $lot = rcReceive($this, $f)->assertCreated()->json('data.lotId');
    $line = rsLine($this->t, $f['coil'], $lot);
    $id = rsAsk($this, $line)->assertCreated()->json('data.documentId');
    $told = app(TenantTransaction::class)->run(TenantContext::forTenant($this->t['tenant'], $inv['id']),
        fn (EoraPostgresConnection $db) => $db->select("select deep_link from inbox_notifications where subject_id = ? and kind = 'approval.requested'", [$id]), 'pgsql_provisioner');
    spa($this)->getJson("/api/v1/approvals/return_to_sender/{$id}")->assertOk()->assertJsonPath('data.waiting', true);
    expect($told)->toHaveCount(1)->and($told[0]->deep_link)->toBe("/materials/return-to-sender?request={$id}");

    // the database holds who it goes to and who decides, whatever the application does
    $as = fn (array $u, Closure $work) => app(TenantTransaction::class)->run(TenantContext::forTenant($this->t['tenant'], $u['id']), $work);
    expect(fn () => $as($mat, fn (EoraPostgresConnection $db) => $db->update('update inventory_documents set source_id = ? where id = ?', [$f['supplier2'], $id])))
        ->toThrow(QueryException::class, 'keeps who it goes to');
    $insert = "insert into inventory_documents (tenant_id, plant_id, doc_type, status, effective_date, requested_by, submitted_at, reason_code, source_type, source_id, request, idempotency_key)
                 values (?, ?, 'RETURN_TO_SENDER', 'SUBMITTED', current_date, ?, now(), 'RUST', ?, ?, '{}'::jsonb, ?)";
    expect(fn () => $as($mat, fn (EoraPostgresConnection $db) => $db->insert($insert, [$this->t['tenant'], $f['plant'], $mat['id'], 'customer', $f['supplier'], 'rts-direct-0001'])))
        ->toThrow(QueryException::class, 'names the supplier or customer');
    $ppc = rtSwitch($this, $this->t, 'PPC');
    rsAsk($this, $line, [], 'rts-key-0009')->assertForbidden();
    spa($this)->getJson("/api/v1/inventory/returns-to-sender/origin?stockLineId={$line}")->assertForbidden();
    spa($this)->getJson('/api/v1/query/materials.returns_to_sender')->assertOk()->assertJsonPath('meta.total', 1);
    expect(fn () => $as($ppc, fn (EoraPostgresConnection $db) => $db->insert($insert, [$this->t['tenant'], $f['plant'], $ppc['id'], 'supplier', $f['supplier'], 'rts-direct-0002'])))
        ->toThrow(QueryException::class, 'asked by the materials PIC');
    rtSwitch($this, $this->t, 'OPR');
    spa($this)->getJson('/api/v1/query/materials.returns_to_sender')->assertForbidden();

    $other = TenantFixtures::provision(1);
    AccessFixtures::roles($other);
    orgUser($this, $other, 'INV');
    spa($this)->getJson('/api/v1/query/materials.returns_to_sender')->assertOk()->assertJsonPath('meta.total', 0);
    rsApprove($this, $id)->assertNotFound();
})->group('integration', 'inventory');
