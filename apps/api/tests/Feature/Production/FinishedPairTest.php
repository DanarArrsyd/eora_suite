<?php

declare(strict_types=1);

use App\Modules\Inventory\Application\BalanceVerification;
use App\Modules\Production\Application\SpkPdf;
use App\Modules\Production\Application\SpkPrintData;
use App\Modules\Production\Application\SpkWorkbook;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Import\XlsxFile;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A16 PR-2 (doc 53, D-164 R-3, R-6): RH and LH of a footrest nut, two finished parts one operation makes from a sheet, 19 of
 * each per sheet. The MPS, MRP, Daily Recovery and Generate SPK make one work order for both; output without a work order
 * reports both.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
    $this->f = prFixture($this, $this->t);
    foreach (['SUP', 'PPC', 'INV', 'DLV'] as $role) {
        AccessFixtures::grant($this->t, $this->f['prl']['id'], $role);
    }
    foreach (['CSA', 'INV'] as $role) {
        AccessFixtures::grant($this->t, $this->f['mat']['id'], $role);
    }
    $sign = function (array $user): void {
        spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
        signIn($this, $user, $this->t);
    };
    $this->use = ['mat' => fn () => $sign($this->f['mat']), 'prl' => fn () => $sign($this->f['prl'])];
    $this->items = pcPair($this, $this->t, $this->f, $this->use, 'SHEET-N', 'SHEET', 'NUT-RH', 'NUT-LH', 'FINISHED', '0.052632', 19);
    $this->target = rtDayFrom($this->f['today'], 1);
    // the customer buys the part
    $this->sell = fn (string $code, ?string $customer = null): string => AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne(
        "insert into customer_items (tenant_id, customer_id, item_id, customer_part_no, effective_from) values (?, ?, ?, ?, '2026-01-01') returning id",
        [$this->t['tenant'], $customer ?? $this->f['customer'], $this->items[$code]['id'], "C-{$code}"])->id);
    $this->order = function (string $part, string $qty, ?string $customer = null): void {
        $so = spa($this)->postJson('/api/v1/demand/sales-orders', ['plantId' => $this->f['plant'], 'customerId' => $customer ?? $this->f['customer']])->assertCreated()->json('data');
        $so = spa($this)->putJson("/api/v1/demand/sales-orders/{$so['id']}/lines", ['lines' => [[
            'customerItemId' => $part, 'customerPoNo' => 'PO-'.substr($part, -8), 'customerPoLine' => '10', 'schedules' => [['requirementDate' => $this->target, 'qty' => $qty]],
        ]]], ['If-Match' => '"'.$so['version'].'"'])->assertOk()->json('data');
        spa($this)->postJson("/api/v1/demand/sales-orders/{$so['id']}/actions/confirm", [], ['If-Match' => '"'.$so['version'].'"'])->assertOk();
    };
    $this->receive = fn (string $qty): string => spa($this)->postJson('/api/v1/inventory/receipts', [
        'plantId' => $this->f['plant'], 'itemId' => $this->items['SHEET-N']['id'], 'locationId' => $this->f['rack'], 'supplierId' => $this->f['supplier'],
        'supplierLotNo' => 'SHEET-HEAT', 'qty' => $qty,
    ], ['Idempotency-Key' => 'fp-receive-sheets'])->assertCreated()->json('data.lotId');
    $this->recovery = fn (): array => collect(spa($this)->getJson('/api/v1/planning/daily-recovery?'.http_build_query(
        ['plantId' => $this->f['plant'], 'targetDate' => $this->target]))->assertOk()->json('data'))->keyBy('itemCode')->all();
    $this->savePlan = fn (string $code, int $qty): array => spa($this)->putJson('/api/v1/planning/daily-recovery', [
        'plantId' => $this->f['plant'], 'targetDate' => $this->target, 'customerId' => $this->f['customer'], 'itemId' => $this->items[$code]['id'], 'planId' => null,
        'minimumQty' => 0, 'batchQty' => null, 'bufferQty' => 0, 'shift1Qty' => $qty, 'shift2Qty' => 0, 'shift3Qty' => 0, 'reason' => 'Tomorrow first shift',
    ], ['If-Match' => '"0"'])->assertOk()->json('data');
    $this->linked = fn (): array => AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => array_column($db->select(
        'select i.code, w.wo_no from daily_recovery_plans p join items i on i.id = p.item_id left join work_orders w on w.id = p.work_order_id order by i.code'), 'wo_no', 'code'));
});

