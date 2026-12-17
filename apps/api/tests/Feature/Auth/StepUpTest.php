<?php

declare(strict_types=1);

use App\Platform\Access\Authorizer;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Http\OpenApi\ProblemResponses;
use App\Platform\Outbox\OutboxRelay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/*
 * A4 PR-2 (D-151, D-158): a decision on an approval and a change of access want a code at most 15 minutes old; nothing else
 * does. Wrong codes that lock an account are told to it and to its administrators.
 */

beforeEach(function () {
    config(['eora.mfa_required' => true]);
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

/** Signs in as a new member with $role and an authenticator whose last code is sixteen minutes old. @return array<string, mixed> */
function staleUser(TestCase $test, array $t, string $role, array $scope = ['TENANT']): array
{
    $u = member($test, $t);
    AccessFixtures::grant($t, $u['id'], $role, $scope);
    spa($test)->postJson('/api/v1/auth/logout');
    signIn($test, $u, $t);
    $u['mfa'] = mfaEnroll($test);
    $test->travel(16)->minutes();

    return $u;
}

it('an approval and a rejection ask for a recent code and write nothing before it; the same request then goes through', function () {
    config(['eora.mfa_required' => false]); // the people who only ask here have no authenticator
    $f = rcFixture($this->t);
    orgUser($this, $this->t, 'MAT');
    $f['lotId'] = rcReceive($this, $f)->assertCreated()->json('data.lotId');
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $id = adRequest($this, $f)->assertCreated()->json('data.documentId');

    $approver = staleUser($this, $this->t, 'CSA');
    adApprove($this, $id)->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    spa($this)->postJson("/api/v1/inventory/adjustments/{$id}/reject", ['reason' => 'Counted again'])->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    // reading what waits asks for nothing
    spa($this)->getJson('/api/v1/query/inventory.adjustments')->assertOk()->assertJsonPath('data.0.status', 'SUBMITTED');
    spa($this)->getJson("/api/v1/approvals/stock_adjustment/{$id}")->assertOk();

    mfaVerify($this, mfaCode($approver['mfa']['secret']))->assertOk();
    adApprove($this, $id)->assertCreated(); // the same Idempotency-Key: the refusal did not use it up
    $this->travel(14)->minutes();
    $other = fn (string $action) => spa($this)->postJson("/api/v1/inventory/adjustments/{$id}/{$action}", ['reason' => 'Too late'])->json('code');
    expect($other('reject'))->toBe('INVALID_STATE_TRANSITION');
    $this->travel(2)->minutes();
    expect($other('reject'))->toBe('STEP_UP_REQUIRED');
    $this->travelBack();

    // asking is no denied access
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => expect($db->select("select action from security_events where user_id = ? and action like 'access.%'", [$approver['id']]))->toBe([]));
})->group('integration', 'auth');

it('closing a month asks for a code; withdrawing the own request does not', function () {
    $f = rcFixture($this->t);
    $month = (new DateTimeImmutable($f['today']))->modify('first day of last month')->format('Y-m');
    $ask = fn () => spa($this)->postJson('/api/v1/inventory/periods/close-requests', ['plantId' => $f['plant'], 'period' => $month]);
    staleUser($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    $id = $ask()->assertCreated()->json('data.id');
    spa($this)->postJson("/api/v1/inventory/periods/{$id}/close-return")->assertOk();
    $ask()->assertCreated();
    $this->travelBack();
    $approver = staleUser($this, $this->t, 'CSA');
    spa($this)->postJson("/api/v1/inventory/periods/{$id}/close")->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    spa($this)->postJson("/api/v1/inventory/periods/{$id}/close-return", ['reason' => 'Not yet'])->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    mfaVerify($this, mfaCode($approver['mfa']['secret']))->assertOk();
    spa($this)->postJson("/api/v1/inventory/periods/{$id}/close")->assertOk()->assertJsonPath('data.status', 'CLOSED');
    $this->travelBack();
})->group('integration', 'auth');

it('inviting, granting, revoking and suspending ask for a recent code and write nothing before it', function () {
    $someone = member($this, $this->t);
    $assignment = AccessFixtures::grant($this->t, $someone['id'], 'DLV');
    $admin = staleUser($this, $this->t, 'TENANT_ADMIN');
    $role = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (string) $db->selectOne("select id from roles where code = 'OPR'")->id);
    $email = 'stepup-'.bin2hex(random_bytes(4)).'@example.test';
    $member = "/api/v1/core/members/{$someone['membership']}/actions";
    $calls = [
        fn () => spa($this)->postJson('/api/v1/core/members/invitations', ['email' => $email]),
        fn () => spa($this)->postJson("{$member}/resend-invitation"),
        fn () => spa($this)->postJson('/api/v1/core/role-assignments', ['membershipId' => $someone['membership'], 'roleId' => $role, 'scopeType' => 'TENANT', 'reason' => 'Covers the shift']),
        fn () => spa($this)->postJson("/api/v1/core/role-assignments/{$assignment}/actions/revoke", ['reason' => 'Moved']),
        fn () => spa($this)->postJson("{$member}/suspend"),
        fn () => spa($this)->postJson("{$member}/reactivate"),
        fn () => spa($this)->postJson("{$member}/reset-mfa"),
    ];
    foreach ($calls as $call) {
        $call()->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    }
    expect(DB::connection('pgsql_auth')->selectOne('select count(*) as n from auth_api.login_lookup(?)', [$email])->n)->toBe(0);
    spa($this)->getJson('/api/v1/core/members')->assertOk();

    mfaVerify($this, mfaCode($admin['mfa']['secret']))->assertOk();
    expect(array_map(fn ($call) => $call()->status(), $calls))->toBe([201, 409, 201, 200, 200, 200, 409]);
    $this->travelBack();

    // without the permission the answer stays what it was
    staleUser($this, $this->t, 'PPC');
    $calls[0]()->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    $this->travelBack();
})->group('integration', 'auth');

it('wants a code for exactly the approvals and the administration of access', function () {
    $codes = array_column(DB::connection('pgsql_owner')->select('select code from permissions'), 'code');
    $wants = array_values(array_filter($codes, Authorizer::wantsCode(...)));
    expect(count($codes))->toBeGreaterThan(100)
        ->and(array_values(array_diff($wants, array_filter($codes, fn ($c) => str_ends_with($c, '.approve')))))->toEqualCanonicalizing(['core.users_roles.create', 'core.users_roles.post'])
        ->and(Authorizer::wantsCode('production.spk.release'))->toBeFalse() // D-139: Generate SPK and its release stay without a code
        ->and(Authorizer::wantsCode('planning.wo.submit'))->toBeFalse();
})->group('integration', 'auth');

it('documents the code on every decision route', function () {
    $decisions = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => in_array('POST', $r->methods(), true))->map->getName()
        ->filter(fn ($n) => is_string($n) && preg_match('/\.(approve|reject|return|validate|periods\.(re)?(close|open)(-return)?|approve-cancel|reject-cancel)$/', $n) === 1)
        ->reject(fn ($n) => $n === 'v1.exchange.imports.reject'); // who uploads a file withdraws it
    $named = ['v1.planning.work-orders.release', 'v1.core.members.invite', 'v1.core.members.resend-invitation', 'v1.core.members.reset-mfa', 'v1.core.members.suspend',
        'v1.core.members.reactivate', 'v1.core.role-assignments.store', 'v1.core.role-assignments.revoke',
        'v1.core.single-operator-mode.update', 'v1.bulk.run']; // decisions by another name, and access (D-167: the single-operator switch; D-166: bulk decisions)
    expect([...$decisions->values()->all(), ...$named])->toEqualCanonicalizing(ProblemResponses::STEP_UP)
        ->and(array_diff(ProblemResponses::STEP_UP, array_keys(ProblemResponses::ERRORS)))->toBe([]);
})->group('auth');

