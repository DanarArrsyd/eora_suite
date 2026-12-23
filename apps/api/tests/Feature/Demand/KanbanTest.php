<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Symfony\Component\Process\Process;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A21 PR-3 (D-171, doc 57 §4): the kanban table writes Delivery Schedule Lines of confirmed Sales Orders. A cell is a
 * target quantity, never an addition, so a repeated save gives the same demand (D-034).
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

function kbDay(array $f, int $days): string
{
    return date('Y-m-d', strtotime("{$f['today']} {$days} days"));
}

/** @param  array<string, array{string, string}>  $cells  day => [was, qty] */
function kbSave(object $test, array $f, array $row, array $cells, ?string $reason = null)
{
    return kbSaveRows($test, $f, [[$row, $cells]], $reason);
}

function kbSaveRows(object $test, array $f, array $rows, ?string $reason = null)
{
    return spa($test)->postJson('/api/v1/demand/kanban', ['plantId' => $f['plant'], 'reason' => $reason, 'rows' => array_map(fn (array $r) => $r[0] + [
        'cells' => array_map(fn (string $d, array $c) => ['date' => $d, 'was' => $c[0], 'qty' => $c[1]], array_keys($r[1]), array_values($r[1])),
    ], $rows)]);
}

/** Every day of the rows from this month and the next, by PO number: day => "qty/delivered". */
function kbTable(object $test, array $f): array
{
    $out = [];
    foreach ([substr($f['today'], 0, 7), substr(date('Y-m-d', strtotime(substr($f['today'], 0, 7).'-01 +1 month')), 0, 7)] as $month) {
        foreach (spa($test)->getJson("/api/v1/demand/kanban?plantId={$f['plant']}&month={$month}")->assertOk()->json('data.rows') as $r) {
            $out[$r['customerPoNo']] = ($out[$r['customerPoNo']] ?? []) + array_column(array_map(fn ($d) => [$d['date'], $d['qty'].'/'.$d['deliveredQty']], $r['days']), 1, 0);
        }
    }

    return $out;
}

function kbStatuses(array $t, string $poNo): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(fn ($r) => "{$r->status} {$r->qty} r{$r->revision}", $db->select(
        'select s.status, trim_scale(s.required_qty)::text as qty, s.revision from delivery_schedule_lines s join sales_order_lines l on l.id = s.so_line_id where l.customer_po_no = ? order by s.schedule_no', [$poNo])));
}

/** The order line of dlFixture with 60 of its 100 shipped. */
function kbPartlyShipped(object $test, array $t): array
{
    $f = dlFixture($test, $t);
    $a = $f['lots'][0];
    $alloc = dlAllocate($test, $f, [['stockLineId' => ($f['line'])($a, 'UNRESTRICTED'), 'qty' => '60']])->assertCreated()->json('data.allocationIds.0');
    signIn($test, $f['fgw'], $t);
    spa($test)->postJson('/api/v1/delivery/picks', ['plantId' => $f['plant'], 'lines' => [['allocationId' => $alloc, 'qty' => '60']]], ['Idempotency-Key' => 'kb-pick-0001'])->assertCreated();
    $staged = (string) AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select b.id from stock_balances b join locations l on l.id = b.location_id where l.location_type = 'STAGING' and b.lot_id = ? and b.plant_id = ?", [$a, $f['plant']])->id);
    shShip($test, $f, [['scheduleLineId' => $f['schedule'], 'stockLineId' => $staged, 'qty' => '60']])->assertCreated();
    signIn($test, $f['dlv'], $t);

    return $f;
}

