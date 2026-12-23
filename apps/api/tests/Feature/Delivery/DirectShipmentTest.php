<?php

declare(strict_types=1);

use App\Modules\Delivery\Http\DeliveryController;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Security\SecurityHasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Process\Process;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A21 PR-4 (D-171, doc 57 §5, R-9): the kanban due leaves in one act. Allocation, PICK and SHIPMENT are posted together or
 * not at all, by delivery or the FG warehouse, never above what a line asks and never another customer's goods.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

/** @param  list<array{string, array<string, string>}>  $lines  [schedule line, stock line => qty] */
function dsShip(object $test, array $f, array $lines, string $key = 'direct-key-0001', array $body = [])
{
    return spa($test)->postJson('/api/v1/delivery/direct-shipments', $body + ['plantId' => $f['plant'], 'customerId' => $f['customer'], 'lines' => dsLines($lines)], ['Idempotency-Key' => $key]);
}

function dsLines(array $lines): array
{
    return array_map(fn (array $l) => ['scheduleLineId' => $l[0], 'stock' => array_map(fn (string $id, string $q) => ['stockLineId' => $id, 'qty' => $q], array_keys($l[1]), array_values($l[1]))], $lines);
}

function dsDue(object $test, array $f, int $days = 3, ?string $customer = null)
{
    $date = date('Y-m-d', strtotime("{$f['today']} +{$days} days"));

    return spa($test)->getJson("/api/v1/delivery/due?plantId={$f['plant']}&date={$date}".($customer === null ? '' : "&customerId={$customer}"))->assertOk()->json('data');
}

function dsFacts(array $t, array $f): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => [
        'documents' => array_map(fn ($r) => "{$r->doc_type} {$r->status}", $db->select("select doc_type, status from inventory_documents where doc_type in ('PICK', 'SHIPMENT') order by created_at, doc_type")),
        'allocations' => array_map(fn ($r) => "{$r->status} {$r->qty}", $db->select('select status, trim_scale(qty)::text as qty from stock_allocations order by created_at, id')),
        'line' => (string) $db->selectOne('select status from delivery_schedule_lines where id = ?', [$f['schedule']])->status,
    ]);
}

/** What the FG racks hold. */
function dsRacks(array $t, array $f): array
{
    return array_filter(fgStock($t, $f['item']['id']), fn (string $place) => str_starts_with($place, 'FG-'), ARRAY_FILTER_USE_KEY);
}

/** A second firm line of the same part, on another PO. */
function dsSecondLine(object $test, array $f, string $qty, int $days = 1): string
{
    $day = date('Y-m-d', strtotime("{$f['today']} +{$days} days"));
    spa($test)->postJson('/api/v1/demand/kanban', ['plantId' => $f['plant'], 'rows' => [['customerItemId' => $f['part'], 'customerPoNo' => 'PO-2', 'cells' => [['date' => $day, 'was' => '0', 'qty' => $qty]]]]])->assertOk();

    return (string) AccessFixtures::run($test->t, fn (EoraPostgresConnection $db) => $db->selectOne("select s.id from delivery_schedule_lines s join sales_order_lines l on l.id = s.so_line_id where l.customer_po_no = 'PO-2'")->id);
}

it('ships a due kanban in one act by the FG warehouse: allocated, picked and shipped, once per key', function () {
    $f = dlFixture($this, $this->t);
    [$a, $b] = array_map(fn ($lot) => ($f['line'])($lot, 'UNRESTRICTED'), $f['lots']);
    signIn($this, $f['fgw'], $this->t);
    expect(dsDue($this, $f, 2)['customers'])->toBe([]);
    $due = dsDue($this, $f, 3, $f['customer']);
    expect($due['customers'])->toHaveCount(1)->and($due['customers'][0])->toMatchArray(['code' => 'OEM-A', 'lines' => 1, 'lateLines' => 0])
        ->and($due['lines'][0])->toMatchArray(['scheduleLineId' => $f['schedule'], 'customerPoNo' => 'PO-1', 'customerPartNo' => 'A-100', 'outstandingQty' => '100', 'held' => []])
        ->and(array_column($due['stock'], 'freeQty', 'stockLineId'))->toBe([$a => '90', $b => '90']);

    $lines = [[$f['schedule'], [$a => '90', $b => '10']]];
    $first = dsShip($this, $f, $lines, body: ['vehicleNo' => 'B 1234 XY', 'driverName' => 'Budi'])->assertCreated()->assertJsonPath('data.replayed', false)->json('data');
    dsShip($this, $f, $lines, body: ['vehicleNo' => 'B 1234 XY', 'driverName' => 'Budi'])->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.docNo', $first['docNo']);
    dsShip($this, $f, [[$f['schedule'], [$a => '1']]])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    expect($first['docNo'])->toStartWith('SHP-P1-')->and($first['pickNo'])->toStartWith('PCK-P1-')
        ->and(dsFacts($this->t, $f))->toBe(['documents' => ['PICK POSTED', 'SHIPMENT POSTED'], 'allocations' => ['CONSUMED 90', 'CONSUMED 10'], 'line' => 'FULFILLED'])
        ->and(dsRacks($this->t, $f))->toBe(['FG-02 / UNRESTRICTED' => '80'])
        ->and(dsDue($this, $f, 3)['customers'])->toBe([]);
    spa($this)->getJson('/api/v1/query/delivery.shipments')->assertOk()->assertJsonPath('data.0.vehicleNo', 'B 1234 XY')->assertJsonPath('data.0.driverName', 'Budi');
})->group('integration', 'delivery');

