<?php

declare(strict_types=1);

namespace App\Platform\Auth;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/**
 * The server-side session state of a signed-in user (ADR-0006, DD-07): user, credential version, login time and the
 * active tenant/plant. Nothing here ever comes from client input except through the auth endpoints that validate it.
 */
final class AuthSession
{
    private const string KEY = 'eora.auth';

    /** A correct password that still waits for its second step: nobody is signed in yet (D-158). */
    private const string PENDING = 'eora.auth_pending';

    private const int PENDING_LIFETIME = 600;

    /** D-B1-05: absolute session lifetime for office devices (idle timeout = SESSION_LIFETIME). */
    public const int ABSOLUTE_LIFETIME = 12 * 3600;

    public function __construct(private readonly Session $session) {}

    /** @param  bool  $mfa  a code was entered for this sign-in */
    public function start(string $userId, int $credentialVersion, bool $mfa = false): void
    {
        $this->session->regenerate(true);
        $this->session->forget(self::PENDING);
        $this->session->put(self::KEY, [
            'user_id' => $userId,
            'credential_version' => $credentialVersion,
            'logged_in_at' => Date::now()->getTimestamp(),
            'mfa_at' => $mfa ? Date::now()->getTimestamp() : null,
            'tenant_id' => null,
            'plant_id' => null,
        ]);
    }

    /** The password was right and the account has an authenticator: keep who it is until the code arrives, at most ten minutes. */
    public function startPending(string $userId, int $credentialVersion): void
    {
        $this->session->regenerate(true);
        $this->session->forget(self::KEY);
        $this->session->put(self::PENDING, ['user_id' => $userId, 'credential_version' => $credentialVersion, 'at' => Date::now()->getTimestamp()]);
    }

    /** @return array{user_id: string, credential_version: int}|null */
    public function pending(): ?array
    {
        $p = $this->session->get(self::PENDING);
        if (! is_array($p) || (int) ($p['at'] ?? 0) + self::PENDING_LIFETIME < Date::now()->getTimestamp()) {
            return null;
        }

        return ['user_id' => (string) $p['user_id'], 'credential_version' => (int) $p['credential_version']];
    }

    /** When the last authenticator or recovery code of this session was accepted; null while the account has none. */
    public function mfaAt(): ?int
    {
        $at = $this->state()['mfa_at'] ?? null;

        return $at === null ? null : (int) $at;
    }

    /**
     * A fresh code during the session. The session id stays: the screens behind the question keep polling, and a request that
     * arrives with the old id would sign the user out. The time is also kept beside the session, because such a request,
     * started before the code and finished after it, writes the older session back.
     */
    public function codeEntered(): void
    {
        $now = Date::now()->getTimestamp();
        $this->session->put(self::KEY, ['mfa_at' => $now] + $this->state());
        Cache::put($this->codeKey(), $now, self::ABSOLUTE_LIFETIME);
    }

    /** When this session last entered a code: the later of the session's own time and the one kept beside it. */
    public function lastCodeAt(): ?int
    {
        $at = $this->mfaAt();

        return $at === null ? null : max($at, (int) Cache::get($this->codeKey(), 0));
    }

    /** The authenticator was set up or changed with a code; the credential version rose, which ends every other session. */
    public function mfaEnrolled(int $credentialVersion): void
    {
        $this->session->regenerate(true);
        $this->session->put(self::KEY, ['mfa_at' => Date::now()->getTimestamp(), 'credential_version' => $credentialVersion] + $this->state());
    }

    private function codeKey(): string
    {
        return 'eora:mfa-at:'.hash('sha256', $this->session->getId());
    }

    public function mfaRemoved(int $credentialVersion): void
    {
        $this->session->regenerate(true);
        $this->session->put(self::KEY, ['mfa_at' => null, 'credential_version' => $credentialVersion] + $this->state());
    }

    public function userId(): ?string
    {
        return $this->state()['user_id'] ?? null;
    }

    public function tenantId(): ?string
    {
        return $this->state()['tenant_id'] ?? null;
    }

    public function plantId(): ?string
    {
        return $this->state()['plant_id'] ?? null;
    }

    public function credentialVersion(): int
    {
        return (int) ($this->state()['credential_version'] ?? 0);
    }

    public function loggedInAt(): int
    {
        return (int) ($this->state()['logged_in_at'] ?? 0);
    }

    /** Switching tenant regenerates the session id and clears the plant (ADR-0006). */
    /** A tenant switch starts without a plant, or with the only plant in the user's scope (D-071). */
    public function switchTenant(string $tenantId, ?string $plantId = null): void
    {
        $this->session->regenerate(true);
        $this->session->put(self::KEY, ['tenant_id' => $tenantId, 'plant_id' => $plantId] + $this->state());
    }

    public function switchPlant(string $plantId): void
    {
        $this->session->regenerate(true);
        $this->session->put(self::KEY, ['plant_id' => $plantId] + $this->state());
    }

    /** The active plant left the user's scope (assignment revoked or expired): the workspace falls back to no plant. */
    public function clearPlant(): void
    {
        $this->session->put(self::KEY, ['plant_id' => null] + $this->state());
    }

    public function context(): ?TenantContext
    {
        $user = $this->userId();

        return $user === null ? null : new TenantContext($this->tenantId(), $user);
    }

    /**
     * The signed-in user, or an exception: 401 when there is no session, 401 SESSION_EXPIRED (session ended) when the
     * absolute lifetime has passed. Every authenticated entry point goes through here.
     */
    public function requireUser(): string
    {
        $user = $this->userId() ?? throw new AuthenticationException;

        if ($this->loggedInAt() + self::ABSOLUTE_LIFETIME < Date::now()->getTimestamp()) {
            $this->end();

            throw new SessionExpiredException('Session lifetime exceeded.');
        }

        return $user;
    }

    public function end(): void
    {
        $this->session->invalidate();
        $this->session->regenerateToken();
    }

    /** @return array{user_id?: string, credential_version?: int, logged_in_at?: int, mfa_at?: ?int, tenant_id?: ?string, plant_id?: ?string} */
    private function state(): array
    {
        $state = $this->session->get(self::KEY);

        return is_array($state) ? $state : [];
    }
}
