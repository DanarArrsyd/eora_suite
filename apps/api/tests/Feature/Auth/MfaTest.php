<?php

declare(strict_types=1);

use App\Platform\Auth\AuthSession;
use App\Platform\Auth\Delivery\PasswordResetMail;
use App\Platform\Auth\Mfa\Mfa;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Security\SecurityHasher;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A4 (D-057, D-151, D-158): two-step sign-in — required for roles that approve or administer access, optional for others;
 * each code once, lockout, recovery codes, change of phone, reset by another administrator and by the operator.
 */

beforeEach(function () {
    config(['eora.mfa_required' => true]);
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
    $this->role = function (string $role): array {
        $u = member($this, $this->t);
        AccessFixtures::grant($this->t, $u['id'], $role);

        return $u;
    };
    $this->calm = fn () => RateLimiter::clear(md5('mfa'.'mfa:account:'.($this->user ?? '')));
});

/** Actions of the auth events the tenant sees about $user. @return list<string> */
function mfaEvents(array $t, string $user): array
{
    return array_column(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->select(
        "select action from security_events where user_id = ? and action like 'auth.mfa%' order by occurred_at, id", [$user])), 'action');
}

it('a role that approves gets nothing from the tenant until an authenticator is set up, then signs in in two steps', function () {
    $u = ($this->role)('CSA');
    signIn($this, $u, $this->t);
    spa($this)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('mfa.enrolled', false)->assertJsonPath('mfa.required', true);
    spa($this)->getJson('/api/v1/core/members')->assertForbidden()->assertJsonPath('code', 'MFA_ENROLLMENT_REQUIRED');
    spa($this)->getJson('/api/v1/inbox')->assertForbidden()->assertJsonPath('code', 'MFA_ENROLLMENT_REQUIRED');

    $begin = spa($this)->postJson('/api/v1/auth/mfa/enrollment')->assertCreated()->json('data');
    expect($begin['secret'])->toMatch('/^[A-Z2-7]{32}$/')->and($begin['qrSvg'])->toContain('<svg');
    spa($this)->postJson('/api/v1/auth/mfa/enrollment/confirm', ['code' => '000000'])->assertStatus(422)->assertJsonPath('code', 'MFA_CODE_INVALID');
    spa($this)->getJson('/api/v1/core/members')->assertForbidden();
    $codes = spa($this)->postJson('/api/v1/auth/mfa/enrollment/confirm', ['code' => mfaCode($begin['secret'])])->assertOk()->json('data.recoveryCodes');
    expect($codes)->toHaveCount(10)->and(array_unique($codes))->toHaveCount(10)->and($codes[0])->toMatch('/^[a-z2-7]{5}-[a-z2-7]{5}$/');
    spa($this)->getJson('/api/v1/core/members')->assertOk()->assertJsonPath('data', fn ($d) => collect($d)->firstWhere('userId', $u['id'])['mfaEnrolled'] === true);

    spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
    spa($this)->postJson('/api/v1/auth/login', $u)->assertStatus(202)->assertExactJson(['status' => 'MFA_REQUIRED']);
    // the password alone signs nobody in
    spa($this)->getJson('/api/v1/auth/me')->assertUnauthorized();
    spa($this)->postJson('/api/v1/auth/tenant', ['tenantId' => $this->t['tenant']])->assertUnauthorized();
    spa($this)->postJson('/api/v1/auth/mfa/enrollment')->assertUnauthorized();
    spa($this)->deleteJson('/api/v1/auth/mfa')->assertUnauthorized();
    mfaVerify($this, mfaCode($begin['secret']))->assertStatus(422); // used at the set-up
    mfaVerify($this, mfaCode($begin['secret'], 1))->assertOk()->assertJsonPath('user.id', $u['id'])->assertJsonPath('mfa.enrolled', true);
    spa($this)->postJson('/api/v1/auth/tenant', ['tenantId' => $this->t['tenant']])->assertOk();
    spa($this)->getJson('/api/v1/core/members')->assertOk();
    expect(mfaEvents($this->t, $u['id']))->toBe(['auth.mfa_failed', 'auth.mfa_enrolled', 'auth.mfa_failed']);
})->group('integration', 'auth');