it('plans one MPS order for both parts, releases one work order and posts both lots', function () {
    $f = $this->f;
    ($this->order)(($this->sell)('NUT-RH'), '100');
    ($this->order)(($this->sell)('NUT-LH'), '150');
    $mps = spa($this)->postJson('/api/v1/planning/mps-versions', ['plantId' => $f['plant']])->assertCreated()->json('data');
    $by = collect($mps['items'])->keyBy('itemCode');
    // RH needs 100, LH 150: 8 sheets = 152 of each, one order on the part that has the routing
    expect($by['NUT-RH']['plannedOrders'])->toHaveCount(1)
        ->and($by['NUT-RH']['plannedOrders'][0])->toMatchArray(['qty' => '152', 'pairedItemCode' => 'NUT-LH', 'piecesPerCycle' => 19])
        ->and(array_column($by['NUT-RH']['plannedOrders'][0]['pegs'], 'qty'))->toEqualCanonicalizing(['100', '150'])
        ->and($by['NUT-LH'])->toMatchArray(['plannedOrders' => [], 'madeWithItemCode' => 'NUT-RH'])
        ->and(collect($by['NUT-RH']['buckets'])->last()['closing'])->toBe('52')
        ->and(collect($by['NUT-LH']['buckets'])->last()['closing'])->toBe('2')
        ->and(collect($by['NUT-LH']['buckets'])->sum('plannedQty'))->toBe(152)
        // the press is loaded once, for both parts' pieces: 304 / 600 h + 10 min setup
        ->and(array_column($mps['capacity'], 'loadHours'))->toBe(['0.67']);
    $adjust = fn (string $qty) => spa($this)->patchJson("/api/v1/planning/mps-versions/{$mps['id']}/planned-orders/{$by['NUT-RH']['plannedOrders'][0]['id']}",
        ['qty' => $qty, 'dueDate' => $this->target, 'reason' => 'One sheet more'], ['If-Match' => '"'.$mps['version'].'"']);
    $adjust('160')->assertUnprocessable()->assertJsonValidationErrors(['qty']);
    $mps = $adjust('171')->assertOk()->json('data');
    $mps = mpsAct($this, $mps, 'submit')->assertOk()->json('data');
    ($this->use['mat'])();
    $mps = mpsAct($this, $mps, 'approve')->assertOk()->json('data');
    ($this->use['prl'])();

    $run = fn () => collect(spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data.items'))->keyBy('itemCode');
    $mrp = spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertCreated()->json('data');
    $by = collect($mrp['items'])->keyBy('itemCode');
    expect($by['NUT-RH']['orders'])->toHaveCount(1)->and($by['NUT-LH']['orders'])->toBe([])
        ->and($by['NUT-RH']['orders'][0])->toMatchArray(['source' => 'MPS', 'qty' => '171'])
        ->and($by['NUT-RH']['orders'][0]['pairedWorkload'])->toMatchArray(['pairedItemCode' => 'NUT-LH', 'sheets' => '9'])
        ->and(array_column($by['SHEET-N']['requirements'], 'qty'))->toBe(['9']);
    $mrp = spa($this)->postJson("/api/v1/planning/mrp-runs/{$mrp['id']}/actions/release", ['orderIds' => [$by['NUT-RH']['orders'][0]['id']]])->assertOk()->json('data');
    $id = collect($mrp['items'])->firstWhere('itemCode', 'NUT-RH')['orders'][0]['workOrder']['id'];
    // the Draft needs its sheets once, and supplies both parts in the next plans
    $next = $run();
    expect($next['NUT-RH']['orders'])->toHaveCount(1)->and($next['NUT-LH']['orders'])->toBe([])
        ->and($next['SHEET-N']['requirements'])->toBe([])->and($next['SHEET-N']['plannedWorkOrderNeed'])->toBe('9')
        ->and(array_column($next['SHEET-N']['orders'], 'qty'))->toBe(['9']);
    $again = spa($this)->postJson('/api/v1/planning/mps-versions', ['plantId' => $f['plant']])->assertCreated()->assertJsonPath('data.plannedQty', '0')->json('data');
    expect(collect($again['items'])->keyBy('itemCode')->map(fn ($i) => array_column($i['supplies'], 'qty'))->only(['NUT-LH', 'NUT-RH'])->sortKeys()->all())
        ->toBe(['NUT-LH' => ['171'], 'NUT-RH' => ['171']]);

    $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$id}")->assertOk()->assertJsonPath('data.scheduleLineId', null)->json('data');
    $wo = woAct($this, $id, 'submit', $wo['version'])->assertOk()->json('data');
    ($this->use['mat'])();
    $wo = woAct($this, $id, 'release', $wo['version'])->assertOk()->json('data');
    expect($wo['materials'][0]['requiredQty'])->toBe('9');
    // Control Tower: the delivery of the second part sees the work order that makes it
    $risk = collect(spa($this)->getJson('/api/v1/query/ct.delivery_risk')->assertOk()->json('data'))->keyBy('part');
    expect((float) $risk['NUT-LH']['plannedOutput'])->toBe(171.0)->and($risk['NUT-LH']['atRisk'])->toBeFalse()
        ->and((float) $risk['NUT-RH']['plannedOutput'])->toBe(171.0);

    $lot = ($this->receive)('9');
    mfIssue($this, $f, ['workOrderId' => $id, 'workCenterId' => $f['wc']['id'],
        'lines' => [['itemId' => $this->items['SHEET-N']['id'], 'lotId' => $lot, 'fromLocationId' => $f['rack'], 'qty' => '9']]], 'fp-issue-sheets')->assertCreated();
    ($this->use['prl'])();
    // R-8: one SPK line with two outputs and one machine time — 342 pieces at 600/h + 10 min setup + 5 min QC sample
    $spk = spa($this)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc']['id'], 'productionDate' => $f['today']])->assertCreated()->json('data');
    $op = collect(spa($this)->getJson("/api/v1/production/spk/{$spk['id']}/options")->assertOk()->json('data.operations'))->firstWhere('workOrderId', $id);
    expect($op['pairedItemCode'])->toBe('NUT-LH');
    $spk = spa($this)->putJson("/api/v1/production/spk/{$spk['id']}", ['lines' => [['workOrderId' => $id, 'routingOperationId' => $op['operationId'],
        'machineId' => $f['m1']['id'], 'plannedQty' => '171', 'priority' => 1]]], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');
    $spk = spa($this)->postJson("/api/v1/production/spk/{$spk['id']}/actions/release", [], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');
    expect($spk['lines'])->toHaveCount(1)->and($spk['lines'][0])->toMatchArray(['itemCode' => 'NUT-RH', 'pairedItemCode' => 'NUT-LH', 'plannedQty' => '171', 'hours' => '0.82']);
    $opened = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $spk['lines'][0]['id']])->assertCreated()->assertJsonPath('data.pairedOutput.itemCode', 'NUT-LH')->json('data');
    $posted = spa($this)->postJson('/api/v1/production/postings', [
        'runId' => $opened['id'], 'goodQty' => '150', 'pairedGoodQty' => '160', 'pairedNgRejectQty' => '11',
        'consumptions' => [['itemId' => $this->items['SHEET-N']['id'], 'lotId' => $lot, 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Sheets counted']],
    ], ['Idempotency-Key' => 'fp-post-0001'])->assertCreated()->json('data');
    expect(array_column($posted['outputLots'], 'itemCode'))->toEqualCanonicalizing(['NUT-RH', 'NUT-LH'])
        ->and(array_unique(array_column($posted['outputLots'], 'id')))->toHaveCount(2)
        ->and(prStock($this->t, $this->items['NUT-RH']['id']))->toBe(['QC-01 / QC_RELEASED' => '150'])
        ->and(prStock($this->t, $this->items['NUT-LH']['id']))->toBe(['NG-01 / REJECTED' => '11', 'QC-01 / QC_RELEASED' => '160'])
        ->and(app(BalanceVerification::class)->verify($this->t['tenant']))->toBe([]);
    // the line counts both parts' results and is as far as LH, the part with more pieces: never the sum
    $line = spa($this)->getJson("/api/v1/production/spk/{$spk['id']}")->assertOk()->json('data.lines.0');
    expect($line['progress'])->toMatchArray(['goodQty' => '150', 'pairedGoodQty' => '160', 'pairedNgRejectQty' => '11', 'doneQty' => '171', 'remainingQty' => '0']);
    $extras = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => SpkPrintData::extras($db, [$line]));
    expect($extras[$line['id']])->toMatchArray(['partNo' => 'C-NUT-RH', 'pairedPartNo' => 'C-NUT-LH', 'material' => '9 SHEET']);
    // the print: a row per part with its own quantity and result; machine, material and time once for both
    $html = (string) preg_replace('/\s+/', ' ', view('pdf.spk', SpkPdf::viewData(['lines' => [$line]] + $spk, 'PT Test', null, 'Planner', new DateTimeZone('UTC'), extras: $extras))->render());
    expect($html)->toContain('<td>NUT-RH</td>')->toContain('<td>C-NUT-RH</td>')->toContain('<td>NUT-LH</td>')->toContain('<td>C-NUT-LH</td>')
        ->toContain('<td class="r">150</td>')->toContain('<td class="r">171</td>')->not->toContain('of each')
        ->and(substr_count($html, '<td class="r bold">171</td>'))->toBe(2)->and(substr_count($html, '9 SHEET'))->toBe(1);
    // the database counts the line the same way: LH's 171, not RH's 150
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne(
        'select trim_scale(eora_spk_line_done(?, ?))::text as done', [$this->t['tenant'], $line['lineKey']])->done))->toBe('171');
    $book = tempnam(sys_get_temp_dir(), 'spk-').'.xlsx';
    SpkWorkbook::write($book, ['lines' => [$line]] + $spk, 'PT Test', 'Planner', new DateTimeZone('UTC'));
    $cells = array_map(fn (array $row) => array_map(strval(...), array_slice($row[1], 0, 20)), iterator_to_array(XlsxFile::rows($book), false));
    $row = fn (string $code) => collect($cells)->first(fn (array $row) => ($row[1] ?? '') === $code);
    // planned, made, good and NG of each part; the hours once
    expect($row('NUT-RH'))->toMatchArray([3 => $wo['code'], 10 => '171', 15 => '150', 16 => '150', 17 => '0', 18 => '0', 19 => 'Remaining is of both parts: it follows the part with more pieces.'])
        ->and($row('NUT-LH'))->toMatchArray([3 => $wo['code'], 10 => '171', 14 => '', 15 => '171', 16 => '160', 17 => '11', 18 => '']);
    // what is still short of good pieces stays open on the work order, per part
    $risk = collect(spa($this)->getJson('/api/v1/query/ct.delivery_risk')->assertOk()->json('data'))->keyBy('part');
    expect((float) $risk['NUT-LH']['plannedOutput'])->toBe(11.0)->and((float) $risk['NUT-RH']['plannedOutput'])->toBe(21.0);
})->group('integration', 'production');

