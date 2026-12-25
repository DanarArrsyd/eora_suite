<?php

declare(strict_types=1);

use App\Modules\Production\Application\SpkPdf;
use App\Modules\Production\Application\SpkPrintData;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Import\XlsxFile;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Process\Process;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * SPK per Line, slice 3 — execution link (doc 38 §3 steps 4–6, §10 #4–#6): production starts a run from a line of a
 * released SPK; what the run posts is the line's actual (good, NG, scrap) and its remaining = planned − (good + NG); a
 * started line keeps its work order, operation and machine through revisions and never plans below what was posted; a
 * closed SPK's remaining is carried to a later day's draft once, by the planner. The SPK posts nothing.
 */

/** prFixture + a released SPK of today on PRS-01 planning op 20 of the WO on M-200, the operation that reports it (150 pcs); signed in as PPC. */
function spkExecFixture(object $test, array $t): array
{
    $f = prFixture($test, $t);
    $ppc = rtSwitch($test, $t, 'PPC');
    $op20 = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (string) $db->selectOne(
        'select o.id from routing_operations o join work_orders w on w.routing_version_id = o.routing_version_id where w.id = ? and o.op_seq = 20', [$f['wo']['id']])->id);
    $spk = spa($test)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc']['id'], 'productionDate' => $f['today']])->assertCreated()->json('data');
    $line = ['workOrderId' => $f['wo']['id'], 'routingOperationId' => $op20, 'machineId' => $f['m1']['id'], 'plannedQty' => '150', 'priority' => 1];
    $spk = spa($test)->putJson("/api/v1/production/spk/{$spk['id']}", ['lines' => [$line]], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');
    $spk = spa($test)->postJson("/api/v1/production/spk/{$spk['id']}/actions/release", [], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');

    return $f + ['ppc' => $ppc, 'op20' => $op20, 'spk' => $spk, 'line' => $line];
}

it('starts a run from a released SPK line and reads plan vs actual from its postings (doc 38 §10 #5)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = spkExecFixture($this, $t);
    $lineId = $f['spk']['lines'][0]['id'];
    expect($f['spk']['lines'][0]['progress'])->toMatchArray(['goodQty' => '0', 'doneQty' => '0', 'remainingQty' => '150', 'runs' => 0, 'started' => false]);

    signIn($this, $f['prl'], $t);
    // the run takes the line's work order, the SPK's line and the line's machine; nothing else may be named with it
    prOpen($this, $f, ['spkLineId' => $lineId])->assertStatus(422);
    $run = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $lineId])->assertCreated()->json('data');
    expect($run)->toMatchArray(['workOrderId' => $f['wo']['id'], 'workCenterId' => $f['wc']['id'], 'machineCode' => 'M-200', 'spkLineId' => $lineId,
        'spkId' => $f['spk']['id'], 'spkCode' => $f['spk']['code'], 'status' => 'OPEN']);
    prPost($this, $f, $run['id'])->assertCreated();

    // 90 good + 5 NG rework + 3 NG reject of 150 planned: 52 left; scrap is KG and never counts as pieces
    $line = spa($this)->getJson("/api/v1/production/spk/{$f['spk']['id']}")->assertOk()->json('data.lines.0');
    expect($line['progress'])->toMatchArray(['goodQty' => '90', 'ngReworkQty' => '5', 'ngRejectQty' => '3', 'scrapKg' => '6', 'doneQty' => '98',
        'remainingQty' => '52', 'runs' => 1, 'openRuns' => 1, 'openRunId' => $run['id'], 'openRunCode' => $run['code'], 'started' => true]);
    // the SPK posts nothing: stock moved only through the production posting
    expect(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (int) $db->selectOne(
        "select count(*) as n from inventory_documents where source_id = ? and doc_type = 'PRODUCTION_POSTING'", [$run['id']])->n))->toBe(1);

    // a run starts only from a line of a released SPK, and runs exactly its work order, line and machine — also through direct SQL
    rtSwitch($this, $t, 'PPC');
    $draft = spa($this)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc']['id'],
        'productionDate' => (new DateTimeImmutable($f['today']))->modify('+1 day')->format('Y-m-d')])->assertCreated()->json('data');
    $draft = spa($this)->putJson("/api/v1/production/spk/{$draft['id']}", ['lines' => [$f['line']]], ['If-Match' => '"'.$draft['version'].'"'])->assertOk()->json('data');
    signIn($this, $f['prl'], $t);
    spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $draft['lines'][0]['id']])->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    $insert = fn (string $line, ?string $machine) => fn (EoraPostgresConnection $db) => $db->insert(
        "insert into production_runs (tenant_id, plant_id, run_no, work_order_id, work_center_id, machine_id, opened_by, opened_at, spk_line_id, stage_id)
         select w.tenant_id, ?, 'RUN-X-2026-9999', w.id, ?, ?, (select c.actor from ctx_api.context() c), now(), ?, (select s.id from work_order_stages s where s.work_order_id = w.id) from work_orders w where w.id = ?",
        [$f['plant'], $f['wc']['id'], $machine, $line, $f['wo']['id']]);
    expect(fn () => asApp($t, $f['prl']['id'], $insert($draft['lines'][0]['id'], $f['m1']['id'])))->toThrow(QueryException::class, 'starts from a line of a released SPK');
    expect(fn () => asApp($t, $f['prl']['id'], $insert($lineId, null)))->toThrow(QueryException::class, 'runs its work order on its line and machine');
    // what a run was started from never changes
    expect(fn () => asApp($t, $f['prl']['id'], fn (EoraPostgresConnection $db) => $db->update('update production_runs set spk_line_id = null where id = ?', [$run['id']])))
        ->toThrow(QueryException::class);
})->group('integration', 'production');

