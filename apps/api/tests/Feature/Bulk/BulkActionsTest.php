<?php

declare(strict_types=1);

use App\Platform\Bulk\BulkTargets;
use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A18, doc 55 D-166: bulk actions. Select all resolves the list's own rows (same filters and scope) as ids with versions;
 * a bulk action runs each row like the single action, in its own savepoint, and answers per row.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

function bkRun(object $test, string $resource, string $action, array $rows, ?string $reason = null, string $key = 'bulk-key-0001')
{
    return spa($test)->postJson("/api/v1/bulk/{$resource}/actions/{$action}", ['rows' => $rows] + ($reason === null ? [] : ['reason' => $reason]),
        ['Idempotency-Key' => $key]);
}

/** @return list<array{id: string, version: int, status: string}> */
function bkSelect(object $test, string $resource, string $query = '')
{
    return spa($test)->getJson("/api/v1/bulk/{$resource}/selection{$query}")->assertOk()->json('data');
}

it('submits and releases many work orders at once, row by row, with a stale row refused alone (M-1..M-4)', function () {
    $s = woFixture($this, $this->t);
    foreach ([1, 2, 3] as $n) {
        woCreate($this, $s, ['qty' => (string) (100 * $n)])->assertCreated();
    }
    $drafts = bkSelect($this, 'planning.work_orders', '?filter[status]=DRAFT');
    expect($drafts)->toHaveCount(3);
    $rows = array_map(fn ($r) => ['id' => $r['id'], 'version' => $r['version']], $drafts);

    bkRun($this, 'planning.work_orders', 'submit', $rows)->assertOk()
        ->assertJsonPath('data.done', 3)->assertJsonPath('data.failed', 0)->assertJsonPath('data.results.0.status', 'SUBMITTED');
    // the planner never releases what they asked for: each row says so, nothing else breaks
    $asked = array_map(fn ($r) => ['id' => $r['id'], 'version' => $r['version']], bkSelect($this, 'planning.work_orders', '?filter[status]=SUBMITTED'));
    AccessFixtures::grant($this->t, AccessFixtures::userId($this->t, spa($this)->getJson('/api/v1/auth/me')->json('user.email')), 'CSA');
    $own = bkRun($this, 'planning.work_orders', 'release', $asked, key: 'bulk-key-0002')->assertOk()->json('data');
    expect($own['done'])->toBe(0)->and($own['failed'])->toBe(3)->and($own['results'][0]['code'])->toBe('SOD_VIOLATION');

    rtSwitch($this, $this->t, 'CSA');
    $asked[1]['version']++; // a row changed since it was selected
    $result = bkRun($this, 'planning.work_orders', 'release', $asked, key: 'bulk-key-0003')->assertOk()->json('data');
    expect($result['done'])->toBe(2)->and($result['failed'])->toBe(1)
        ->and($result['results'][1])->toMatchArray(['ok' => false, 'code' => 'PRECONDITION_FAILED'])
        ->and($result['results'][0]['status'])->toBe('RELEASED');

    // the same key and body answer the stored result; nothing runs twice
    bkRun($this, 'planning.work_orders', 'release', $asked, key: 'bulk-key-0003')->assertOk()
        ->assertJsonPath('data.replayed', true)->assertJsonPath('data.done', 2);
    bkRun($this, 'planning.work_orders', 'release', array_slice($asked, 0, 1), key: 'bulk-key-0003')->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (int) $db->selectOne(
        "select count(*) as n from audit_events where action = 'work_order.released'",
    )->n))->toBe(2);
});

it('asks one reason for returning many, needs a key, and refuses rows outside the caller\'s plants (M-2, M-3)', function () {
    $s = woFixture($this, $this->t);
    woCreate($this, $s)->assertCreated();
    $draft = bkSelect($this, 'planning.work_orders', '?filter[status]=DRAFT')[0];
    $submitted = bkRun($this, 'planning.work_orders', 'submit', [['id' => $draft['id'], 'version' => $draft['version']]])->assertOk()->json('data.results.0');
    expect($submitted['ok'])->toBeTrue();
    $row = bkSelect($this, 'planning.work_orders', '?filter[status]=SUBMITTED')[0];
    $rows = [['id' => $row['id'], 'version' => $row['version']]];

    // an approver bound to the other plant sees none of it and cannot act on it
    rtSwitch($this, $this->t, 'CSA', ['PLANT', $this->t['plants'][1]]);
    expect(bkSelect($this, 'planning.work_orders'))->toBe([]);
    bkRun($this, 'planning.work_orders', 'return', $rows, 'Wrong due date', 'bulk-key-0010')->assertOk()
        ->assertJsonPath('data.failed', 1)->assertJsonPath('data.results.0.code', 'NOT_FOUND');
    // a wrong version says nothing either: not found before any version is compared or any row locked
    bkRun($this, 'planning.work_orders', 'return', [['id' => $row['id'], 'version' => $row['version'] + 7]], 'Wrong due date', 'bulk-key-0015')->assertOk()
        ->assertJsonPath('data.results.0.code', 'NOT_FOUND');
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (int) $db->selectOne(
        "select count(*) as n from security_events where action = 'access.not_found' and resource = 'planning.work_orders'",
    )->n))->toBe(2);

    // a role without the work order approval is refused on every row, as for the single action
    rtSwitch($this, $this->t, 'INV');
    expect(bkRun($this, 'planning.work_orders', 'release', $rows, key: 'bulk-key-0014')->assertOk()->json('data.results.0.code'))->toBe('FORBIDDEN');

    rtSwitch($this, $this->t, 'CSA');
    bkRun($this, 'planning.work_orders', 'return', $rows, null, 'bulk-key-0011')->assertStatus(422);
    spa($this)->postJson('/api/v1/bulk/planning.work_orders/actions/return', ['rows' => $rows, 'reason' => 'Wrong due date'])->assertStatus(400)
        ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REQUIRED');
    bkRun($this, 'planning.work_orders', 'explode', $rows, null, 'bulk-key-0012')->assertNotFound();
    bkRun($this, 'planning.work_orders', 'return', $rows, 'Wrong due date', 'bulk-key-0013')->assertOk()
        ->assertJsonPath('data.done', 1)->assertJsonPath('data.results.0.status', 'DRAFT');
});