it('asks for a new MPS when the paired routing changed after it was calculated', function () {
    ($this->order)(($this->sell)('NUT-LH'), '150');
    $mps = spa($this)->postJson('/api/v1/planning/mps-versions', ['plantId' => $this->f['plant']])->assertCreated()->json('data');
    $mps = mpsAct($this, $mps, 'submit')->assertOk()->json('data');
    ($this->use['mat'])();
    $mps = mpsAct($this, $mps, 'approve')->assertOk()->json('data');
    ($this->use['prl'])();
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->update("update routings set status = 'INACTIVE' where item_id = ?", [$this->items['NUT-RH']['id']]));
    spa($this)->postJson('/api/v1/planning/mrp-runs', ['mpsVersionId' => $mps['id']])->assertStatus(409)->assertJsonPath('title', 'Paired routing changed');
})->group('integration', 'production');

it('makes one Daily Recovery work order from the plan of either part', function () {
    ($this->order)(($this->sell)('NUT-RH'), '100');
    ($this->order)(($this->sell)('NUT-LH'), '150');
    ($this->receive)('10');
    $rows = ($this->recovery)();
    // 10 sheets make 190 of each: taken for one part, they also make the other
    expect($rows['NUT-RH'])->toMatchArray(['netQty' => '100', 'materialCapacityQty' => '190'])
        ->and($rows['NUT-LH'])->toMatchArray(['netQty' => '150', 'materialCapacityQty' => '190']);
    $plan = ($this->savePlan)('NUT-LH', 150);
    $wo = spa($this)->postJson("/api/v1/planning/daily-recovery/{$plan['planId']}/actions/create-work-order", [], ['If-Match' => '"'.$plan['version'].'"'])->assertCreated()->json('data');
    spa($this)->getJson("/api/v1/planning/work-orders/{$wo['workOrderId']}")->assertOk()
        ->assertJsonPath('data.itemCode', 'NUT-RH')->assertJsonPath('data.qty', '152')->assertJsonPath('data.scheduleLineId', null);
    $rows = ($this->recovery)();
    expect($rows['NUT-LH'])->toMatchArray(['netQty' => '0', 'status' => 'WO_CREATED', 'workOrderCode' => $wo['workOrderCode']])
        ->and($rows['NUT-RH'])->toMatchArray(['netQty' => '0', 'status' => 'COVERED'])
        // the Draft keeps its 8 sheets: 2 are left for more of either part
        ->and($rows['NUT-RH']['materialCapacityQty'])->toBe('38')->and($rows['NUT-LH']['materialCapacityQty'])->toBe('38')
        ->and(($this->linked)())->toBe(['NUT-LH' => $wo['workOrderCode']]);
})->group('integration', 'production');