it('keeps a started line through revisions: same work order, operation and machine, never planned below what was posted (doc 38 §10 #4)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = spkExecFixture($this, $t);
    $lineId = $f['spk']['lines'][0]['id'];
    signIn($this, $f['prl'], $t);
    $run = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $lineId])->assertCreated()->json('data');
    prPost($this, $f, $run['id'])->assertCreated();

    signIn($this, $f['ppc'], $t);
    $rev = spa($this)->postJson("/api/v1/production/spk/{$f['spk']['id']}/actions/revise", ['reason' => 'Rush order on PRS-1'], ['If-Match' => '"'.$f['spk']['version'].'"'])
        ->assertCreated()->json('data');
    $key = $rev['lines'][0]['lineKey'];
    // the revision carries the line's key: its actuals show on the revision too
    expect($key)->toBe($f['spk']['lines'][0]['lineKey'])->and($rev['lines'][0]['progress']['doneQty'])->toBe('98');
    $save = fn (array $lines) => spa($this)->putJson("/api/v1/production/spk/{$rev['id']}", ['lines' => $lines],
        ['If-Match' => '"'.spa($this)->getJson("/api/v1/production/spk/{$rev['id']}")->json('data.version').'"']);
    $save([['lineKey' => $key, 'plannedQty' => '90'] + $f['line']])->assertStatus(422)->assertJsonValidationErrors('lines.0.plannedQty');
    // setup and QC sample minutes stay too: only quantity, priority, shift and note change (Codex on #114)
    $save([['lineKey' => $key, 'setupMinutes' => 45] + $f['line']])->assertStatus(422)->assertJsonValidationErrors('lines.0.setupMinutes');
    $save([['lineKey' => $key, 'qcSampleMinutes' => 10] + $f['line']])->assertStatus(422)->assertJsonValidationErrors('lines.0.setupMinutes');
    // a key names a line of this SPK or of the one it revises only
    $save([['lineKey' => '01900000-0000-7000-8000-000000000001'] + $f['line']])->assertStatus(422)->assertJsonValidationErrors('lines.0.lineKey');

    // replacing the started line by a new one saves (the planner may be mid-edit) but never releases
    $draft = $save([['plannedQty' => '200'] + $f['line']])->assertOk()->json('data');
    spa($this)->postJson("/api/v1/production/spk/{$rev['id']}/actions/release", [], ['If-Match' => '"'.$draft['version'].'"'])
        ->assertStatus(409)->assertJsonPath('title', 'Started line removed');
    $draft = $save([['lineKey' => $key, 'plannedQty' => '120', 'priority' => 2] + $f['line']])->assertOk()->json('data');
    expect($draft['lines'][0]['progress'])->toMatchArray(['doneQty' => '98', 'remainingQty' => '22']);
    $released = spa($this)->postJson("/api/v1/production/spk/{$rev['id']}/actions/release", [], ['If-Match' => '"'.$draft['version'].'"'])->assertOk()->json('data');
    expect($released['lines'][0])->toMatchArray(['lineKey' => $key, 'plannedQty' => '120'])->and($released['lines'][0]['progress']['runs'])->toBe(1);

    // the database repeats the rules for a planner writing SQL directly
    $rev3 = spa($this)->postJson("/api/v1/production/spk/{$rev['id']}/actions/revise", ['reason' => 'Check the guards'], ['If-Match' => '"'.$released['version'].'"'])
        ->assertCreated()->json('data');
    $line = fn (string $spk, ?string $k, string $qty) => fn (EoraPostgresConnection $db) => $db->insert(
        'insert into spk_lines (tenant_id, spk_id, line_no, work_order_id, routing_operation_id, machine_id, planned_qty, line_key, setup_minutes)
         values ((select c.tenant from ctx_api.context() c), ?, 7, ?, ?, ?, ?, coalesce(?::uuid, uuidv7()), (select std_setup_minutes from routing_operations where id = ?))',
        [$spk, $f['wo']['id'], $f['op20'], $f['m1']['id'], $qty, $k, $f['op20']]);
    asApp($t, $f['ppc']['id'], fn (EoraPostgresConnection $db) => $db->delete('delete from spk_lines where spk_id = ?', [$rev3['id']]));
    expect(fn () => asApp($t, $f['ppc']['id'], $line($rev3['id'], $key, '50')))->toThrow(QueryException::class, 'plans no less than the good and NG pieces');
    // the started line's setup (the routing's, as saved) is kept by the database too: SQL inserting another setup is refused
    expect(fn () => asApp($t, $f['ppc']['id'], fn (EoraPostgresConnection $db) => $db->insert(
        'insert into spk_lines (tenant_id, spk_id, line_no, work_order_id, routing_operation_id, machine_id, planned_qty, setup_minutes, line_key)
         values ((select c.tenant from ctx_api.context() c), ?, 8, ?, ?, ?, 500, 5, ?)', [$rev3['id'], $f['wo']['id'], $f['op20'], $f['m1']['id'], $key])))
        ->toThrow(QueryException::class, 'keeps its work order, operation, machine, setup and QC sample minutes');
    // a key of another day's SPK is never borrowed to take over its actuals
    $other = spa($this)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc']['id'],
        'productionDate' => (new DateTimeImmutable($f['today']))->modify('+2 day')->format('Y-m-d')])->assertCreated()->json('data');
    expect(fn () => asApp($t, $f['ppc']['id'], $line($other['id'], $key, '500')))->toThrow(QueryException::class, 'continues only a line of the SPK it revises');
    // a revision released by SQL without the started line (only another, new line) is refused
    expect(fn () => asApp($t, $f['ppc']['id'], function (EoraPostgresConnection $db) use ($rev3, $line) {
        $line($rev3['id'], null, '10')($db);
        $db->update("update spk_headers set status = 'SUPERSEDED' where id = (select previous_id from spk_headers where id = ?)", [$rev3['id']]);
        $db->update("update spk_headers set status = 'RELEASED', spk_no = (select spk_no from spk_headers h where h.id = spk_headers.previous_id),
                     released_by = (select c.actor from ctx_api.context() c), released_at = now() where id = ?", [$rev3['id']]);
    }))->toThrow(QueryException::class, 'keeps every SPK line production started');
})->group('integration', 'production');