it('opens the PO of a new part once and keeps later kanban on the same order line; a repeated save changes nothing (R-7, §10.4)', function () {
    $f = rcFixture($this->t) + soFixture($this->t);
    orgUser($this, $this->t, 'DLV');
    $part = ['customerItemId' => $f['partA'], 'customerPoNo' => 'PO-88'];
    $first = kbSave($this, $f, $part, [kbDay($f, 1) => ['0', '500'], kbDay($f, 2) => ['0', '0']])->assertOk()
        ->assertJsonPath('data.added', 1)->assertJsonCount(1, 'data.ordersCreated');
    kbSave($this, $f, $part, [kbDay($f, 1) => ['0', '500']])->assertOk()->assertJsonPath('data.added', 0)->assertJsonPath('data.ordersCreated', []);
    // the same part and PO, typed in another case, is the same line
    kbSave($this, $f, ['customerPoNo' => 'po-88'] + $part, [kbDay($f, 3) => ['0', '40']])->assertOk()->assertJsonPath('data.added', 1)->assertJsonPath('data.ordersCreated', []);
    expect(kbTable($this, $f))->toBe(['PO-88' => [kbDay($f, 1) => '500/0', kbDay($f, 3) => '40/0']])
        ->and(kbStatuses($this->t, 'PO-88'))->toBe(['FIRM 500 r1', 'FIRM 40 r1']);

    // it is an ordinary confirmed sales order: one line, the part number as the PO line
    $order = spa($this)->getJson('/api/v1/query/demand.sales_orders?q='.$first->json('data.ordersCreated.0'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'CONFIRMED');
    spa($this)->getJson('/api/v1/demand/sales-orders/'.$order->json('data.0.id'))->assertOk()->assertJsonCount(1, 'data.lines')
        ->assertJsonPath('data.lines.0.customerPoLine', 'A-77101')->assertJsonPath('data.lines.0.qty', '540');
    // another customer's part with the same PO number is another order
    kbSave($this, $f, ['customerItemId' => $f['partB'], 'customerPoNo' => 'PO-88'], [kbDay($f, 1) => ['0', '7']])->assertOk()->assertJsonCount(1, 'data.ordersCreated');
})->group('integration', 'demand');

it('revises a firm cell with one reason, moves a kanban between days, and frees the PO when nothing is left', function () {
    $f = rcFixture($this->t) + soFixture($this->t);
    orgUser($this, $this->t, 'DLV');
    $row = ['customerItemId' => $f['partA'], 'customerPoNo' => 'PO-1'];
    [$d1, $d2] = [kbDay($f, 1), kbDay($f, 2)];
    kbSave($this, $f, $row, [$d1 => ['0', '500']])->assertOk();

    kbSave($this, $f, $row, [$d1 => ['500', '400']])->assertStatus(422)->assertJsonValidationErrors(['reason']);
    kbSave($this, $f, $row, [$d1 => ['500', '400']], 'Customer revised the kanban')->assertOk()->assertJsonPath('data.revised', 1);
    expect(kbTable($this, $f)['PO-1'])->toBe([$d1 => '400/0'])->and(kbStatuses($this->t, 'PO-1'))->toBe(['SUPERSEDED 500 r1', 'FIRM 400 r2'])
        ->and(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (array) $db->selectOne('select trim_scale(qty)::text as qty, reason from schedule_reallocations')))
        ->toBe(['qty' => '400', 'reason' => 'Customer revised the kanban']);

    // the whole kanban moves a day: the order line stays, because the new day is written first
    kbSave($this, $f, $row, [$d1 => ['400', '0'], $d2 => ['0', '400']], 'Moved to the next day')->assertOk()
        ->assertJsonPath('data.added', 1)->assertJsonPath('data.cancelled', 1)->assertJsonPath('data.ordersCreated', []);
    expect(kbTable($this, $f)['PO-1'])->toBe([$d2 => '400/0']);

    kbSave($this, $f, $row, [$d2 => ['400', '0']], 'Kanban withdrawn')->assertOk()->assertJsonPath('data.cancelled', 1);
    expect(kbTable($this, $f))->toBe([])->and(rcRun($this->t, fn (EoraPostgresConnection $db) => $db->selectOne('select status from sales_order_lines')->status))->toBe('CANCELLED');
    kbSave($this, $f, $row, [$d2 => ['0', '10']])->assertOk()->assertJsonPath('data.added', 1);
    expect(rcRun($this->t, fn (EoraPostgresConnection $db) => $db->selectOne("select detail->>'reason' as r from audit_events where action = 'sales_order.kanban_saved' order by occurred_at desc, id desc offset 1 limit 1")->r))
        ->toBe('Kanban withdrawn');
})->group('integration', 'demand');