it('generates one SPK work order for both parts and links both saved plans', function () {
    ($this->order)(($this->sell)('NUT-RH'), '100');
    ($this->order)(($this->sell)('NUT-LH'), '150');
    ($this->receive)('10');
    ($this->savePlan)('NUT-RH', 120);
    ($this->savePlan)('NUT-LH', 80);
    $generate = fn () => spa($this)->postJson('/api/v1/production/spk/generate', ['plantId' => $this->f['plant'], 'productionDate' => $this->target])->assertOk()->json('data');
    $gen = $generate();
    // the saved plans decide: RH 120, LH 80 → 7 sheets = 133 of each, on the part that has the routing
    expect($gen['workOrders'])->toHaveCount(1)->and($gen['workOrders'][0])->toMatchArray(['itemCode' => 'NUT-RH', 'customerCode' => 'OEM-W', 'qty' => '133'])
        ->and($gen['materialShort'])->toBe([])->and($gen['skipped'])->toBe([])
        ->and(($this->linked)())->toBe(['NUT-LH' => $gen['workOrders'][0]['code'], 'NUT-RH' => $gen['workOrders'][0]['code']]);
    // LH still lacks 17: the material left (3 sheets) makes it, one sheet = 19
    $gen = $generate();
    expect(array_column($gen['workOrders'], 'qty'))->toBe(['19'])->and($generate()['workOrders'])->toBe([]);
})->group('integration', 'production');