it('lets the Supervisor submit and approve many BOM versions in one call in single-operator mode (S-3 with M-2)', function () {
    $s = woFixture($this, $this->t);
    rtSwitch($this, $this->t, 'SUP');
    $pcs = (string) AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne("select id from uoms where code = 'PCS'")->id);
    $made = [];
    foreach (['BRK-201', 'BRK-202'] as $code) {
        $item = spa($this)->postJson('/api/v1/core/items', ['code' => $code, 'name' => "Bracket {$code}", 'itemType' => 'FINISHED', 'baseUomId' => $pcs])->assertCreated()->json('data');
        $made[] = $v = spa($this)->postJson('/api/v1/planning/bom-versions', ['itemId' => $item['id'], 'effectiveFrom' => rtDay($this->t, 1)])->assertCreated()->json('data');
        spa($this)->putJson('/api/v1/planning/bom-versions/'.$v['id'].'/lines', ['lines' => [
            ['lineNo' => 10, 'componentItemId' => $s['coil']['id'], 'grossQtyPer' => '0.5', 'uomId' => $s['coil']['baseUomId']],
        ]], ['If-Match' => '"'.$v['version'].'"'])->assertOk();
    }
    $made = array_map(fn ($v) => spa($this)->getJson('/api/v1/query/planning.bom_versions?filter[id]='.$v['id'])->assertOk()->json('data.0'), $made);
    $rows = array_map(fn ($v) => ['id' => $v['id'], 'version' => $v['version']], $made);

    // off: submitted, never approved by their author
    $off = bkRun($this, 'planning.bom_versions', 'submit_approve', $rows)->assertOk()->json('data');
    expect($off['done'])->toBe(0)->and($off['results'][0]['code'])->toBe('SOD_VIOLATION');
    expect(array_column(bkSelect($this, 'planning.bom_versions', '?filter[status]=DRAFT'), 'id'))->toContain($made[0]['id'], $made[1]['id']);

    spa($this)->putJson('/api/v1/core/single-operator-mode', ['enabled' => true, 'reason' => 'Owner works alone'])->assertOk();
    $on = bkRun($this, 'planning.bom_versions', 'submit_approve', $rows, key: 'bulk-key-0020')->assertOk()->json('data');
    expect($on['done'])->toBe(2)->and(array_column($on['results'], 'status'))->toBe(['APPROVED', 'APPROVED']);
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (int) $db->selectOne("select count(*) as n from self_approvals where subject_type = 'bom_version'")->n))->toBe(2);
});

it('acts on a routing\'s waiting version from the routing list, naming the routing row', function () {
    orgUser($this, $this->t, 'SUP');
    $s = rtSetup($this, $this->t);
    [$routing, $v] = rtDraft($this, $this->t, $s);
    $sel = bkSelect($this, 'planning.routings', '?filter[id][]='.$routing['id']);
    expect($sel)->toHaveCount(1)->and($sel[0])->toMatchArray(['id' => $v['id'], 'status' => 'DRAFT', 'rowId' => $routing['id']])
        ->and($sel[0]['label'])->toContain('R1');
    bkRun($this, 'planning.routings', 'submit', [['id' => $sel[0]['id'], 'version' => $sel[0]['version']]])->assertOk()
        ->assertJsonPath('data.done', 1)->assertJsonPath('data.results.0.status', 'SUBMITTED');

    rtSwitch($this, $this->t, 'CSA');
    $sel = bkSelect($this, 'planning.routings', '?filter[id][]='.$routing['id']);
    bkRun($this, 'planning.routings', 'approve', [['id' => $sel[0]['id'], 'version' => $sel[0]['version']]], key: 'bulk-key-0040')->assertOk()
        ->assertJsonPath('data.done', 1)->assertJsonPath('data.results.0.status', 'APPROVED');
});

it('runs every row action without middleware beyond the bulk route\'s own', function () {
    $bulk = Route::getRoutes()->getByName('v1.bulk.run')->gatherMiddleware();
    foreach (BulkTargets::resources() as $resource) {
        $target = BulkTargets::of($resource);
        foreach (array_merge(...array_values($target['actions'])) as $step) {
            $route = Route::getRoutes()->getByName("{$target['routes']}.{$step}");
            expect($route)->not->toBeNull()->and(array_diff($route->gatherMiddleware(), $bulk))->toBe([]);
        }
    }
});

it('caps a call at 500 rows and answers only the lists it knows', function () {
    orgUser($this, $this->t, 'SUP');
    $rows = array_map(fn () => ['id' => (string) Str::uuid(), 'version' => 1], range(1, 501));
    bkRun($this, 'planning.work_orders', 'submit', $rows)->assertStatus(422);
    spa($this)->getJson('/api/v1/bulk/core.items/selection')->assertNotFound();
    bkRun($this, 'planning.work_orders', 'submit', [['id' => (string) Str::uuid(), 'version' => 1]], key: 'bulk-key-0030')->assertOk()
        ->assertJsonPath('data.results.0.code', 'NOT_FOUND');
});
