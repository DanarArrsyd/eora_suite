<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Security\SecurityHasher;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\AccessFixtures;

/* Parts with several processes (A22, D-173): a released work order whose processes each make their own stock. */

/**
 * A work order of 1000 pcs of DMO001 (coil 0.5 KG and one nut a piece), released, with 600 KG of coil in a rack. Its processes:
 * BLANK and BEND at the press line, PIERCE at the other line, unless given. The switch of A22 is on. Ends signed in as materials.
 *
 * @param  ?list<array<string, mixed>>  $steps  overrides per operation: stepKey, wc ('wc' or 'wc2'), isCountPoint
 * @param  ?string  $nutAt  the step the nut line is mapped to; no BOM-routing map when null
 * @param  ?string  $sheetPer  sheets for one piece: the material is a sheet instead of a coil
 * @param  bool  $nutLots  the nuts are kept by lot, so a customer can own some
 * @return array<string, mixed>
 */
function psFixture(object $test, array $t, ?array $steps = null, ?string $nutAt = null, array $wo = [], ?string $sheetPer = null, bool $nutLots = false): array
{
    config(['eora.process_stages' => true]);
    orgUser($test, $t, 'SUP');
    $s = rtSetup($test, $t);
    $steps ??= [['stepKey' => 'BLANK'], ['stepKey' => 'BEND'], ['stepKey' => 'PIERCE', 'wc' => 'wc2']];
    AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->insert(
        "insert into business_calendars (tenant_id, plant_id, timezone, production_day_starts_at, effective_from) values (?, null, 'Asia/Jakarta', '00:00', '2026-01-01')", [$t['tenant']],
    ));
    $unit = fn (string $code) => (string) AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne('select id from uoms where code = ?', [$code])->id);
    $item = spa($test)->postJson('/api/v1/core/items', ['code' => 'DMO001', 'name' => 'Bracket front', 'itemType' => 'FINISHED', 'baseUomId' => $unit('PCS'), 'lotControlled' => true, 'inspectionRequired' => true])->assertCreated()->json('data');
    $coil = spa($test)->postJson('/api/v1/core/items', ['code' => 'COIL-9', 'name' => 'Coil', 'itemType' => 'RAW', 'baseUomId' => $unit($sheetPer === null ? 'KG' : 'SHEET'), 'lotControlled' => true])->assertCreated()->json('data');
    $nut = spa($test)->postJson('/api/v1/core/items', ['code' => 'NUT-9', 'name' => 'Nut', 'itemType' => 'RAW', 'baseUomId' => $unit('PCS'), 'lotControlled' => $nutLots])->assertCreated()->json('data');
    $s = ['item' => $item, 'coil' => $coil, 'nut' => $nut] + $s;
    $bom = spa($test)->postJson('/api/v1/planning/bom-versions', ['itemId' => $item['id'], 'effectiveFrom' => rtDay($t)])->assertCreated()->json('data');
    $bom = spa($test)->putJson("/api/v1/planning/bom-versions/{$bom['id']}/lines", ['lines' => array_merge(
        [['lineNo' => 10, 'componentItemId' => $coil['id'], 'grossQtyPer' => $sheetPer ?? '0.5', 'uomId' => $coil['baseUomId']]],
        $nutAt === null ? [] : [['lineNo' => 20, 'componentItemId' => $nut['id'], 'grossQtyPer' => '1', 'uomId' => $nut['baseUomId']]],
    )], ['If-Match' => '"'.$bom['version'].'"'])->assertOk()->json('data');
    spa($test)->postJson("/api/v1/planning/bom-versions/{$bom['id']}/actions/submit")->assertOk();
    $rv = psRouting($test, $t, $s, $steps);
    spa($test)->postJson("/api/v1/planning/routing-versions/{$rv['id']}/actions/submit")->assertOk();
    rtSwitch($test, $t, 'CSA');
    spa($test)->postJson("/api/v1/planning/bom-versions/{$bom['id']}/actions/approve")->assertOk();
    spa($test)->postJson("/api/v1/planning/routing-versions/{$rv['id']}/actions/approve")->assertOk();
    if ($nutAt !== null) {
        psMap($test, $t, $bom, $rv, $nutAt);
    }
    $s += ['bom' => $bom, 'rv' => $rv, 'today' => rtDay($t)];
    $order = psOrder($test, $t, $s, $wo);
    [$rack, $supplier, $areas] = AccessFixtures::run($t, function (EoraPostgresConnection $db) use ($t, $s) {
        $wh = (string) $db->selectOne("insert into warehouses (tenant_id, plant_id, code, name, warehouse_type) values (?, ?, 'RM', 'Raw', 'RAW_MATERIAL') returning id", [$t['tenant'], $s['plant']])->id;
        $loc = fn (string $code, string $type) => (string) $db->selectOne(
            'insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type) values (?, ?, ?, ?, ?, ?) returning id', [$t['tenant'], $s['plant'], $wh, $code, "Area {$code}", $type])->id;

        return [$loc('RM-01', 'RM_WAREHOUSE'), (string) $db->selectOne("insert into suppliers (tenant_id, code, name) values (?, 'SUP-1', 'Steel') returning id", [$t['tenant']])->id,
            ['qc' => $loc('QC-01', 'QC_AREA'), 'ng' => $loc('NG-01', 'NG_AREA'), 'repair' => $loc('REPAIR-01', 'NG_AREA'), 'yard' => $loc('SCR-01', 'SCRAP_YARD')]];
    });
    $mat = rtSwitch($test, $t, 'MAT');
    psClear();
    $f = $s + $areas + ['wo' => $order, 'rack' => $rack, 'supplier' => $supplier, 'mat' => $mat];
    $lot = psReceive($test, $f, $coil['id'], '600', 'ps-receipt-coil');
    if ($nutAt !== null) {
        psReceive($test, $f, $nut['id'], '2000', 'ps-receipt-nut');
    }

    return $f + ['lot' => $lot];
}