it('saves all or nothing and refuses what someone else changed, a past day and a broken quantity', function () {
    $f = rcFixture($this->t) + soFixture($this->t);
    orgUser($this, $this->t, 'DLV');
    $row = ['customerItemId' => $f['partA'], 'customerPoNo' => 'PO-1'];
    $d1 = kbDay($f, 1);
    kbSave($this, $f, $row, [$d1 => ['0', '500']])->assertOk();

    kbSave($this, $f, $row, [$d1 => ['300', '200'], kbDay($f, 2) => ['0', '9']], 'Too late')->assertStatus(409)->assertJsonPath('code', 'KANBAN_CHANGED');
    kbSave($this, $f, $row, [kbDay($f, -1) => ['0', '5'], kbDay($f, 2) => ['0', '2.5'], kbDay($f, 3) => ['0', '7']])->assertStatus(422)
        ->assertJsonValidationErrors(['rows.0.cells.0.qty', 'rows.0.cells.1.qty'])->assertJsonMissingValidationErrors(['rows.0.cells.2.qty']);
    // a new row reports a bad day in that day's cell too
    kbSave($this, $f, ['customerItemId' => $f['partA'], 'customerPoNo' => 'PO-2'], [kbDay($f, 1) => ['0', '0'], kbDay($f, 2) => ['0', '1.5']])
        ->assertStatus(422)->assertJsonValidationErrors(['rows.0.cells.1.qty']);
    // the same part and PO twice, a raw material, an unknown line
    kbSaveRows($this, $f, [[$row, [$d1 => ['500', '1']]], [$row, [$d1 => ['500', '2']]]], 'Twice')->assertStatus(422)->assertJsonValidationErrors(['rows.1.cells.0.qty']);
    kbSave($this, $f, ['customerItemId' => $f['rawPart'], 'customerPoNo' => 'PO-3'], [$d1 => ['0', '1']])->assertStatus(422)->assertJsonValidationErrors(['rows.0.customerItemId']);
    kbSave($this, $f, ['lineId' => '00000000-0000-7000-8000-000000000001'], [$d1 => ['0', '1']])->assertStatus(409);
    expect(kbTable($this, $f))->toBe(['PO-1' => [$d1 => '500/0']]);
})->group('integration', 'demand');

it('saves a whole month in one go and names every change in the audit trail', function () {
    $f = rcFixture($this->t) + soFixture($this->t);
    orgUser($this, $this->t, 'DLV');
    $cells = [];
    foreach (range(0, 30) as $d) {
        $cells[kbDay($f, $d)] = ['0', '12345678901234.5'];
    }
    kbSave($this, $f, ['customerItemId' => $f['partA'], 'customerPoNo' => 'PO-1'], $cells)->assertStatus(422);
    kbSave($this, $f, ['customerItemId' => $f['partA'], 'customerPoNo' => 'PO-1'], array_map(fn () => ['0', '12345678901234'], $cells))->assertOk()->assertJsonPath('data.added', 31);
    kbSave($this, $f, ['customerItemId' => $f['partA'], 'customerPoNo' => 'PO-1'], array_map(fn () => ['12345678901234', '99999999999999'], $cells), str_repeat('é', 500))
        ->assertOk()->assertJsonPath('data.revised', 31);
    expect(rcRun($this->t, fn (EoraPostgresConnection $db) => array_map(fn ($r) => (int) $r->n, $db->select(
        "select jsonb_array_length(detail->'cells') as n from audit_events where action = 'sales_order.kanban_saved' order by n"))))->toBe([6, 6, 25, 25]);
})->group('integration', 'demand');

it('asks for the PO line when a part stands on several lines of one PO', function () {
    $f = rcFixture($this->t) + soFixture($this->t);
    orgUser($this, $this->t, 'DLV');
    $row = ['customerItemId' => $f['partA'], 'customerPoNo' => 'PO-1'];
    $d1 = kbDay($f, 1);
    kbSave($this, $f, $row + ['customerPoLine' => '10'], [$d1 => ['0', '5']])->assertOk();
    // the second line joins the order that carries the PO
    kbSave($this, $f, $row + ['customerPoLine' => '20'], [$d1 => ['0', '6']])->assertOk()->assertJsonPath('data.ordersCreated', []);
    kbSave($this, $f, $row, [$d1 => ['0', '7']])->assertStatus(422)->assertJsonValidationErrors(['rows.0.customerPoLine']);
    kbSave($this, $f, $row + ['customerPoLine' => '20'], [$d1 => ['6', '8']], 'More pieces')->assertOk()->assertJsonPath('data.revised', 1);
})->group('integration', 'demand');

