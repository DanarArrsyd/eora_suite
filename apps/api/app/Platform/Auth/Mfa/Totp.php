<?php

declare(strict_types=1);

namespace App\Platform\Auth\Mfa;

/**
 * Time-based one-time passwords as authenticator apps make them (RFC 6238 over RFC 4226): HMAC-SHA1, 30 seconds, six
 * digits. SHA-1 is what those apps support; its collision weakness does not matter for an HMAC.
 */
final class Totp
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public const int PERIOD = 30;

    /** A new 160-bit secret in base32, the way apps take it. */
    public static function secret(): string
    {
        return self::base32(random_bytes(20));
    }

    /** Random letters and digits of the base32 alphabet, five bits each. */
    public static function base32(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(static fn (string $five): string => self::ALPHABET[(int) bindec(str_pad($five, 5, '0'))], str_split($bits, 5)));
    }

    public static function step(int $timestamp): int
    {
        return intdiv($timestamp, self::PERIOD);
    }

    public static function code(string $secret, int $step): string
    {
        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 8) as $byte) {
            $key .= strlen($byte) === 8 ? chr((int) bindec($byte)) : '';
        }
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $number = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($number % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * The time step $code belongs to, or null. One step either side is allowed for a phone clock that is a little off; a
     * step at or before $after was used already.
     */
    public static function match(string $secret, string $code, int $timestamp, int $after): ?int
    {
        $now = self::step($timestamp);
        $found = null;
        foreach ([$now - 1, $now, $now + 1] as $step) {
            if (hash_equals(self::code($secret, $step), $code) && $step > $after) {
                $found = $step;
            }
        }

        return $found;
    }
}