/** Many sign-ins in one test stay within the invitation limit. */
function psClear(): void
{
    RateLimiter::clear(md5('invitation-accept'.'invite:ip:'.app(SecurityHasher::class)->hash('127.0.0.1')));
}

function psReceive(object $test, array $f, string $item, string $qty, string $key, ?string $owner = null): ?string
{
    return spa($test)->postJson('/api/v1/inventory/receipts', ['plantId' => $f['plant'], 'itemId' => $item, 'locationId' => $f['rack'], 'supplierId' => $f['supplier'], 'qty' => $qty,
        'ownerCustomerId' => $owner], ['Idempotency-Key' => $key])->assertCreated()->json('data.lotId');
}

/** A draft routing version of the item with the given steps. */
function psRouting(object $test, array $t, array $s, array $steps, string $code = 'R1'): array
{
    $routing = spa($test)->postJson('/api/v1/planning/routings', ['plantId' => $s['plant'], 'itemId' => $s['item']['id'], 'routingCode' => $code, 'routingKind' => 'PRIMARY', 'effectiveFrom' => rtDay($t)])
        ->assertCreated()->json('data');
    $v = spa($test)->getJson('/api/v1/query/planning.routing_versions?filter[routingId]='.$routing['id'])->assertOk()->json('data.0');

    return psSteps($test, patchWith($test, '/api/v1/planning/routing-versions/'.$v['id'], ['standardYield' => 1], $v['version'])->assertOk()->json('data'), $s, $steps);
}