it('refuses a second run on a line while one is open, also through a revision, in the service and in the database', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = spkExecFixture($this, $t);
    $start = fn (string $line) => spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $line]);
    $insert = fn (string $line) => fn () => asApp($t, $f['prl']['id'], fn (EoraPostgresConnection $db) => $db->insert(
        "insert into production_runs (tenant_id, plant_id, run_no, work_order_id, work_center_id, machine_id, opened_by, opened_at, spk_line_id, stage_id)
         select w.tenant_id, ?, 'RUN-SQL-0001', w.id, ?, ?, (select c.actor from ctx_api.context() c), now(), ?, (select s.id from work_order_stages s where s.work_order_id = w.id) from work_orders w where w.id = ?",
        [$f['plant'], $f['wc']['id'], $f['m1']['id'], $line, $f['wo']['id']]));
    $runs = fn () => AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (int) $db->selectOne('select count(*) as n from production_runs')->n);
    $line = $f['spk']['lines'][0]['id'];

    signIn($this, $f['prl'], $t);
    $run = $start($line)->assertCreated()->json('data');
    $start($line)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION')
        ->assertJsonPath('detail', "{$run['code']} is already open on this SPK line. Go on with it, or close or cancel it first.");
    expect($insert($line))->toThrow(QueryException::class, 'one open run at a time');

    // the revision in force carries the same line: its open run still counts
    signIn($this, $f['ppc'], $t);
    $rev = spa($this)->postJson("/api/v1/production/spk/{$f['spk']['id']}/actions/revise", ['reason' => 'Rush order'], ['If-Match' => '"'.$f['spk']['version'].'"'])->assertCreated()->json('data');
    $rev = spa($this)->postJson("/api/v1/production/spk/{$rev['id']}/actions/release", [], ['If-Match' => '"'.$rev['version'].'"'])->assertOk()->json('data');
    signIn($this, $f['prl'], $t);
    $start($rev['lines'][0]['id'])->assertStatus(409)->assertJsonPath('title', 'Run already open');
    expect($insert($rev['lines'][0]['id']))->toThrow(QueryException::class, 'one open run at a time');
    expect($runs())->toBe(1);

    // a cancelled or a closed run leaves the line free again; a run without an SPK line is not this line's
    spa($this)->postJson("/api/v1/production/runs/{$run['id']}/actions/cancel", ['reason' => 'Wrong die'], ['If-Match' => '"'.$run['version'].'"'])->assertOk();
    prOpen($this, $f)->assertCreated();
    $second = $start($rev['lines'][0]['id'])->assertCreated()->json('data');
    prPost($this, $f, $second['id'])->assertCreated();
    $second = spa($this)->getJson("/api/v1/production/runs/{$second['id']}")->json('data');
    spa($this)->postJson("/api/v1/production/runs/{$second['id']}/actions/close", [], ['If-Match' => '"'.$second['version'].'"'])->assertOk();
    $start($rev['lines'][0]['id'])->assertCreated();
})->group('integration', 'production');

