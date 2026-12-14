<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
        }
    }
    expect($logged)->toHaveCount(3);
    foreach ($logged as $line) {
        expect($line)->toStartWith('query_failed')->toContain('sqlstate')->not->toContain('token-value')->not->toContain('hash-value')->not->toContain('core.users_roles.post');
    }
    expect($logged[0])->toContain('consume_password_reset(?, ?, ?)');
})->group('integration');
