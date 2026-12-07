<?php

declare(strict_types=1);

use App\Modules\Production\Application\SpkAutoClose;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * SPK per Line — automatic close (doc 38 S-6, owner 2026-12-07 "Sistem"): a released SPK left open is closed by the system
 * 24 h after its production day, recorded as closed by the system and audited; today's and yesterday's plans stay open;
 * only the system actor may close without the planner's close permission.
 */

/**
 * A past production day cannot be planned through the API (nor by the runtime role): the test moves a released SPK back
 * as the schema owner, with row security lifted for that one statement and restored in the same transaction.
 */
function spkMoveDay(string $spk, string $day): void
{
    DB::connection('pgsql_owner')->transaction(function ($db) use ($spk, $day) {
        $db->statement('alter table spk_headers no force row level security');
        $db->statement('alter table spk_headers disable trigger user');
        expect($db->update('update spk_headers set production_date = ?::date where id = ?', [$day, $spk]))->toBe(1);
        $db->statement('alter table spk_headers enable trigger user');
        $db->statement('alter table spk_headers force row level security');
    });
}

it('closes a released SPK by itself 24 h after its production day, never a current one (doc 38 S-6)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = spkFixture($this, $t);
    $old = spa($this)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc2']['id'], 'productionDate' => $f['today']])->assertCreated()->json('data');
    $old = spa($this)->putJson("/api/v1/production/spk/{$old['id']}", ['lines' => [spkLine($f)]], ['If-Match' => '"'.$old['version'].'"'])->assertOk()->json('data');
    $old = spa($this)->postJson("/api/v1/production/spk/{$old['id']}/actions/release", [], ['If-Match' => '"'.$old['version'].'"'])->assertOk()->json('data');
    $backdate = fn (int $days) => spkMoveDay($old['id'], (new DateTimeImmutable($f['today']))->modify("-{$days} day")->format('Y-m-d'));

    // yesterday's plan is still being finished: nothing closes
    $backdate(1);
    expect(app(SpkAutoClose::class)->closeDue($t['tenant']))->toBe([]);
    // three days back: the day is over by more than 24 h — the system closes it, once
    $backdate(3);
    $this->artisan('eora:spk:auto-close', ['--tenant' => $t['tenant']])->assertSuccessful()->expectsOutputToContain('1 SPK(s) closed');
    expect(app(SpkAutoClose::class)->closeDue($t['tenant']))->toBe([]);
    $closed = spa($this)->getJson("/api/v1/production/spk/{$old['id']}")->assertOk()->json('data');
    expect($closed)->toMatchArray(['status' => 'CLOSED', 'closedAutomatically' => true])->and($closed['closedAt'])->not->toBeNull();
    expect(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select actor::text as actor from audit_events where action = 'spk.auto_closed' and entity_id = ?", [$old['id']])?->actor))->toBe(TenantContext::SYSTEM_ACTOR);
    // a closed SPK still carries over as usual
    spa($this)->postJson("/api/v1/production/spk/{$old['id']}/actions/carry-over", ['productionDate' => (new DateTimeImmutable($f['today']))->modify('+1 day')->format('Y-m-d')],
        ['If-Match' => '"'.$closed['version'].'"'])->assertCreated()->assertJsonPath('data.lines.0.plannedQty', '600');
})->group('integration', 'production');

it('lets only the system close without the planner close permission, and only an SPK two days back (doc 38 S-6)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = spkFixture($this, $t);
    $prl = orgUser($this, $t, 'PRL');
    rtSwitch($this, $t, 'PPC');
    $spk = spa($this)->postJson('/api/v1/production/spk', ['plantId' => $f['plant'], 'workCenterId' => $f['wc2']['id'], 'productionDate' => $f['today']])->assertCreated()->json('data');
    $spk = spa($this)->putJson("/api/v1/production/spk/{$spk['id']}", ['lines' => [spkLine($f)]], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');
    $spk = spa($this)->postJson("/api/v1/production/spk/{$spk['id']}/actions/release", [], ['If-Match' => '"'.$spk['version'].'"'])->assertOk()->json('data');
    $close = fn (EoraPostgresConnection $db) => $db->update("update spk_headers set status = 'CLOSED', closed_by = (select c.actor from ctx_api.context() c), closed_at = now() where id = ?", [$spk['id']]);

    // production has no close permission, even three days later
    spkMoveDay($spk['id'], (new DateTimeImmutable($f['today']))->modify('-3 day')->format('Y-m-d'));
    expect(fn () => asApp($t, $prl['id'], $close))->toThrow(QueryException::class, 'needs its own planner permission');
    // the system may not close a plan of yesterday or today
    spkMoveDay($spk['id'], (new DateTimeImmutable($f['today']))->modify('-1 day')->format('Y-m-d'));
    expect(fn () => app(TenantTransaction::class)->run(TenantContext::system($t['tenant']), $close))
        ->toThrow(QueryException::class, 'needs its own planner permission');
    // without a business calendar the plant's production date is unknown: the system closes nothing, even long after (Codex on #115)
    spkMoveDay($spk['id'], (new DateTimeImmutable($f['today']))->modify('-10 day')->format('Y-m-d'));
    DB::connection('pgsql_owner')->transaction(function ($db) use ($t) {
        $db->statement('alter table business_calendars no force row level security');
        $db->statement('alter table business_calendars disable trigger user');
        expect($db->update('update business_calendars set effective_from = effective_from + 3650 where tenant_id = ?', [$t['tenant']]))->toBeGreaterThan(0);
        $db->statement('alter table business_calendars enable trigger user');
        $db->statement('alter table business_calendars force row level security');
    });
    expect(fn () => app(TenantTransaction::class)->run(TenantContext::system($t['tenant']), $close))
        ->toThrow(QueryException::class, 'needs its own planner permission');
})->group('integration', 'production');