it('opens one run when two people start the same line at once (two processes)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = spkExecFixture($this, $t);
    $line = $f['spk']['lines'][0]['id'];
    signIn($this, $f['prl'], $t);
    $other = new Process([PHP_BINARY, base_path('tests/Support/run_and_hold.php'), $t['tenant'], $f['prl']['id'], $line, '1.5'], base_path(), array_filter($_ENV + getenv(), is_scalar(...)));
    $other->start();
    $other->waitUntil(fn ($type, $out) => str_contains($out, 'started'));
    expect($other->isRunning())->toBeTrue($other->getErrorOutput().$other->getOutput());

    $mine = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $line]);
    $other->wait();
    expect($other->getOutput())->toContain('committed');
    $mine->assertStatus(409)->assertJsonPath('title', 'Run already open');
    expect(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (int) $db->selectOne('select count(*) as n from production_runs where spk_line_id = ?', [$line])->n))->toBe(1);
})->group('integration', 'production');

it('carries the remaining of a closed SPK to a later day once, never while its run is open (doc 38 §10 #6)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = spkExecFixture($this, $t);
    signIn($this, $f['prl'], $t);
    $run = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $f['spk']['lines'][0]['id']])->assertCreated()->json('data');
    prPost($this, $f, $run['id'])->assertCreated();

    signIn($this, $f['ppc'], $t);
    $tomorrow = (new DateTimeImmutable($f['today']))->modify('+1 day')->format('Y-m-d');
    // only a closed SPK carries over
    spa($this)->postJson("/api/v1/production/spk/{$f['spk']['id']}/actions/carry-over", ['productionDate' => $tomorrow], ['If-Match' => '"'.$f['spk']['version'].'"'])
        ->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    $closed = spa($this)->postJson("/api/v1/production/spk/{$f['spk']['id']}/actions/close", [], ['If-Match' => '"'.$f['spk']['version'].'"'])->assertOk()->json('data');
    $carry = fn (string $day) => spa($this)->postJson("/api/v1/production/spk/{$f['spk']['id']}/actions/carry-over", ['productionDate' => $day], ['If-Match' => '"'.$closed['version'].'"']);
    // the run started from the line is still open: what is left is not known yet
    $carry($tomorrow)->assertStatus(409)->assertJsonPath('detail', "{$run['code']} is still open on this SPK. Close or cancel it before carrying the rest over.");

    signIn($this, $f['prl'], $t);
    $run = spa($this)->getJson("/api/v1/production/runs/{$run['id']}")->json('data');
    spa($this)->postJson("/api/v1/production/runs/{$run['id']}/actions/close", [], ['If-Match' => '"'.$run['version'].'"'])->assertOk();

    signIn($this, $f['ppc'], $t);
    $carry($f['today'])->assertStatus(422)->assertJsonValidationErrors('productionDate');
    $next = $carry($tomorrow)->assertCreated()->assertJsonPath('meta.carried', 1)->assertJsonPath('meta.carriedFrom', $f['spk']['code'])->json('data');
    expect($next)->toMatchArray(['status' => 'DRAFT', 'productionDate' => $tomorrow, 'note' => "Carry-over from {$f['spk']['code']}"])
        ->and($next['lines'][0])->toMatchArray(['workOrderId' => $f['wo']['id'], 'machineId' => $f['m1']['id'], 'plannedQty' => '52', 'carriedFromSpk' => $f['spk']['code']])
        ->and($next['lines'][0]['lineKey'])->not->toBe($f['spk']['lines'][0]['lineKey'])
        ->and($next['lines'][0]['progress']['remainingQty'])->toBe('52');
    // carried once: a second carry-over finds nothing left to move, and nothing is ever moved without the planner
    $carry($tomorrow)->assertStatus(409)->assertJsonPath('code', 'NOTHING_TO_CARRY');
    expect(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (int) $db->selectOne('select count(*) as n from spk_lines where carried_from_key is not null')->n))->toBe(1);
    // the carried line keeps its origin when the planner saves the draft
    $saved = spa($this)->putJson("/api/v1/production/spk/{$next['id']}", ['lines' => [['lineKey' => $next['lines'][0]['lineKey'], 'plannedQty' => '60'] + $f['line']]],
        ['If-Match' => '"'.$next['version'].'"'])->assertOk()->json('data');
    expect($saved['lines'][0])->toMatchArray(['plannedQty' => '60', 'carriedFromSpk' => $f['spk']['code']]);
    // a planner cannot pretend a line was carried from an SPK that is still open or of a later day
    expect(fn () => asApp($t, $f['ppc']['id'], fn (EoraPostgresConnection $db) => $db->insert(
        'insert into spk_lines (tenant_id, spk_id, line_no, work_order_id, routing_operation_id, machine_id, planned_qty, carried_from_key)
         values ((select c.tenant from ctx_api.context() c), ?, 9, ?, ?, ?, 1, ?)', [$next['id'], $f['wo']['id'], $f['op20'], $f['m1']['id'], $next['lines'][0]['lineKey']])))
        ->toThrow(QueryException::class, 'carries over from a closed SPK');
    // the database carries a source line once: a second draft line taking the same remaining is refused (Codex on #114)
    $later = spa($this)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc']['id'],
        'productionDate' => (new DateTimeImmutable($f['today']))->modify('+2 day')->format('Y-m-d')])->assertCreated()->json('data');
    expect(fn () => asApp($t, $f['ppc']['id'], fn (EoraPostgresConnection $db) => $db->insert(
        'insert into spk_lines (tenant_id, spk_id, line_no, work_order_id, routing_operation_id, machine_id, planned_qty, setup_minutes, carried_from_key)
         values ((select c.tenant from ctx_api.context() c), ?, 1, ?, ?, ?, 52, (select std_setup_minutes from routing_operations where id = ?), ?)',
        [$later['id'], $f['wo']['id'], $f['op20'], $f['m1']['id'], $f['op20'], $f['spk']['lines'][0]['lineKey']])))
        ->toThrow(QueryException::class, 'carried over once');
})->group('integration', 'production');