it('counts what a pair makes for one customer as supply of the other part for another', function (string $code, array $expected) {
    $other = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne(
        "insert into customers (tenant_id, code, name) values (?, ?, 'Other customer') returning id", [$this->t['tenant'], $code])->id);
    ($this->order)(($this->sell)('NUT-RH'), '100');
    ($this->order)(($this->sell)('NUT-LH', $other), '150', $other);
    ($this->receive)('10');
    $gen = spa($this)->postJson('/api/v1/production/spk/generate', ['plantId' => $this->f['plant'], 'productionDate' => $this->target])->assertOk()->json('data');
    expect(array_column($gen['workOrders'], 'qty', 'customerCode'))->toBe($expected)
        ->and(array_unique(array_column($gen['workOrders'], 'itemCode')))->toBe(['NUT-RH'])->and($gen['materialShort'])->toBe([]);
    // every screen agrees that the two deliveries are covered: nothing more is planned, nothing is at risk
    $rows = ($this->recovery)();
    expect($rows['NUT-RH']['netQty'])->toBe('0')->and($rows['NUT-LH']['netQty'])->toBe('0');
    spa($this)->postJson('/api/v1/planning/mps-versions', ['plantId' => $this->f['plant']])->assertCreated()->assertJsonPath('data.plannedQty', '0');
    $risk = collect(spa($this)->getJson('/api/v1/query/ct.delivery_risk')->assertOk()->json('data'))->keyBy('part');
    expect((float) $risk['NUT-RH']['gap'])->toBe(0.0)->and((float) $risk['NUT-LH']['gap'])->toBe(0.0);
})->with([
    // OEM-W's RH 100 → 6 sheets = 114 of each; OEM-X's LH lacks 36 more → 2 sheets
    'the RH customer first' => ['OEM-X', ['OEM-W' => '114', 'OEM-X' => '38']],
    // OEM-A's LH 150 → 8 sheets = 152 of each, which cover OEM-W's RH 100 too
    'the LH customer first' => ['OEM-A', ['OEM-A' => '152']],
])->group('integration', 'production');

