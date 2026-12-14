<?php

declare(strict_types=1);

use App\Platform\Auth\Mfa\Totp;

/* A4 (D-158): the codes authenticator apps make, checked against the published vectors. */

it('makes the codes of RFC 6238 appendix B (SHA-1, last six digits)', function (int $time, string $code) {
    // the RFC's ASCII key "12345678901234567890"
    $secret = Totp::base32('12345678901234567890');
    expect($secret)->toBe('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ')->and(Totp::code($secret, Totp::step($time)))->toBe($code);
})->with([[59, '287082'], [1111111109, '081804'], [1111111111, '050471'], [1234567890, '005924'], [2000000000, '279037'], [20000000000, '353130']]);

it('accepts one step either side, never an older one and never one that was used', function () {
    $secret = Totp::secret();
    $now = 1_800_000_000;
    $step = Totp::step($now);
    expect(strlen($secret))->toBe(32)
        ->and(Totp::match($secret, Totp::code($secret, $step), $now, 0))->toBe($step)
        ->and(Totp::match($secret, Totp::code($secret, $step - 1), $now, 0))->toBe($step - 1)
        ->and(Totp::match($secret, Totp::code($secret, $step + 1), $now, 0))->toBe($step + 1)
        ->and(Totp::match($secret, Totp::code($secret, $step - 2), $now, 0))->toBeNull()
        ->and(Totp::match($secret, Totp::code($secret, $step), $now, $step))->toBeNull();
});
