<?php

declare(strict_types=1);

use App\Platform\Auth\Mfa\Totp;
use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Support\Facades\Date;
use Tests\Support\AccessFixtures;
use Tests\TestCase;

/* Two-step sign-in (A4, D-158): an authenticator app for the tests. */

/** The current code of $secret; a later one ($ahead × 30 s) because each is accepted once. */
function mfaCode(string $secret, int $ahead = 0): string
{
    return Totp::code($secret, Totp::step(Date::now()->getTimestamp()) + $ahead);
}

/** Sets up an authenticator for the signed-in user. @return array{secret: string, codes: list<string>} */
function mfaEnroll(TestCase $test): array
{
    $secret = spa($test)->postJson('/api/v1/auth/mfa/enrollment')->assertCreated()->json('data.secret');
    $codes = spa($test)->postJson('/api/v1/auth/mfa/enrollment/confirm', ['code' => mfaCode($secret)])->assertOk()->json('data.recoveryCodes');

    return ['secret' => $secret, 'codes' => $codes];
}

function mfaVerify(TestCase $test, string $code)
{
    return spa($test)->postJson('/api/v1/auth/mfa/verify', ['code' => $code]);
}

/** Actions of the auth events the tenant sees about $user. @return list<string> */
function mfaEvents(array $t, string $user): array
{
    return array_column(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->select(
        "select action from security_events where user_id = ? and action like 'auth.mfa%' order by occurred_at, id", [$user])), 'action');
}