it('refuses to release a revision whose line was changed before production started it on the released SPK (Codex on #114)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = spkExecFixture($this, $t);
    // the planner drafts a revision with other setup minutes while nothing has run yet: allowed then
    $rev = spa($this)->postJson("/api/v1/production/spk/{$f['spk']['id']}/actions/revise", ['reason' => 'New die setup'], ['If-Match' => '"'.$f['spk']['version'].'"'])
        ->assertCreated()->json('data');
    $rev = spa($this)->putJson("/api/v1/production/spk/{$rev['id']}", ['lines' => [['lineKey' => $rev['lines'][0]['lineKey'], 'setupMinutes' => 45] + $f['line']]],
        ['If-Match' => '"'.$rev['version'].'"'])->assertOk()->json('data');
    // production starts the line on the SPK still in force
    signIn($this, $f['prl'], $t);
    spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $f['spk']['lines'][0]['id']])->assertCreated();

    signIn($this, $f['ppc'], $t);
    spa($this)->postJson("/api/v1/production/spk/{$rev['id']}/actions/release", [], ['If-Match' => '"'.$rev['version'].'"'])
        ->assertStatus(409)->assertJsonPath('title', 'Started line changed');
    expect(fn () => asApp($t, $f['ppc']['id'], function (EoraPostgresConnection $db) use ($f, $rev) {
        $db->update("update spk_headers set status = 'SUPERSEDED' where id = ?", [$f['spk']['id']]);
        $db->update("update spk_headers set status = 'RELEASED', spk_no = ?, released_by = (select c.actor from ctx_api.context() c), released_at = now() where id = ?",
            [$f['spk']['code'], $rev['id']]);
    }))->toThrow(QueryException::class, 'keeps its work order, operation, machine, setup and QC sample minutes');
})->group('integration', 'production');