it('tells the account and its administrators when wrong codes lock it: once an hour, and once more at fifty', function () {
    $other = TenantFixtures::provision(1);
    AccessFixtures::roles($other);
    $admin = member($this, $this->t);
    AccessFixtures::grant($this->t, $admin['id'], 'TENANT_ADMIN');
    $elsewhere = member($this, $other);
    AccessFixtures::grant($other, $elsewhere['id'], 'TENANT_ADMIN');
    $bystander = member($this, $this->t);
    AccessFixtures::grant($this->t, $bystander['id'], 'PPC');

    $u = staleUser($this, $this->t, 'INV');
    $this->travelBack();
    $wrong = function (int $times) use ($u): void {
        for ($i = 0; $i < $times; $i++) {
            DB::connection('pgsql_auth')->select('select auth_api.mfa_failure(?, null)', [$u['id']]);
        }
        for ($i = 0; $i < 50 && app(OutboxRelay::class)->runOnce('test-relay', 500) > 0; $i++);
    };
    $told = fn (array $tenant, array $who) => array_map(fn ($r) => (string) $r->body, asApp($tenant, $who['id'], fn (EoraPostgresConnection $db) => $db->select(
        "select body from inbox_notifications where kind = 'access.mfa_locked' order by created_at")));

    $wrong(9);
    expect($told($this->t, $u))->toBe([]);
    $wrong(1);
    foreach ([$u, $admin] as $who) {
        expect($told($this->t, $who))->toHaveCount(1)->{0}->toContain('Ten wrong codes')->not->toMatch('/[0-9a-f]{64}|token/');
    }
    expect($told($this->t, $bystander))->toBe([])->and($told($other, $elsewhere))->toBe([]);
    $wrong(39);
    expect($told($this->t, $admin))->toHaveCount(1);
    $wrong(2);
    expect($told($this->t, $admin))->toHaveCount(2)->{1}->toContain('Fifty wrong codes')
        ->and(mfaEvents($this->t, $u['id']))->toHaveCount(52); // set-up, and every wrong code
})->group('integration', 'auth');

it('an account still setting up its first authenticator tells nobody', function () {
    $u = member($this, $this->t);
    AccessFixtures::grant($this->t, $u['id'], 'INV');
    signIn($this, $u, $this->t);
    spa($this)->postJson('/api/v1/auth/mfa/enrollment')->assertCreated();
    for ($i = 0; $i < 10; $i++) {
        DB::connection('pgsql_auth')->select('select auth_api.mfa_failure(?, null)', [$u['id']]);
    }
    expect(asApp($this->t, $u['id'], fn (EoraPostgresConnection $db) => $db->select("select 1 from outbox_events where event_type = 'auth.mfa_locked'")))->toBe([]);
})->group('integration', 'auth');