it('takes staged goods and the line\'s own allocation first; the rest of an allocation stays, and goods held elsewhere are named', function () {
    $f = dlFixture($this, $this->t);
    [$a, $b] = array_map(fn ($lot) => ($f['line'])($lot, 'UNRESTRICTED'), $f['lots']);
    $alloc = dlAllocate($this, $f, [['stockLineId' => $a, 'qty' => '60'], ['stockLineId' => $b, 'qty' => '20']])->assertCreated()->json('data.allocationIds');
    signIn($this, $f['fgw'], $this->t);
    spa($this)->postJson('/api/v1/delivery/picks', ['plantId' => $f['plant'], 'lines' => [['allocationId' => $alloc[1], 'qty' => '20']]], ['Idempotency-Key' => 'ds-pick-0001'])->assertCreated();
    $staged = ($f['line'])($f['lots'][1], 'UNRESTRICTED', $f['staging']);
    $due = dsDue($this, $f, 3, $f['customer']);
    expect(array_map(fn ($h) => [$h['stockLineId'], $h['staged'], $h['qty']], $due['lines'][0]['held']))->toBe([[$staged, true, '20'], [$a, false, '60']])
        ->and(array_column($due['stock'], 'freeQty', 'stockLineId'))->toBe([$a => '30', $b => '70']);

    // 80 are held for it, so only 20 may come from elsewhere
    dsShip($this, $f, [[$f['schedule'], [$b => '70']]])->assertStatus(422)->assertJsonValidationErrors(['lines.0.scheduleLineId' => '80 PCS is allocated or staged for it in other lots.']);
    // 20 staged and 40 of the 60 allocated: the other 20 stay allocated to the line
    dsShip($this, $f, [[$f['schedule'], [$staged => '20', $a => '40']]])->assertCreated();
    expect(dsFacts($this->t, $f))->toMatchArray(['documents' => ['PICK POSTED', 'PICK POSTED', 'SHIPMENT POSTED'], 'line' => 'PARTIALLY_FULFILLED'])
        ->and(collect(dsFacts($this->t, $f)['allocations'])->sort()->values()->all())->toBe(['ACTIVE 20', 'CONSUMED 20', 'CONSUMED 60']);
    // the rest: its own 20 and 20 free pieces of the same rack
    dsShip($this, $f, [[$f['schedule'], [$a => '40']]], 'direct-key-0002')->assertCreated();
    expect(dsFacts($this->t, $f)['line'])->toBe('FULFILLED')->and(dsRacks($this->t, $f))->toBe(['FG-01 / UNRESTRICTED' => '10', 'FG-02 / UNRESTRICTED' => '70']);
})->group('integration', 'delivery');

it('ships goods that are already staged without a pick', function () {
    $f = shFixture($this, $this->t);
    dsShip($this, $f, [[$f['schedule'], [$f['stgA'] => '90', $f['stgB'] => '10']], [$f['line2'], [$f['stgB'] => '30']]])->assertCreated()->assertJsonPath('data.pickNo', null);
    expect(dsFacts($this->t, $f))->toMatchArray(['documents' => ['PICK POSTED', 'SHIPMENT POSTED'], 'line' => 'FULFILLED']);
})->group('integration', 'delivery');