it('keeps what was delivered: raised, lowered to it, never below it (§10.4)', function () {
    $f = kbPartlyShipped($this, $this->t);
    $line = ['lineId' => $f['so']['lines'][0]['id']];
    $day = kbDay($f, 3);
    expect(kbTable($this, $f)['PO-1'])->toBe([$day => '100/60']);

    kbSave($this, $f, $line, [$day => ['100', '59']], 'Less')->assertStatus(422)->assertJsonValidationErrors(['rows.0.cells.0.qty' => '60 is already delivered.']);
    kbSave($this, $f, $line, [$day => ['100', '150']], 'More')->assertOk()->assertJsonPath('data.revised', 1);
    expect(kbTable($this, $f)['PO-1'])->toBe([$day => '150/60'])->and(kbStatuses($this->t, 'PO-1'))->toBe(['SUPERSEDED 100 r1', 'FIRM 90 r2']);
    kbSave($this, $f, $line, [$day => ['150', '80']], 'Less again')->assertOk();
    expect(kbTable($this, $f)['PO-1'])->toBe([$day => '80/60']);
    // exactly what was delivered: nothing is left to deliver, and the day can still grow afterwards
    kbSave($this, $f, $line, [$day => ['80', '60']], 'Rest withdrawn')->assertOk()->assertJsonPath('data.cancelled', 1);
    expect(kbTable($this, $f)['PO-1'])->toBe([$day => '60/60']);
    kbSave($this, $f, $line, [$day => ['60', '75']])->assertOk()->assertJsonPath('data.added', 1);
    expect(kbTable($this, $f)['PO-1'])->toBe([$day => '75/60']);
})->group('integration', 'demand');

