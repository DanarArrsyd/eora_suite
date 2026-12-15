<?php

declare(strict_types=1);

use App\Platform\Security\SecurityHasher;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/* A5 (D-159): what every answer of the API tells the browser, and what a failed query leaves in the log. */

it('every answer, also a refusal, forbids framing and type guessing and is readable by no other site', function (string $path, int $status) {
    $response = $this->get($path, ['Origin' => 'https://evil.example', 'Accept' => 'application/json'])->assertStatus($status);
    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'none'")
        ->and($response->headers->get('Referrer-Policy'))->toBe('same-origin')
        ->and($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
})->with([
    'answer' => ['/api/v1/health', 200],
    'refusal' => ['/api/v1/inbox', 401],
    'unknown address' => ['/api/v1/nope', 404],
]);

it('a failed query is logged with its SQL and place, never with its values', function () {
    $logged = [];
    Log::listen(function ($m) use (&$logged) {
        $logged[] = $m->message.' '.json_encode($m->context, JSON_THROW_ON_ERROR);
    });
    foreach ([
        fn () => DB::connection('pgsql_auth')->selectOne('select auth_api.consume_password_reset(?, ?, ?) as ok', ['token-value', 'hash-value', 1]),
        fn () => DB::connection('pgsql_auth')->selectOne('select ?::uuid as id', ['token-value']),
        fn () => DB::connection('pgsql_owner')->insert('insert into permissions (code) select code from permissions where code = ? limit 1', ['core.users_roles.post']),
    ] as $query) {
        try {
            $query();
            $this->fail('The query should fail.');
        } catch (QueryException $e) {
            report($e);
            expect((string) $e)->not->toContain('hash-value');
        }
    }
    // a deadlock inside a nested transaction: Laravel wraps the failed query in an exception of another kind
    $db = DB::connection('pgsql_owner');
    try {
        $db->transaction(fn () => $db->transaction(fn () => $db->statement("do $$ begin raise exception 'deadlock detected' using errcode = '40P01', detail = 'token-' || 'value'; end $$")));
        $this->fail('The transaction should fail.');
    } catch (DeadlockException $e) {
        report($e);
        expect((string) $e)->not->toContain('hash-value');
    }
    expect($logged)->toHaveCount(4)->and($logged[3])->toContain('40P01')->toContain('deadlock detected');
    foreach ($logged as $line) {
        expect($line)->toStartWith('query_failed')->toContain('sqlstate')->not->toContain('token-value')->not->toContain('hash-value')->not->toContain('core.users_roles.post');
    }
    expect($logged[0])->toContain('consume_password_reset(?, ?, ?)');
})->group('integration');

it('counts an IPv6 client by its network, an IPv4 client by its address', function () {
    $client = app(SecurityHasher::class)->client(...);
    expect($client('2001:db8:1:2::1'))->toBe($client('2001:db8:1:2:ffff:abcd:1:9'))->not->toBe($client('2001:db8:1:3::1'))
        ->and($client('203.0.113.7'))->not->toBe($client('203.0.113.8'))->toBe(app(SecurityHasher::class)->hash('203.0.113.7'))
        ->and($client('::ffff:203.0.113.7'))->not->toBe($client('::ffff:203.0.113.8'))
        ->and($client(null))->toBe('none');
});

it('D-159: a signed-in user sends at most the allowed number of requests a minute; other users and signing in are not counted', function () {
    $t = TenantFixtures::provision(1);
    AccessFixtures::roles($t);
    config(['eora.requests_per_minute' => 3]);
    $first = orgUser($this, $t, 'PPC');
    for ($i = 0; $i < 3; $i++) {
        spa($this)->getJson('/api/v1/inbox')->assertOk();
    }
    $refused = spa($this)->getJson('/api/v1/inbox')->assertStatus(429)->assertJsonPath('code', 'RATE_LIMITED');
    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
    spa($this)->getJson('/api/v1/auth/me')->assertOk();

    spa($this)->postJson('/api/v1/auth/logout');
    orgUser($this, $t, 'PPC');
    spa($this)->getJson('/api/v1/inbox')->assertOk();
    $this->travel(61)->seconds();
    spa($this)->postJson('/api/v1/auth/logout');
    signIn($this, $first, $t);
    spa($this)->getJson('/api/v1/inbox')->assertOk();
    $this->travelBack();
})->group('integration');