it('refuses more than the line asks or the lot holds, and then writes nothing', function () {
    $f = dlFixture($this, $this->t);
    $second = dsSecondLine($this, $f, '90');
    [$a, $b] = array_map(fn ($lot) => ($f['line'])($lot, 'UNRESTRICTED'), $f['lots']);
    expect(array_column(dsDue($this, $f, 3, $f['customer'])['lines'], 'scheduleLineId'))->toBe([$second, $f['schedule']]);

    dsShip($this, $f, [[$second, [$a => '90', $b => '1']]])->assertStatus(422)->assertJsonValidationErrors(['lines.0.scheduleLineId' => 'It needs only 90 PCS more.']);
    dsShip($this, $f, [[$f['schedule'], [$a => '91']]])->assertStatus(422)->assertJsonValidationErrors(['lines.0.stock.0.qty' => 'Only 90 PCS is available for it there.']);
    // the second line finds what the first one leaves
    dsShip($this, $f, [[$second, [$a => '80']], [$f['schedule'], [$a => '20']]])->assertStatus(422)->assertJsonValidationErrors(['lines.1.stock.0.qty' => 'Only 10 PCS is available for it there.']);
    dsShip($this, $f, [[$second, [$a => '1.5']]])->assertStatus(422)->assertJsonValidationErrors(['lines.0.stock.0.qty']);
    dsShip($this, $f, [[$second, [$a => '0']]])->assertStatus(422)->assertJsonValidationErrors(['lines.0.stock.0.qty']);
    dsShip($this, $f, [[$second, [(string) $f['schedule'] => '1']]])->assertStatus(422)->assertJsonValidationErrors(['lines.0.stock.0.stockLineId']);
    expect(dsFacts($this->t, $f))->toBe(['documents' => [], 'allocations' => [], 'line' => 'FIRM']);
    dsShip($this, $f, [[$second, [$a => '80']], [$f['schedule'], [$a => '10', $b => '90']]])->assertCreated();
    expect(dsRacks($this->t, $f))->toBe([])->and(dsDue($this, $f, 3, $f['customer'])['lines'])->toHaveCount(1);
})->group('integration', 'delivery');

it('never ships another customer\'s line or lot, nor from outside the plant, nor without the posting permission', function () {
    $f = dlFixture($this, $this->t);
    [$a, $b] = array_map(fn ($lot) => ($f['line'])($lot, 'UNRESTRICTED'), $f['lots']);
    $other = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-B', 'Customer B') returning id", [$this->t['tenant']])->id);
    $lines = [[$f['schedule'], [$a => '10']]];
    dsShip($this, ['customer' => $other] + $f, $lines)->assertStatus(422)->assertJsonValidationErrors(['lines.0.scheduleLineId']);
    dsShip($this, ['plant' => $this->t['plants'][1]] + $f, $lines)->assertStatus(422)->assertJsonValidationErrors(['lines.0.scheduleLineId']);
    signIn($this, $f['ppc'], $this->t);
    dsShip($this, $f, $lines)->assertForbidden();
    dsDue($this, $f, 3, $f['customer']);
    RateLimiter::clear(md5('invitation-accept'.'invite:ip:'.app(SecurityHasher::class)->hash('127.0.0.1')));
    orgUser($this, $this->t, 'OPR');
    spa($this)->getJson("/api/v1/delivery/due?plantId={$f['plant']}&date={$f['today']}")->assertForbidden();
    orgUser($this, $this->t, 'FGW', ['PLANT', $this->t['plants'][1]]);
    dsShip($this, $f, $lines)->assertForbidden();
    spa($this)->getJson("/api/v1/delivery/due?plantId={$f['plant']}&date={$f['today']}")->assertForbidden();
    expect(dsFacts($this->t, $f)['documents'])->toBe([]);
})->group('integration', 'delivery', 'security');

it('offers and ships a customer-owned lot to its owner only (D-135, doc 57 §10.8)', function () {
    $f = dlFixture($this, $this->t);
    $x = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-X', 'Customer X') returning id", [$this->t['tenant']])->id);
    $mine = dlOwnedStock($this, $this->t, $f, 'FG-MINE', $f['customer']);
    $other = dlOwnedStock($this, $this->t, $f, 'FG-OTHER', $x);
    signIn($this, $f['fgw'], $this->t);
    expect(array_column(dsDue($this, $f, 3, $f['customer'])['stock'], 'stockLineId'))->toContain($mine)->not->toContain($other);
    dsShip($this, $f, [[$f['schedule'], [$other => '1']]])->assertStatus(422)->assertJsonValidationErrors(['lines.0.stock.0.stockLineId']);
    dsShip($this, $f, [[$f['schedule'], [$mine => '5']]])->assertCreated();
})->group('integration', 'delivery', 'security');