it('waits for a shipment being posted and then counts what it delivered (two processes)', function (string $qty, ?string $after) {
    $f = dlFixture($this, $this->t);
    $a = $f['lots'][0];
    $b = $f['lots'][1];
    $allocs = dlAllocate($this, $f, [['stockLineId' => ($f['line'])($a, 'UNRESTRICTED'), 'qty' => '90'], ['stockLineId' => ($f['line'])($b, 'UNRESTRICTED'), 'qty' => '10']])->assertCreated()->json('data.allocationIds');
    signIn($this, $f['fgw'], $this->t);
    spa($this)->postJson('/api/v1/delivery/picks', ['plantId' => $f['plant'], 'lines' => [['allocationId' => $allocs[0], 'qty' => '90'], ['allocationId' => $allocs[1], 'qty' => '10']]], ['Idempotency-Key' => 'kb-pick-0002'])->assertCreated();
    $staged = fn (string $lot) => (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select b.id from stock_balances b join locations l on l.id = b.location_id where l.location_type = 'STAGING' and b.lot_id = ? and b.plant_id = ?", [$lot, $f['plant']])->id);
    signIn($this, $f['dlv'], $this->t);
    $body = ['plantId' => $f['plant'], 'customerId' => $f['customer'], 'lines' => [
        ['scheduleLineId' => $f['schedule'], 'stockLineId' => $staged($a), 'qty' => '90'], ['scheduleLineId' => $f['schedule'], 'stockLineId' => $staged($b), 'qty' => '10'],
    ]];
    spa($this); // the cookie before the clock starts
    $env = array_filter($_ENV + getenv(), is_scalar(...));
    $ship = new Process([PHP_BINARY, base_path('tests/Support/ship_and_hold.php'), $this->t['tenant'], $f['fgw']['id'], json_encode($body), '1.5'], base_path(), $env);
    $ship->start();
    $ship->waitUntil(fn ($type, $out) => str_contains($out, 'posted'));
    expect($ship->isRunning())->toBeTrue($ship->getErrorOutput().$ship->getOutput());

    $day = kbDay($f, 3);
    $saved = kbSave($this, $f, ['lineId' => $f['so']['lines'][0]['id']], [$day => ['100', $qty]], 'While the truck leaves');
    $ship->wait();
    expect($ship->getOutput())->toContain('committed');
    $after === null ? $saved->assertStatus(422)->assertJsonValidationErrors(['rows.0.cells.0.qty' => '100 is already delivered.']) : $saved->assertOk();
    expect(kbTable($this, $f)['PO-1'])->toBe([$day => $after ?? '100/100']);
})->with([['120', '120/100'], ['80', null], ['0', null]])->group('integration', 'demand');

it('names the row when two parts are given the same PO line', function () {
    $f = rcFixture($this->t) + soFixture($this->t);
    $twin = rcRun($this->t, function (EoraPostgresConnection $db) use ($f) {
        $item = $db->selectOne("insert into items (tenant_id, code, name, item_type, base_uom_id) select tenant_id, 'FG-2', 'Item FG-2', 'FINISHED', base_uom_id from items where code = 'FG-1' returning id")->id;

        return (string) $db->selectOne("insert into customer_items (tenant_id, customer_id, item_id, customer_part_no, customer_drawing_rev, effective_from) values (?, ?, ?, 'A-77102', 'B', '2026-01-01') returning id", [$this->t['tenant'], $f['oemA'], $item])->id;
    });
    orgUser($this, $this->t, 'DLV');
    $rows = fn (array $second) => [[['customerItemId' => $f['partA'], 'customerPoNo' => 'PO-5', 'customerPoLine' => 'L1'], [kbDay($f, 1) => ['0', '5']]], [['customerItemId' => $twin, 'customerPoNo' => 'po-5'] + $second, [kbDay($f, 1) => ['0', '6']]]];
    kbSaveRows($this, $f, $rows(['customerPoLine' => 'l1']))->assertStatus(422)->assertJsonValidationErrors(['rows.1.customerPoLine']);
    kbSaveRows($this, $f, $rows(['customerPoLine' => '20']))->assertOk()->assertJsonPath('data.added', 2)->assertJsonCount(1, 'data.ordersCreated');
})->group('integration', 'demand');

it('closes a partly delivered line without a successor, and only such a line (migration 008300)', function () {
    $f = kbPartlyShipped($this, $this->t);
    $day = kbDay($f, 3);
    kbSave($this, $f, ['lineId' => $f['so']['lines'][0]['id']], [$day => ['100', '60']], 'Rest withdrawn')->assertOk()->assertJsonPath('data.revised', 1);
    expect(kbTable($this, $f)['PO-1'])->toBe([$day => '60/60'])->and(kbStatuses($this->t, 'PO-1'))->toBe(['SUPERSEDED 100 r1']);

    kbSave($this, $f, ['customerItemId' => $f['part'], 'customerPoNo' => 'PO-9'], [$day => ['0', '10']])->assertOk();
    expect(fn () => rcRun(['actor' => $f['dlv']['id']] + $this->t, fn (EoraPostgresConnection $db) => $db->update(
        "update delivery_schedule_lines s set status = 'SUPERSEDED' from sales_order_lines l where l.id = s.so_line_id and l.customer_po_no = 'PO-9'")))->toThrow(QueryException::class, 'superseded by a newer revision');
})->group('integration', 'demand');

it('refuses a day whose goods are allocated, and another day of the same row stays unsaved', function () {
    $f = dlFixture($this, $this->t);
    dlAllocate($this, $f, [['stockLineId' => ($f['line'])($f['lots'][0], 'UNRESTRICTED'), 'qty' => '10']])->assertCreated();
    $line = ['lineId' => $f['so']['lines'][0]['id']];
    kbSave($this, $f, $line, [kbDay($f, 3) => ['100', '80'], kbDay($f, 4) => ['0', '20']], 'Moved')->assertStatus(422)->assertJsonValidationErrors(['rows.0.cells.0.qty']);
    expect(kbTable($this, $f)['PO-1'])->toBe([kbDay($f, 3) => '100/0']);
})->group('integration', 'demand');

it('reads inside the plant scope and writes only with the posting permission', function () {
    $f = rcFixture($this->t) + soFixture($this->t);
    $month = substr($f['today'], 0, 7);
    $row = ['customerItemId' => $f['partA'], 'customerPoNo' => 'PO-1'];
    orgUser($this, $this->t, 'PPC');
    spa($this)->getJson("/api/v1/demand/kanban?plantId={$f['plant']}&month={$month}")->assertOk()->assertJsonPath('data.plantToday', $f['today'])->assertJsonPath('data.truncated', false);
    kbSave($this, $f, $row, [kbDay($f, 1) => ['0', '5']])->assertForbidden();
    orgUser($this, $this->t, 'OPR');
    spa($this)->getJson("/api/v1/demand/kanban?plantId={$f['plant']}&month={$month}")->assertForbidden();
    orgUser($this, $this->t, 'DLV', ['PLANT', $f['plant2']]);
    spa($this)->getJson("/api/v1/demand/kanban?plantId={$f['plant']}&month={$month}")->assertForbidden();
    kbSave($this, $f, $row, [kbDay($f, 1) => ['0', '5']])->assertForbidden();
})->group('integration', 'demand', 'security');