it('exports one SPK as an Excel sheet in the SPK LINE form, with plan vs actual, inside the reader scope (doc 38 slice 4)', function () {
    $t = TenantFixtures::provision();
    $other = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = spkExecFixture($this, $t);
    signIn($this, $f['prl'], $t);
    $run = spa($this)->postJson('/api/v1/production/runs', ['spkLineId' => $f['spk']['lines'][0]['id']])->assertCreated()->json('data');
    prPost($this, $f, $run['id'])->assertCreated();

    $res = spa($this)->get("/api/v1/production/spk/{$f['spk']['id']}/export")->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    expect((string) $res->headers->get('Content-Disposition'))->toContain($f['spk']['code'].'.xlsx');
    $file = $res->baseResponse->getFile()->getPathname();
    $rows = array_map(static fn (array $r) => $r[1], iterator_to_array(XlsxFile::rows($file), false));
    $flat = array_merge(...$rows);
    expect($flat)->toContain($f['spk']['code'], 'Prepared by (PPIC)', 'Received by (Production)', 'Acknowledged by (HR)', $f['wo']['code'], 'M-200');
    // the line: planned 150, made 98 (90 good + 8 NG), remaining 52
    $line = collect($rows)->first(fn (array $r) => in_array($f['wo']['code'], $r, true));
    expect([$line[10], $line[15], $line[16], $line[17], $line[18]])->toBe(['150', '98', '90', '8', '52']);

    // another tenant's reader never gets it
    AccessFixtures::roles($other);
    orgUser($this, $other, 'PRL');
    spa($this)->get("/api/v1/production/spk/{$f['spk']['id']}/export")->assertNotFound();
})->group('integration', 'production');