it('gives the surplus of a part its customer buys too to another customer', function () {
    $other = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne(
        "insert into customers (tenant_id, code, name) values (?, 'OEM-X', 'Other customer') returning id", [$this->t['tenant']])->id);
    ($this->order)(($this->sell)('NUT-RH'), '100');
    ($this->order)(($this->sell)('NUT-LH'), '20');
    ($this->order)(($this->sell)('NUT-LH', $other), '80', $other);
    ($this->receive)('10');
    // OEM-W: RH 100, LH 20 → 6 sheets = 114 of each; the 94 LH it does not need cover OEM-X's 80
    $gen = spa($this)->postJson('/api/v1/production/spk/generate', ['plantId' => $this->f['plant'], 'productionDate' => $this->target])->assertOk()->json('data');
    expect(array_column($gen['workOrders'], 'qty', 'customerCode'))->toBe(['OEM-W' => '114'])->and($gen['materialShort'])->toBe([]);
})->group('integration', 'production');

it('reports output without a work order for both parts at once (D-162)', function () {
    $f = $this->f;
    [$bom, $rv, $lineId, $opId] = AccessFixtures::run($this->t, function (EoraPostgresConnection $db) {
        $bom = $db->selectOne('select v.id, l.id as line from bom_versions v join bom_lines l on l.bom_version_id = v.id where v.item_id = ?', [$this->items['NUT-RH']['id']]);
        $rv = $db->selectOne('select v.id, o.id as op from routing_versions v join routing_operations o on o.routing_version_id = v.id where v.paired_item_id = ?', [$this->items['NUT-LH']['id']]);

        return [(string) $bom->id, (string) $rv->id, (string) $bom->line, (string) $rv->op];
    });
    $map = spa($this)->postJson('/api/v1/planning/bom-routing-maps', ['bomVersionId' => $bom, 'routingVersionId' => $rv])->assertCreated()->json('data');
    spa($this)->putJson("/api/v1/planning/bom-routing-maps/{$map['id']}/lines", ['lines' => [['bomLineId' => $lineId, 'routingOperationId' => $opId]]], ['If-Match' => '"'.$map['version'].'"'])->assertOk();
    spa($this)->postJson("/api/v1/planning/bom-routing-maps/{$map['id']}/actions/submit")->assertOk();
    $wo = woCreate($this, ['plant' => $f['plant'], 'item' => ['id' => $this->items['NUT-RH']['id']], 'today' => $f['today']], ['qty' => '95'])->assertCreated()->json('data');
    $wo = woAct($this, $wo['id'], 'submit', $wo['version'])->assertOk()->json('data');
    $lot = ($this->receive)('5');
    ($this->use['mat'])();
    spa($this)->postJson("/api/v1/planning/bom-routing-maps/{$map['id']}/actions/approve")->assertOk();
    woAct($this, $wo['id'], 'release', $wo['version'])->assertOk();
    mfIssue($this, $f, ['workOrderId' => $wo['id'], 'workCenterId' => $f['wc']['id'],
        'lines' => [['itemId' => $this->items['SHEET-N']['id'], 'lotId' => $lot, 'fromLocationId' => $f['rack'], 'qty' => '5']]], 'fp-issue-unplanned')->assertCreated();
    ($this->use['prl'])();
    $report = fn (string $item, array $body, string $key) => spa($this)->postJson('/api/v1/production/unplanned-reports', $body + [
        'workCenterId' => $f['wc']['id'], 'itemId' => $this->items[$item]['id'], 'reasonCode' => 'MATERIAL_REMNANT', 'noScrap' => true,
        'consumptions' => [['sourceWorkOrderId' => $wo['id'], 'itemId' => $this->items['SHEET-N']['id'], 'lotId' => $lot, 'method' => 'WEIGHED_CONSUMED', 'qty' => '2', 'evidence' => 'Counted by hand']],
    ], ['Idempotency-Key' => $key]);
    $report('NUT-LH', ['goodQty' => '30'], 'fp-report-0001')->assertUnprocessable()->assertJsonValidationErrors(['itemId']);
    $report('NUT-RH', ['goodQty' => '30'], 'fp-report-0002')->assertUnprocessable()->assertJsonValidationErrors(['pairedGoodQty']);
    // 36 of RH and 35 + 2 of LH from 2 sheets: a work order for the larger side in whole sheets, 38
    $done = $report('NUT-RH', ['goodQty' => '36', 'pairedGoodQty' => '35', 'pairedNgRejectQty' => '2'], 'fp-report-0003')->assertCreated()
        ->assertJsonPath('data.workOrderStatus', 'PRODUCTION_COMPLETE')->assertJsonPath('data.qty', '38')->assertJsonPath('data.pairedItemCode', 'NUT-LH')->json('data');
    $report('NUT-RH', ['goodQty' => '36', 'pairedGoodQty' => '35', 'pairedNgRejectQty' => '2'], 'fp-report-0003')->assertOk()->assertJsonPath('data.id', $done['id']);
    expect(prStock($this->t, $this->items['NUT-RH']['id']))->toBe(['QC-01 / QC_RELEASED' => '36'])
        ->and(prStock($this->t, $this->items['NUT-LH']['id']))->toBe(['NG-01 / REJECTED' => '2', 'QC-01 / QC_RELEASED' => '35'])
        ->and(app(BalanceVerification::class)->verify($this->t['tenant']))->toBe([]);
})->group('integration', 'production');
