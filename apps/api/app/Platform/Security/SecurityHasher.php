<?php

declare(strict_types=1);

namespace App\Platform\Security;

use RuntimeException;

/**
 * Keyed hashes for correlatable but non-reversible identifiers in security events (ip_hash, user_agent_hash,
 * email_hmac): HMAC-SHA256 with the server pepper (D-B1-22). The raw value is never stored.
 */
final class SecurityHasher
{
    private readonly string $key;

    public function __construct(string $hexKey)
    {
        if (preg_match('/^[0-9a-f]{64}$/', $hexKey) !== 1) {
            throw new RuntimeException('EORA_PEPPER_KEY must be 64 lowercase hex characters.');
        }

        $this->key = (string) hex2bin($hexKey);
    }

    /**
     * The hash that counts attempts per client: an IPv4 address, or the /64 network of an IPv6 address, because one line owns
     * all 2^64 addresses of its network and could use a new one for every request (D-159).
     */
    public function client(?string $ip): string
    {
        $bytes = $ip === null ? false : @inet_pton($ip);
        if ($bytes !== false && strlen($bytes) === 16 && ! str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff")) {
            $ip = (string) inet_ntop(substr($bytes, 0, 8).str_repeat("\0", 8));
        }

        return $this->hash($ip) ?? 'none';
    }

    public function hash(?string $value): ?string
    {
        return $value === null || $value === '' ? null : hash_hmac('sha256', $value, $this->key);
    }
}