it('lets the FG warehouse allocate only what it ships at once (R-9, migration 008400)', function () {
    $f = dlFixture($this, $this->t);
    $a = ($f['line'])($f['lots'][0], 'UNRESTRICTED');
    signIn($this, $f['fgw'], $this->t);
    dlAllocate($this, $f, [['stockLineId' => $a, 'qty' => '10']])->assertForbidden();
    expect(fn () => rcRun(['actor' => $f['fgw']['id']] + $this->t, fn (EoraPostgresConnection $db) => $db->insert(
        "insert into stock_allocations (tenant_id, balance_id, demand_type, demand_id, qty) values (?, ?, 'SCHEDULE_LINE', ?, 10)", [$this->t['tenant'], $a, $f['schedule']])))
        ->toThrow(PDOException::class, 'allocates only what it ships at once');
    // nor by the rest of an allocation it made and picked in the same transaction
    $why = null;
    try {
        rcRun(['actor' => $f['fgw']['id']] + $this->t, function (EoraPostgresConnection $db) use ($f, $a) {
            $own = $db->selectOne("insert into stock_allocations (tenant_id, balance_id, demand_type, demand_id, qty) values (?, ?, 'SCHEDULE_LINE', ?, 10) returning id", [$this->t['tenant'], $a, $f['schedule']])->id;
            $request = Request::create('/api/v1/delivery/picks', 'POST', ['plantId' => $f['plant'], 'lines' => [['allocationId' => $own, 'qty' => '1']]]);
            $request->headers->set('Idempotency-Key', 'own-pick-0001');
            app(DeliveryController::class)->pick($request);
        });
    } catch (DomainProblem $e) {
        $why = $e->detail;
    }
    expect($why)->toContain('allocates only what it ships at once');
    $ppc = $f['ppc'];
    expect(fn () => rcRun(['actor' => $ppc['id']] + $this->t, fn (EoraPostgresConnection $db) => $db->insert(
        "insert into stock_allocations (tenant_id, balance_id, demand_type, demand_id, qty) values (?, ?, 'SCHEDULE_LINE', ?, 10)", [$this->t['tenant'], $a, $f['schedule']])))
        ->toThrow(PDOException::class, 'FG is allocated by delivery');
})->group('integration', 'delivery', 'security');

it('ships only what is there when two people ship the same lot at once (doc 57 §10.7, two processes)', function (bool $sameLine) {
    $f = dlFixture($this, $this->t);
    $second = dsSecondLine($this, $f, '90');
    [$a, $b] = array_map(fn ($lot) => ($f['line'])($lot, 'UNRESTRICTED'), $f['lots']);
    spa($this); // the cookie before the clock starts
    $body = ['plantId' => $f['plant'], 'customerId' => $f['customer'], 'lines' => dsLines([[$f['schedule'], [$a => '60']]])];
    $other = new Process([PHP_BINARY, base_path('tests/Support/ship_and_hold.php'), $this->t['tenant'], $f['fgw']['id'], json_encode($body), '1.5', 'direct'], base_path(), array_filter($_ENV + getenv(), is_scalar(...)));
    $other->start();
    $other->waitUntil(fn ($type, $out) => str_contains($out, 'posted'));
    expect($other->isRunning())->toBeTrue($other->getErrorOutput().$other->getOutput());

    $mine = dsShip($this, $f, [[$sameLine ? $f['schedule'] : $second, [$a => '60']]]);
    $other->wait();
    expect($other->getOutput())->toContain('committed');
    $mine->assertStatus(422)->assertJsonValidationErrors(['lines.0.stock.0.qty' => 'Only 30 PCS']);
    expect(dsRacks($this->t, $f))->toBe(['FG-01 / UNRESTRICTED' => '30', 'FG-02 / UNRESTRICTED' => '90']);
    dsShip($this, $f, [[$sameLine ? $f['schedule'] : $second, [$a => '30', $b => '10']]], 'direct-key-0002')->assertCreated();
})->with(['the same schedule line' => true, 'another line of the part' => false])->group('integration', 'delivery');