it('is required for the roles that approve or administer access and no others, also when granted during a session', function () {
    foreach (['CSA' => true, 'SUP' => true, 'INV' => true, 'QCS' => true, 'TENANT_ADMIN' => true, 'PPC' => false, 'MAT' => false, 'QCI' => false, 'DLV' => false, 'AUD' => false] as $role => $required) {
        $u = ($this->role)($role);
        signIn($this, $u, $this->t);
        $r = spa($this)->getJson('/api/v1/inbox');
        expect([$role, $r->status()])->toBe([$role, $required ? 403 : 200]);
        spa($this)->postJson('/api/v1/auth/logout');
        RateLimiter::clear(md5('invitation-accept'.'invite:ip:'.app(SecurityHasher::class)->hash('127.0.0.1')));
        RateLimiter::clear(md5('login'.'login:ip:'.app(SecurityHasher::class)->hash('127.0.0.1')));
    }
    $u = ($this->role)('AUD');
    signIn($this, $u, $this->t);
    spa($this)->getJson('/api/v1/inbox')->assertOk();
    AccessFixtures::grant($this->t, $u['id'], 'INV');
    spa($this)->getJson('/api/v1/inbox')->assertForbidden()->assertJsonPath('code', 'MFA_ENROLLMENT_REQUIRED');
})->group('integration', 'auth');

it('ten wrong codes stop codes and new sign-ins for a while, a password reset does not help; fifty leave only a recovery code', function () {
    $u = ($this->role)('CSA');
    signIn($this, $u, $this->t);
    $mfa = mfaEnroll($this);
    spa($this)->postJson('/api/v1/auth/logout');
    spa($this)->postJson('/api/v1/auth/login', $u)->assertStatus(202);
    $this->user = $u['id'];
    for ($i = 0; $i < 10; $i++) {
        ($this->calm)();
        mfaVerify($this, '000000')->assertStatus(422)->assertJsonPath('code', 'MFA_CODE_INVALID');
    }
    ($this->calm)();
    mfaVerify($this, mfaCode($mfa['secret'], 1))->assertStatus(429)->assertJsonPath('code', 'MFA_LOCKED');
    mfaVerify($this, $mfa['codes'][0])->assertStatus(429);
    spa($this)->postJson('/api/v1/auth/login', $u)->assertUnauthorized();
    $auth = DB::connection('pgsql_auth');
    expect($auth->selectOne('select locked from auth_api.mfa_factor(?)', [$u['id']])->locked)->toBeTrue()
        ->and($auth->selectOne('select secret_enc from auth_api.mfa_factor(?)', [$u['id']])->secret_enc)->toBeNull();

    // waiting does not help any more once fifty were wrong in a row; a recovery code still does when the fifteen minutes are over
    for ($i = 0; $i < 39; $i++) {
        $auth->select('select auth_api.mfa_failure(?, null)', [$u['id']]);
    }
    expect($auth->selectOne('select exhausted from auth_api.mfa_factor(?)', [$u['id']])->exhausted)->toBeFalse();
    $auth->select('select auth_api.mfa_failure(?, null)', [$u['id']]);
    expect($auth->selectOne('select exhausted from auth_api.mfa_factor(?)', [$u['id']])->exhausted)->toBeTrue()
        ->and($auth->selectOne('select auth_api.mfa_accept(?, 99999999) as ok', [$u['id']])->ok)->toBeFalse();
    ($this->calm)();
    mfaVerify($this, mfaCode($mfa['secret'], 1))->assertStatus(429)->assertJsonPath('detail', 'Too many wrong codes. Use a recovery code, or ask an administrator to reset two-step sign-in.');
})->group('integration', 'auth');

it('a recovery code signs in once; new ones replace the old; the second step waits ten minutes at most', function () {
    $u = ($this->role)('INV');
    signIn($this, $u, $this->t);
    $mfa = mfaEnroll($this);
    $login = function () use ($u) {
        spa($this)->postJson('/api/v1/auth/logout');
        spa($this)->postJson('/api/v1/auth/login', $u)->assertStatus(202);
    };
    $login();
    mfaVerify($this, strtoupper(str_replace('-', ' ', $mfa['codes'][0])))->assertOk(); // as typed from paper
    spa($this)->getJson('/api/v1/auth/mfa')->assertOk()->assertJsonPath('data.recoveryCodesLeft', 9)->assertJsonPath('data.enrolled', true);
    $login();
    mfaVerify($this, $mfa['codes'][0])->assertStatus(422);
    mfaVerify($this, $mfa['codes'][1])->assertOk();
    $new = spa($this)->postJson('/api/v1/auth/mfa/recovery-codes')->assertOk()->json('data.recoveryCodes');
    $login();
    mfaVerify($this, $mfa['codes'][2])->assertStatus(422);
    $this->travel(11)->minutes();
    mfaVerify($this, $new[0])->assertUnauthorized();
    $this->travelBack();
    expect(mfaEvents($this->t, $u['id']))->toContain('auth.mfa_recovery_used', 'auth.mfa_recovery_replaced');
})->group('integration', 'auth');