it('prints one SPK as a PDF with the company logo, the printed line and a watermark while not released (doc 38 slice 4, D-150)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = spkExecFixture($this, $t);
    $company = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne('select p.company_id from plants p where p.id = ?', [$f['plant']])->company_id);

    // without a logo: the company name heads the page
    signIn($this, $f['prl'], $t);
    $res = spa($this)->get("/api/v1/production/spk/{$f['spk']['id']}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr((string) $res->getContent(), 0, 5))->toBe('%PDF-')
        ->and((string) $res->headers->get('Content-Disposition'))->toContain($f['spk']['code'].'.pdf');

    // the page as rendered: logo embedded (no remote fetch), printed line, no watermark for the released SPK
    orgUser($this, $t, 'SUP');
    $png = imagecreatetruecolor(400, 100);
    ob_start();
    imagepng($png);
    $v = spa($this)->getJson("/api/v1/query/core.companies?filter[id]={$company}")->json('data.0.version');
    spa($this)->put("/api/v1/core/companies/{$company}/logo", ['logo' => UploadedFile::fake()->createWithContent('l.png', (string) ob_get_clean())], ['If-Match' => '"'.$v.'"'])->assertOk();
    $logo = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => base64_decode((string) $db->selectOne("select encode(logo_png, 'base64') as l from companies where id = ?", [$company])->l));
    // the form of the line: per-line extras (part no, material, pcs per sheet/stroke) read from the work order and its BOM
    // a part number that ended before the SPK's date is not printed, even when it sorts first
    $partNo = AccessFixtures::run($t, function (EoraPostgresConnection $db) use ($f): string {
        $wo = $db->selectOne('select w.tenant_id, w.item_id, w.production_customer_id from spk_lines sl join work_orders w on w.id = sl.work_order_id where sl.id = ?',
            [$f['spk']['lines'][0]['id']]);
        $db->insert("insert into customer_items (tenant_id, customer_id, item_id, customer_part_no, effective_from, effective_to)
                     select ?, ci.customer_id, ci.item_id, 'A-OLD', '2020-01-01', '2020-12-31' from customer_items ci where ci.item_id = ? and ci.status = 'ACTIVE' limit 1",
            [$wo->tenant_id, $wo->item_id]);

        return (string) $db->selectOne("select customer_part_no from customer_items where item_id = ? and customer_part_no <> 'A-OLD' order by effective_from desc limit 1", [$wo->item_id])->customer_part_no;
    });
    $extras = AccessFixtures::run($t, fn (EoraPostgresConnection $db) => SpkPrintData::extras($db, $f['spk']['lines']));
    expect(array_keys($extras))->toEqualCanonicalizing(array_map(fn (array $l) => $l['id'], $f['spk']['lines']))
        ->and($extras[$f['spk']['lines'][0]['id']]['partNo'])->toBe($partNo);
    $html = view('pdf.spk', SpkPdf::viewData($f['spk'], 'PT Test', $logo, 'Planner', new DateTimeZone('Asia/Jakarta'), extras: $extras))->render();
    expect($html)->toContain('data:image/png;base64,', 'Printed on ', ' by Planner · Generated by EORA', $f['spk']['code'],
        'PRODUCTION WORK ORDER (SPK)', 'USED CAPACITY (h)', 'ABSENT OPERATORS', 'PREPARED BY', 'ACKNOWLEDGED BY')
        ->not->toContain('class="watermark"')
        ->not->toContain('http://')->not->toContain('https://');
    // a line with more machines than the page can label: only the machines with work on the SPK get a column,
    // each wide enough for its code, and every column keeps a positive width
    $many = array_map(fn (int $i) => ['id' => "m{$i}", 'code' => sprintf('M-%03d', $i), 'name' => 'Press'], range(1, 60));
    $data = SpkPdf::viewData($f['spk'], 'PT Test', null, 'Planner', new DateTimeZone('UTC'), machines: $many);
    $planned = array_values(array_unique(array_map(fn (array $l) => (string) $l['machineId'], $f['spk']['lines'])));
    expect(array_keys($data['columns']))->toEqualCanonicalizing($planned);
    $wide = view('pdf.spk', $data)->render();
    preg_match_all('/width: (-?[0-9.]+)%/', $wide, $w);
    expect(min(array_map('floatval', $w[1])))->toBeGreaterThan(0.0)
        ->and($wide)->not->toContain('M-001');
    // work on more machines than that: one TIME (h) column in the grid, capacity table and chart in blocks of 12 machines
    $busy = $f['spk'];
    $busy['lines'] = array_map(fn (int $i) => array_merge($f['spk']['lines'][0], ['id' => "l{$i}", 'machineId' => "m{$i}",
        'machineCode' => sprintf('M-%03d', $i)]), range(1, 20));
    $data = SpkPdf::viewData($busy, 'PT Test', null, 'Planner', new DateTimeZone('UTC'), machines: $many);
    expect($data['columns'])->toHaveCount(20);
    $wide = view('pdf.spk', $data)->render();
    preg_match_all('/width: (-?[0-9.]+)%/', $wide, $w);
    expect(min(array_map('floatval', $w[1])))->toBeGreaterThan(2.0)
        ->and($wide)->toContain('TIME (h)', '>M-001<', '>M-016<', '>M-017<', '>M-020<')
        ->and(substr_count($wide, '<th class="l" style="width: 44pt;">MACHINE</th>'))->toBe(2)
        // each code in a 12-machine block is sized to its cell: 5 bold characters in (183pt ÷ 12 − 4pt) ≈ 3.3pt
        ->and($wide)->toMatch('/<th style="font-size: 3\.[0-9]pt;">M-001<\/th>/');
    // long machine codes (up to 20 characters): fewer machines a block, so each code fits its cell at the 3.2pt floor
    $long = $busy;
    $long['lines'] = array_map(fn (array $l) => array_merge($l, ['machineCode' => 'PRS-MACHINE-'.substr($l['machineCode'], 2)]), $busy['lines']);
    $wide = view('pdf.spk', SpkPdf::viewData($long, 'PT Test', null, 'Planner', new DateTimeZone('UTC')))->render();
    expect(substr_count($wide, '<th class="l" style="width: 44pt;">MACHINE</th>'))->toBe(5)
        ->and($wide)->toContain('>PRS-MACHINE-020<');
    // a draft prints DRAFT across the page
    signIn($this, $f['ppc'], $t);
    $draft = spa($this)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc']['id'],
        'productionDate' => (new DateTimeImmutable($f['today']))->modify('+1 day')->format('Y-m-d')])->assertCreated()->json('data');
    spa($this)->get("/api/v1/production/spk/{$draft['id']}/pdf")->assertOk();
    $draftDetail = spa($this)->getJson("/api/v1/production/spk/{$draft['id']}")->json('data');
    expect(view('pdf.spk', SpkPdf::viewData($draftDetail, 'PT Test', null, 'Planner', new DateTimeZone('UTC')))->render())->toContain('class="watermark">DRAFT<');

    // another tenant's reader never gets it
    $other = TenantFixtures::provision();
    AccessFixtures::roles($other);
    orgUser($this, $other, 'PRL');
    spa($this)->get("/api/v1/production/spk/{$f['spk']['id']}/pdf")->assertNotFound();
})->group('integration', 'production');