function psSteps(object $test, array $version, array $s, array $steps): array
{
    $ops = array_map(fn (array $step, int $i) => ['opSeq' => ($i + 1) * 10, 'stepKey' => $step['stepKey'] ?? null, 'processTypeId' => $s['blank']['id'], 'workCenterId' => $s[$step['wc'] ?? 'wc']['id'],
        'stdCycleSeconds' => 4, 'cycleBasis' => 'PER_PIECE', 'isCountPoint' => $step['isCountPoint'] ?? true], $steps, array_keys($steps));

    return spa($test)->putJson("/api/v1/planning/routing-versions/{$version['id']}/operations", ['operations' => $ops], ['If-Match' => '"'.$version['version'].'"'])->assertOk()->json('data');
}

/** An approved BOM-routing map: the coil at the first step, the nut at the named one. Ends signed in as a CSA. */
function psMap(object $test, array $t, array $bom, array $rv, string $nutAt): void
{
    rtSwitch($test, $t, 'SUP');
    $map = spa($test)->postJson('/api/v1/planning/bom-routing-maps', ['bomVersionId' => $bom['id'], 'routingVersionId' => $rv['id']])->assertCreated()->json('data');
    $lines = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(fn (object $l) => (array) $l, $db->select(
        'select l.id as "bomLineId", o.id as "routingOperationId" from bom_lines l join routing_operations o on o.routing_version_id = ?
          where l.bom_version_id = ? and ((l.line_no = 10 and o.op_seq = 10) or (l.line_no = 20 and o.step_key = ?))', [$rv['id'], $bom['id'], $nutAt])));
    spa($test)->putJson("/api/v1/planning/bom-routing-maps/{$map['id']}/lines", ['lines' => $lines], ['If-Match' => '"'.$map['version'].'"'])->assertOk();
    spa($test)->postJson("/api/v1/planning/bom-routing-maps/{$map['id']}/actions/submit")->assertOk();
    rtSwitch($test, $t, 'CSA');
    spa($test)->postJson("/api/v1/planning/bom-routing-maps/{$map['id']}/actions/approve")->assertOk();
    psClear();
}

/** A released work order of the part. Ends signed in as a CSA. */
function psOrder(object $test, array $t, array $s, array $body = []): array
{
    rtSwitch($test, $t, 'PPC');
    $wo = spa($test)->postJson('/api/v1/planning/work-orders', $body + ['plantId' => $s['plant'], 'itemId' => $s['item']['id'], 'qty' => '1000',
        'dueDate' => rtDayFrom($s['today'], 5), 'reasonCode' => 'NO_MPS_YET'])->assertCreated()->json('data');
    $sent = woAct($test, $wo['id'], 'submit', $wo['version'])->assertOk()->json('data');
    rtSwitch($test, $t, 'CSA');
    psClear();

    return woAct($test, $wo['id'], 'release', $sent['version'])->assertOk()->json('data');
}

/** @return list<array<string, mixed>> the processes of a work order */
function psStages(array $t, string $wo): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(fn (object $r) => (array) $r, $db->select(
        'select s.id, s.stage_no, s.op_seq, w.code as wc, i.code as makes, s.output_item_id from work_order_stages s join work_centers w on w.id = s.work_center_id
           left join items i on i.id = s.output_item_id where s.work_order_id = ? order by s.stage_no', [$wo])));
}

/** Material of the work order to one of its lines. Signed in as materials. */
function psIssue(object $test, array $f, array $lines, string $key, string $wc = 'wc', ?string $wo = null)
{
    return spa($test)->postJson('/api/v1/inventory/material-issues', ['workOrderId' => $wo ?? $f['wo']['id'], 'workCenterId' => $f[$wc]['id'],
        'lines' => array_map(fn (array $l) => ['fromLocationId' => $f['rack']] + $l, $lines)], ['Idempotency-Key' => $key]);
}

/** A run of a process of the work order, by its number. Signed in as a production leader. */
function psRun(object $test, array $t, array $f, int $stage, ?string $wo = null)
{
    $s = psStages($t, $wo ?? $f['wo']['id'])[$stage - 1];

    return spa($test)->postJson('/api/v1/production/runs', ['workOrderId' => $wo ?? $f['wo']['id'], 'workCenterId' => $f[$s['wc'] === 'PRS-01' ? 'wc' : 'wc2']['id'], 'stageId' => $s['id']]);
}

/** A result: `$left` is what remains of each input, by item id => [lot, quantity left]. */
function psPost(object $test, string $run, array $left, array $output, string $key)
{
    return spa($test)->postJson('/api/v1/production/postings', $output + ['runId' => $run, 'noScrap' => true, 'consumptions' => array_map(
        fn (string $item, array $l) => ['itemId' => $item, 'lotId' => $l[0], 'method' => 'COUNTED_REMAINING', 'qty' => $l[1], 'evidence' => 'Counted'], array_keys($left), $left)], ['Idempotency-Key' => $key]);
}

/** @return array<string, string> "location / status" => quantity of an item by its code */
function psStock(array $t, string $code): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column($db->select(
        "select l.code || ' / ' || b.stock_status as k, trim_scale(sum(b.qty))::text as q from stock_balances b join locations l on l.id = b.location_id
           join items i on i.id = b.item_id where i.code = ? group by 1 having sum(b.qty) <> 0 order by 1", [$code]), 'q', 'k'));
}

/** The blanking of doc 58 §4.1: coil for 1000, 1000 good. Returns the run, the blank item and its lot; signed in as a production leader. */
function psBlanked(object $test, array $t, array $f, string $good = '1000'): array
{
    psIssue($test, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => '500']], 'ps-issue-coil')->assertCreated();
    $prl = rtSwitch($test, $t, 'PRL');
    $run = psRun($test, $t, $f, 1)->assertCreated()->json('data');
    $posted = psPost($test, $run['id'], [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => $good, 'overReportReason' => 'Thin coil'], 'ps-blank-0001')->assertCreated()->json('data');

    return ['prl' => $prl, 'blankRun' => $run, 'blankDoc' => $posted['documentId'], 'blankItem' => psStages($t, $f['wo']['id'])[0]['output_item_id'], 'blankLot' => $posted['lotId']];
}

/** Asks for the return of a process's pieces from its line. Signed in as production. */
function psReturn(object $test, array $f, string $item, string $lot, string $qty, string $key, bool $nothingLeft = false, string $wc = 'wc', ?string $wo = null)
{
    return spa($test)->postJson('/api/v1/inventory/material-returns', ['workOrderId' => $wo ?? $f['wo']['id'], 'workCenterId' => $f[$wc]['id'], 'itemId' => $item, 'lotId' => $lot, 'qty' => $qty,
        'nothingLeft' => $nothingLeft], ['Idempotency-Key' => $key]);
}

function psReceiveReturn(object $test, array $f, string $document, string $qty, string $key, array $more = [])
{
    return spa($test)->postJson("/api/v1/inventory/material-returns/{$document}/receive", $more + ['toLocationId' => $f['rack'], 'qty' => $qty], ['Idempotency-Key' => $key]);
}

/** @return list<array<string, mixed>> the listed count differences */
function psDifferences(object $test, string $filter = ''): array
{
    return spa($test)->getJson('/api/v1/query/production.count_differences?page[size]=50'.$filter)->assertOk()->json('data');
}

function psCloseRun(object $test, string $run): void
{
    $r = spa($test)->getJson("/api/v1/production/runs/{$run}")->assertOk()->json('data');
    spa($test)->postJson("/api/v1/production/runs/{$run}/actions/close", [], ['If-Match' => '"'.$r['version'].'"'])->assertOk();
}

/** Blanks an earlier work order left in a rack: the fixture's, closed since, so nobody needs them any more. Ends signed in as materials. */
function psLeftover(object $test, array $t, array $f, string $qty, string $coil): string
{
    psIssue($test, $f, [['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'qty' => $coil]], 'ps-left-issue')->assertCreated();
    rtSwitch($test, $t, 'PRL');
    $run = psRun($test, $t, $f, 1)->assertCreated()->json('data.id');
    $lot = psPost($test, $run, [$f['coil']['id'] => [$f['lot'], '0']], ['goodQty' => $qty, 'overReportReason' => 'Thin coil'], 'ps-left-blank')->assertCreated()->json('data.lotId');
    psCloseRun($test, $run);
    $asked = psReturn($test, $f, psStages($t, $f['wo']['id'])[0]['output_item_id'], $lot, $qty, 'ps-left-return')->assertCreated()->json('data.documentId');
    rtSwitch($test, $t, 'MAT');
    psClear();
    psReceiveReturn($test, $f, $asked, $qty, 'ps-left-receive')->assertCreated();
    rtSwitch($test, $t, 'PPC');
    $wo = spa($test)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->json('data');
    woAct($test, $wo['id'], 'close', $wo['version'])->assertOk();
    rtSwitch($test, $t, 'MAT');
    psClear();

    return $lot;
}

/** A validated conversion for the fixture's sheet: pieces a sheet. Ends signed in as the planner. */
function psSheetProfile(object $test, array $t, array $f, string $pieces): void
{
    psClear();
    rtSwitch($test, $t, 'SUP');
    spa($test)->putJson('/api/v1/core/items/'.$f['coil']['id'].'/material-spec', ['grade' => 'SPCC', 'thicknessMm' => 1.2, 'widthMm' => 1219, 'lengthMm' => 2438, 'densityGCm3' => 7.85])->assertSuccessful();
    $v = spa($test)->postJson('/api/v1/planning/conversion-profile-versions', ['itemId' => $f['item']['id'], 'inputItemId' => $f['coil']['id'], 'effectiveFrom' => rtDay($t)])->assertCreated()->json('data');
    $mm = fn (string $x) => ['value' => $x, 'unit' => 'mm'];
    $v = patchWith($test, '/api/v1/planning/conversion-profile-versions/'.$v['id'], ['inputs' => ['thickness_mm' => $mm('1.2'), 'width_mm' => $mm('1219'), 'length_mm' => $mm('2438'),
        'density_g_cm3' => ['value' => '7.85', 'unit' => 'g/cm3'], 'blanks_per_sheet' => ['value' => $pieces, 'unit' => 'blank/sheet'], 'parts_per_blank' => ['value' => '1', 'unit' => 'pc/blank'],
        'setup_sheets' => ['value' => '0', 'unit' => 'sheet']]], $v['version'])->assertOk()->json('data');
    spa($test)->postJson("/api/v1/planning/conversion-profile-versions/{$v['id']}/actions/submit")->assertOk();
    rtSwitch($test, $t, 'QCS');
    spa($test)->postJson("/api/v1/planning/conversion-profile-versions/{$v['id']}/actions/validate")->assertOk();
    rtSwitch($test, $t, 'PPC');
}

/** @return list<array{0: string, 1: string}> planned and from stock of each process of a work order */
function psPlan(array $t, string $wo): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(fn (object $s) => [(string) $s->p, (string) $s->f], $db->select(
        'select trim_scale(planned_qty)::text as p, trim_scale(from_stock_qty)::text as f from work_order_stages where work_order_id = ? order by stage_no', [$wo])));
}

/** @return array<string, string> what a work order must be issued, by item code */
function psNeeds(array $t, string $wo): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column($db->select(
        'select i.code, trim_scale(n.required_qty)::text as q from work_order_needs n join items i on i.id = n.item_id where n.work_order_id = ? order by n.line_no', [$wo]), 'q', 'code'));
}

/** @return list<string> the operations of the fixture's routing, in order */
function psOps(array $t, array $f): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_column($db->select('select id from routing_operations where routing_version_id = ? order by op_seq', [$f['rv']['id']]), 'id'));
}