it('changing the phone needs a recent code and ends the other sessions; a first set-up needs a recent sign-in', function () {
    $u = ($this->role)('CSA');
    signIn($this, $u, $this->t);
    $this->travel(16)->minutes();
    spa($this)->postJson('/api/v1/auth/mfa/enrollment')->assertForbidden()->assertJsonPath('code', 'SIGN_IN_AGAIN');
    $this->travelBack();
    $old = mfaEnroll($this);
    $this->travel(16)->minutes();
    spa($this)->postJson('/api/v1/auth/mfa/enrollment')->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    spa($this)->postJson('/api/v1/auth/mfa/recovery-codes')->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    mfaVerify($this, mfaCode($old['secret']))->assertOk()->assertJsonPath('activeTenantId', $this->t['tenant']);
    $version = fn () => (int) app(TenantTransaction::class)->run(TenantContext::tenantless($u['id']), fn (EoraPostgresConnection $db) => $db->selectOne('select credential_version from users where id = ?', [$u['id']])->credential_version);
    $before = $version();
    $begin = spa($this)->postJson('/api/v1/auth/mfa/enrollment')->assertCreated()->json('data');
    // until the new phone is confirmed the old one still works
    mfaVerify($this, mfaCode($old['secret'], 1))->assertOk();
    spa($this)->postJson('/api/v1/auth/mfa/enrollment/confirm', ['code' => mfaCode($begin['secret'])])->assertOk();
    expect($version())->toBe($before + 1);
    spa($this)->getJson('/api/v1/core/members')->assertOk(); // this session goes on
    $this->travel(2)->minutes();
    mfaVerify($this, mfaCode($old['secret']))->assertStatus(422);
    mfaVerify($this, mfaCode($begin['secret']))->assertOk();
    spa($this)->postJson('/api/v1/auth/mfa/enrollment/confirm', ['code' => mfaCode($begin['secret'], 1)])->assertStatus(409);
    $this->travelBack();
})->group('integration', 'auth');

it('optional accounts may turn it off, required ones not; once on it is asked whatever the setting', function () {
    $ppc = ($this->role)('PPC');
    signIn($this, $ppc, $this->t);
    mfaEnroll($this);
    config(['eora.mfa_required' => false]);
    spa($this)->postJson('/api/v1/auth/logout');
    spa($this)->postJson('/api/v1/auth/login', $ppc)->assertStatus(202);
    config(['eora.mfa_required' => true]);

    $u = ($this->role)('DLV');
    signIn($this, $u, $this->t);
    mfaEnroll($this);
    AccessFixtures::grant($this->t, $u['id'], 'CSA');
    spa($this)->deleteJson('/api/v1/auth/mfa')->assertStatus(409)->assertJsonPath('code', 'MFA_REQUIRED');
    $other = ($this->role)('DLV');
    signIn($this, $other, $this->t);
    mfaEnroll($this);
    $this->travel(16)->minutes();
    spa($this)->deleteJson('/api/v1/auth/mfa')->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    $this->travelBack();
    spa($this)->deleteJson('/api/v1/auth/mfa')->assertNoContent();
    spa($this)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('mfa.enrolled', false);
    spa($this)->postJson('/api/v1/auth/logout');
    spa($this)->postJson('/api/v1/auth/login', $other)->assertOk();
})->group('integration', 'auth');

it('a production server ignores the setting that switches the requirement off', function () {
    config(['eora.mfa_required' => false]);
    expect(Mfa::enforced())->toBeFalse();
    app()->detectEnvironment(fn () => 'production');
    expect(Mfa::enforced())->toBeTrue();
    app()->detectEnvironment(fn () => 'testing');
})->group('auth');

