<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A14 (doc 56, D-161, D-170): the language of a user is their own choice, else the default of the open tenant.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(1);
    AccessFixtures::roles($this->t);
    $this->person = function (): array {
        $u = member($this, $this->t);
        AccessFixtures::grant($this->t, $u['id'], 'AUD');

        return $u;
    };
    $this->open = function (array $u): void {
        spa($this)->postJson('/api/v1/auth/login', ['email' => $u['email'], 'password' => $u['password']])->assertOk()->assertJsonPath('user.locale', null);
        spa($this)->postJson('/api/v1/auth/tenant', ['tenantId' => $this->t['tenant']])->assertOk();
    };
});

it('follows the default of the open tenant until the user chooses, and keeps the choice afterwards', function () {
    $u = ($this->person)();
    ($this->open)($u);
    spa($this)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.locale', 'en');

    app(TenantTransaction::class)->run(TenantContext::forTenant($this->t['tenant'], $this->t['actor']),
        fn (EoraPostgresConnection $db) => $db->update("update tenants set default_locale = 'id' where id = ?", [$this->t['tenant']]), 'pgsql_provisioner');
    spa($this)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.locale', 'id');

    // the choice may equal the old column default: it is a choice all the same
    spa($this)->postJson('/api/v1/auth/locale', ['locale' => 'en'])->assertOk()->assertJsonPath('user.locale', 'en');
    spa($this)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.locale', 'en');

    // it belongs to the account: a new sign-in has it before any workspace is open
    spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
    spa($this)->postJson('/api/v1/auth/login', ['email' => $u['email'], 'password' => $u['password']])->assertOk()
        ->assertJsonPath('activeTenantId', null)->assertJsonPath('user.locale', 'en');
})->group('integration', 'auth');

it('refuses another language and a visitor who is not signed in, and changes nobody else', function () {
    $other = ($this->person)();
    $u = ($this->person)();
    spa($this)->postJson('/api/v1/auth/locale', ['locale' => 'id'])->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');

    ($this->open)($u);
    foreach (['fr', '', null, ['id']] as $wrong) {
        spa($this)->postJson('/api/v1/auth/locale', ['locale' => $wrong])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }
    spa($this)->postJson('/api/v1/auth/locale', ['locale' => 'id', 'userId' => $other['id']])->assertOk()->assertJsonPath('user.locale', 'id');

    $rows = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->select('select id, locale, locale_set_at from users where id in (?, ?)', [$other['id'], $u['id']]));
    $by = collect($rows)->keyBy(fn ($r) => (string) $r->id);
    expect($by[$u['id']]->locale)->toBe('id')->and($by[$u['id']]->locale_set_at)->not->toBeNull()
        ->and($by[$other['id']]->locale)->toBe('en')->and($by[$other['id']]->locale_set_at)->toBeNull();

    // the database keeps it: a member's context writes no other member's row, whoever asks
    $written = app(TenantTransaction::class)->run(new TenantContext($this->t['tenant'], $u['id']),
        fn (EoraPostgresConnection $db) => $db->update("update users set locale = 'id', locale_set_at = now() where id = ?", [$other['id']]));
    expect($written)->toBe(0);
})->group('integration', 'auth');

it('changes nothing for a session that a password change has ended', function () {
    $u = ($this->person)();
    ($this->open)($u);
    // "another browser" reset the password: this session's credential version is stale
    $token = resetToken($this, $u['email']);
    expect(DB::connection('pgsql_auth')->selectOne('select auth_api.consume_password_reset(?, ?) as ok', [$token, '$argon2id$v=19$m=65536,t=3,p=1$c2FsdHNhbHQ$aGFzaGhhc2g'])->ok)->toBeTrue();

    spa($this)->postJson('/api/v1/auth/locale', ['locale' => 'id'])->assertUnauthorized()->assertJsonPath('code', 'SESSION_EXPIRED');
    $row = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne('select locale, locale_set_at from users where id = ?', [$u['id']]));
    expect($row->locale)->toBe('en')->and($row->locale_set_at)->toBeNull();
})->group('integration', 'auth');
