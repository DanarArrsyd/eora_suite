<?php

declare(strict_types=1);

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * D-165 (doc 54 W-4, W-7): repaired goods keep their origin through a transfer and a lot split, and who repaired the lot
 * does not release a lot split off it — also when the API is passed by.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

it('keeps the origin of repaired goods through a transfer and a split; the repairer releases neither', function () {
    $f = qcFixture($this, $this->t);
    $qc2 = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type)
         select tenant_id, plant_id, warehouse_id, 'QC-02', 'Second QC area', 'QC_AREA' from locations where id = ? returning id", [$f['qc']])->id);
    $lot = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne('select lot_id from stock_balances where id = ?', [$f['pending']])->lot_id);
    $rpr = rtSwitch($this, $this->t, 'RPR');
    $order = spa($this)->postJson('/api/v1/production/rework-orders', ['stockLineId' => ($f['line'])('NG_AREA', 'REWORK'), 'qty' => '5'], ['Idempotency-Key' => 'so-order-0001'])
        ->assertCreated()->json('data.id');
    spa($this)->postJson("/api/v1/production/rework-orders/{$order}/postings", ['goodQty' => '5'], ['Idempotency-Key' => 'so-post-0001'])->assertCreated();

    $pools = fn (string $location, string $ofLot) => (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select trim_scale(repaired)::text as r from eora_stock_pools(?, ?, ?, 'PENDING_QC')", [$location, $f['item']['id'], $ofLot]))->r;
    expect($pools($f['qc'], $lot))->toBe('5');

    rtSwitch($this, $this->t, 'INV');
    $move = fn (string $qty, string $key) => spa($this)->postJson('/api/v1/inventory/transfers', ['plantId' => $f['plant'], 'fromLocationId' => $f['qc'], 'toLocationId' => $qc2,
        'itemId' => $f['item']['id'], 'lotId' => $lot, 'stockStatus' => 'PENDING_QC', 'qty' => $qty], ['Idempotency-Key' => $key]);
    $move('6', 'so-move-0001')->assertStatus(422)->assertJsonValidationErrors(['qty']);
    $move('5', 'so-move-0002')->assertCreated();
    expect([$pools($f['qc'], $lot), $pools($qc2, $lot)])->toBe(['0', '5']);
    rtSwitch($this, $this->t, 'PRL');
    spa($this)->postJson('/api/v1/inventory/lot-splits', ['plantId' => $f['plant'], 'locationId' => $qc2, 'itemId' => $f['item']['id'], 'lotId' => $lot, 'stockStatus' => 'PENDING_QC',
        'children' => [['qty' => '2'], ['qty' => '3']]], ['Idempotency-Key' => 'so-split-0001'])->assertCreated();
    $child = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        'select lot_id from stock_balances where location_id = ? and qty = 2', [$qc2]))->lot_id;
    expect($pools($qc2, $child))->toBe('2');

    // the repairer, also an inspector, straight at the ledger: the database refuses at commit
    AccessFixtures::grant($this->t, $rpr['id'], 'QCI');
    $release = fn (string $user) => asApp($this->t, $user, function (EoraPostgresConnection $db) use ($f, $qc2, $child) {
        $post = app(InventoryPostingService::class)->post($db, new PostingCommand('QC_DISPOSITION', $f['plant'], 'so-release-0001', [
            new PostingLeg('QC_RELEASE', $qc2, $f['item']['id'], $child, 'PENDING_QC', '-2'),
            new PostingLeg('QC_RELEASE', $qc2, $f['item']['id'], $child, 'QC_RELEASED', '2'),
        ]), fn (string $doc) => $db->insert('insert into repaired_stock_documents (tenant_id, document_id) values ((select c.tenant from ctx_api.context() c), ?)', [$doc]));
        $db->statement('set constraints all immediate');

        return $post;
    });
    expect(fn () => $release((string) $rpr['id']))->toThrow(DomainProblem::class);
    expect($release((string) $f['qci']['id'])->documentId)->toBeString();
})->group('integration', 'inventory', 'quality');