it('another administrator resets a lost phone with a recent code: sessions end, administrators are told, never the own account', function () {
    $lost = ($this->role)('INV');
    signIn($this, $lost, $this->t);
    mfaEnroll($this);
    $admin = ($this->role)('CSA');
    signIn($this, $admin, $this->t);
    $mine = mfaEnroll($this);
    $url = fn (string $m) => "/api/v1/core/members/{$m}/actions/reset-mfa";
    spa($this)->postJson($url($admin['membership']))->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');
    $this->travel(16)->minutes();
    spa($this)->postJson($url($lost['membership']))->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    mfaVerify($this, mfaCode($mine['secret']))->assertOk();
    spa($this)->postJson($url($lost['membership']))->assertOk()->assertJsonPath('data.mfaEnrolled', false);
    spa($this)->postJson($url($lost['membership']))->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    $this->travelBack();
    expect(mfaEvents($this->t, $lost['id']))->toContain('auth.mfa_reset');
    AccessFixtures::run($this->t, function (EoraPostgresConnection $db) use ($lost) {
        expect($db->selectOne("select count(*) as n from audit_events where action = 'membership.mfa_reset' and entity_id = ?", [$lost['membership']])->n)->toBe(1);
    });
    // the account signs in with its password and has to set up a new phone
    spa($this)->postJson('/api/v1/auth/logout');
    signIn($this, $lost, $this->t);
    spa($this)->getJson('/api/v1/inbox')->assertForbidden()->assertJsonPath('code', 'MFA_ENROLLMENT_REQUIRED');
    mfaEnroll($this);
    expect(collect(spa($this)->getJson('/api/v1/inbox')->assertOk()->json('data'))->pluck('kind'))->toContain('access.mfa_reset');

    // without the permission nothing is learned
    $ppc = ($this->role)('PPC');
    signIn($this, $ppc, $this->t);
    spa($this)->postJson($url($lost['membership']))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
})->group('integration', 'auth');

it('an account that also belongs to another tenant is reset only by the operator of the server', function () {
    $shared = ($this->role)('INV');
    signIn($this, $shared, $this->t);
    mfaEnroll($this);
    $other = TenantFixtures::provision(1);
    AccessFixtures::run($other, fn (EoraPostgresConnection $db) => $db->insert("insert into memberships (tenant_id, user_id, status) values (?, ?, 'ACTIVE')", [$other['tenant'], $shared['id']]));
    $admin = ($this->role)('CSA');
    signIn($this, $admin, $this->t);
    mfaEnroll($this);
    spa($this)->postJson("/api/v1/core/members/{$shared['membership']}/actions/reset-mfa")->assertStatus(409)->assertJsonPath('code', 'MFA_RESET_BY_OPERATOR');
    AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => expect($db->selectOne("select count(*) as n from audit_events where action = 'membership.mfa_reset'")->n)->toBe(0));

    $this->artisan('eora:mfa:reset', ['email' => $shared['email'], '--force' => true])->assertSuccessful();
    $this->artisan('eora:mfa:reset', ['email' => $shared['email'], '--force' => true])->assertFailed();
    $this->artisan('eora:mfa:reset', ['email' => 'nobody@example.test', '--force' => true])->assertFailed();
    expect(mfaEvents($this->t, $shared['id']))->toContain('auth.mfa_operator_reset')->and(mfaEvents($other, $shared['id']))->toContain('auth.mfa_operator_reset');
})->group('integration', 'auth');

it('a password reset keeps the authenticator; a changed password ends a sign-in waiting for its code', function () {
    $u = ($this->role)('CSA');
    signIn($this, $u, $this->t);
    $mfa = mfaEnroll($this);
    spa($this)->postJson('/api/v1/auth/logout');
    spa($this)->postJson('/api/v1/auth/login', $u)->assertStatus(202);
    DB::connection('pgsql_auth')->select('select auth_api.request_password_reset(?, null)', [$u['email']]);
    $token = null;
    Mail::fake();
    $this->artisan('eora:deliver-invitations', ['--once' => true])->assertSuccessful();
    Mail::assertSent(PasswordResetMail::class, function ($m) use (&$token) {
        preg_match('/[0-9a-f]{64}/', $m->render(), $x);
        $token = $x[0] ?? null;

        return true;
    });
    $new = ['email' => $u['email'], 'password' => 'another-long-passphrase-42'];
    spa($this)->postJson('/api/v1/auth/password/reset', ['token' => $token, 'password' => $new['password'], 'password_confirmation' => $new['password']])->assertNoContent();
    mfaVerify($this, mfaCode($mfa['secret'], 1))->assertUnauthorized();
    spa($this)->postJson('/api/v1/auth/login', $new)->assertStatus(202);
    mfaVerify($this, mfaCode($mfa['secret'], 1))->assertOk();
})->group('integration', 'auth');