/** A released SPK of the press line today: per line [operation number, planned]. Ends signed in as the planner. */
function psSpk(object $test, array $t, array $f, array $lines, ?string $wo = null): array
{
    rtSwitch($test, $t, 'PPC');
    $ops = psOps($t, $f);
    $spk = spa($test)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc']['id'], 'productionDate' => $f['today']])->assertCreated()->json('data');
    $spk = spa($test)->putJson("/api/v1/production/spk/{$spk['id']}", ['lines' => array_map(fn (array $l, int $i) => ['workOrderId' => $wo ?? $f['wo']['id'], 'routingOperationId' => $ops[$l[0] - 1],
        'machineId' => $f['m1']['id'], 'plannedQty' => $l[1], 'priority' => $i + 1], $lines, array_keys($lines))], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');

    return spa($test)->postJson("/api/v1/production/spk/{$spk['id']}/actions/release", [], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');
}

/** @return list<array{0: string, 1: string, 2: string}> good, done and remaining of each line of an SPK */
function psProgress(object $test, string $spk): array
{
    return array_map(fn (array $l) => [$l['progress']['goodQty'], $l['progress']['doneQty'], $l['progress']['remainingQty']], spa($test)->getJson("/api/v1/production/spk/{$spk}")->assertOk()->json('data.lines'));
}

/** A firm delivery of the part, so that Generate SPK has something to plan. Ends signed in as the planner. */
function psDemand(object $test, array $t, array $f, string $qty, string $due, ?string $customer = null): string
{
    [$customer, $part] = AccessFixtures::run($t, function (EoraPostgresConnection $db) use ($t, $f, $customer) {
        $customer ??= (string) $db->selectOne("insert into customers (tenant_id, code, name) values (?, 'OEM-D', 'Sample customer') returning id", [$t['tenant']])->id;

        return [$customer, (string) $db->selectOne("insert into customer_items (tenant_id, customer_id, item_id, customer_part_no, effective_from) values (?, ?, ?, 'D-100', '2026-01-01') returning id", [$t['tenant'], $customer, $f['item']['id']])->id];
    });
    psClear();
    rtSwitch($test, $t, 'DLV');
    $so = spa($test)->postJson('/api/v1/demand/sales-orders', ['plantId' => $f['plant'], 'customerId' => $customer])->assertCreated()->json('data');
    $so = spa($test)->putJson("/api/v1/demand/sales-orders/{$so['id']}/lines", ['lines' => [['customerItemId' => $part, 'customerPoNo' => 'GEN-PO', 'customerPoLine' => '10',
        'schedules' => [['requirementDate' => $due, 'qty' => $qty]]]]], ['If-Match' => '"'.$so['version'].'"'])->assertOk()->json('data');
    spa($test)->postJson("/api/v1/demand/sales-orders/{$so['id']}/actions/confirm", [], ['If-Match' => '"'.$so['version'].'"'])->assertOk();
    rtSwitch($test, $t, 'PPC');

    return $customer;
}

function psGenerate(object $test, array $f, string $date): array
{
    return spa($test)->postJson('/api/v1/production/spk/generate', ['plantId' => $f['plant'], 'productionDate' => $date])->assertOk()->json('data');
}

/** @return list<array{0: int, 1: string}> operation and planned pieces of a work order's SPK lines */
function psPlannedLines(array $t, string $wo): array
{
    return AccessFixtures::run($t, fn (EoraPostgresConnection $db) => array_map(fn (object $l) => [(int) $l->op_seq, (string) $l->q], $db->select(
        "select o.op_seq, trim_scale(sum(l.planned_qty))::text as q from spk_lines l join spk_headers h on h.id = l.spk_id and h.status <> 'CANCELLED' join routing_operations o on o.id = l.routing_operation_id
          where l.work_order_id = ? group by o.op_seq order by o.op_seq", [$wo])));
}