it('keeps the secret encrypted and the recovery codes hashed, out of reach of the application role', function () {
    $u = ($this->role)('CSA');
    signIn($this, $u, $this->t);
    $mfa = mfaEnroll($this);
    $row = DB::connection('pgsql_auth')->selectOne('select * from auth_api.mfa_factor(?)', [$u['id']]);
    expect($row->secret_enc)->not->toContain($mfa['secret'])->and($row->recovery_left)->toBe(10);
    foreach (['select * from auth.mfa_factors', 'select * from auth.mfa_recovery_codes', "select * from auth_api.mfa_factor('{$u['id']}')"] as $sql) {
        expect(fn () => DB::connection('pgsql')->select($sql))->toThrow(QueryException::class, 'permission denied');
    }
    expect(fn () => DB::connection('pgsql_auth')->select('select * from auth.mfa_factors'))->toThrow(QueryException::class, 'permission denied');
    expect(fn () => DB::connection('pgsql_auth')->select('select auth_api.mfa_operator_reset(?)', [$u['email']]))->toThrow(QueryException::class, 'permission denied');
})->group('integration', 'auth');

it('wrong passwords, which anyone can send, never block the codes of a signed-in user', function () {
    $u = ($this->role)('CSA');
    signIn($this, $u, $this->t);
    $mfa = mfaEnroll($this);
    for ($i = 0; $i < 10; $i++) {
        DB::connection('pgsql_auth')->select('select auth_api.record_login_failure(?, ?)', [$u['id'], hash('sha256', "ip-{$i}")]);
    }
    expect(DB::connection('pgsql_auth')->selectOne('select status from auth_api.login_lookup(?)', [$u['email']])->status)->toBe('LOCKED');
    mfaVerify($this, mfaCode($mfa['secret'], 1))->assertOk();
})->group('integration', 'auth');

it('a fresh code keeps the session id and survives an older request that writes the session back', function () {
    $auth = app(AuthSession::class);
    $auth->start('00000000-0000-4000-8000-000000000001', 1, mfa: true);
    $this->travel(16)->minutes();
    expect(fn () => app(Mfa::class)->requireRecent())->toThrow(DomainProblem::class);
    [$id, $before] = [session()->getId(), session()->all()];
    $auth->codeEntered();
    expect(session()->getId())->toBe($id);
    app(Mfa::class)->requireRecent();
    // the inbox poll that started before the code finishes now with the session it had read
    session()->replace($before);
    app(Mfa::class)->requireRecent();
    $this->travel(16)->minutes();
    expect(fn () => app(Mfa::class)->requireRecent())->toThrow(DomainProblem::class);
    // another session of the same account gained nothing
    $auth->start('00000000-0000-4000-8000-000000000001', 1);
    expect($auth->lastCodeAt())->toBeNull();
    $this->travelBack();
})->group('auth');

it('a session ended elsewhere checks no codes, and every tenant counts for turning it off', function () {
    $u = ($this->role)('DLV');
    signIn($this, $u, $this->t);
    $mfa = mfaEnroll($this);
    $other = TenantFixtures::provision(1);
    AccessFixtures::roles($other);
    AccessFixtures::run($other, fn (EoraPostgresConnection $db) => $db->insert("insert into memberships (tenant_id, user_id, status) values (?, ?, 'ACTIVE')", [$other['tenant'], $u['id']]));
    AccessFixtures::grant($other, $u['id'], 'CSA');
    spa($this)->getJson('/api/v1/auth/me')->assertJsonPath('mfa.required', false);
    spa($this)->deleteJson('/api/v1/auth/mfa')->assertStatus(409)->assertJsonPath('code', 'MFA_REQUIRED');

    DB::connection('pgsql_provisioner')->select('select auth_api.mfa_operator_reset(?)', [$u['email']]);
    mfaVerify($this, '000000')->assertUnauthorized();
    expect(DB::connection('pgsql_auth')->selectOne('select locked from auth_api.mfa_factor(?)', [$u['id']])->locked)->toBeFalse();
})->group('integration', 'auth');
