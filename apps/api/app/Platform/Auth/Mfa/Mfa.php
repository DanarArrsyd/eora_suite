<?php

declare(strict_types=1);

namespace App\Platform\Auth\Mfa;

use App\Platform\Auth\AuthSession;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Security\SecurityHasher;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Two-step sign-in (A4, D-057, D-151, D-158): checks authenticator and recovery codes for the user of the session and keeps
 * the enrolment. The secret is encrypted with the application key before it reaches the database; only the reviewed
 * `auth_api.mfa_*` functions read or write it.
 */
final class Mfa
{
    /** D-151: an approval, an access change or a change of the authenticator itself wants a code this recent. */
    public const int RECENT = 15 * 60;

    public function __construct(private readonly AuthSession $auth, private readonly SecurityHasher $hasher) {}

    /**
     * Whether privileged roles must use an authenticator. Only a development machine or a test may switch it off
     * (EORA_MFA_REQUIRED=false); a production server ignores the setting.
     */
    public static function enforced(): bool
    {
        return app()->environment('production') || (bool) config('eora.mfa_required', true);
    }

    /**
     * A code from the app or a recovery code, accepted once. A wrong one counts towards the account's lockout.
     *
     * @throws DomainProblem 422 MFA_CODE_INVALID, 429 MFA_LOCKED
     */
    public function check(string $user, string $input, ?string $ip): void
    {
        $code = self::normalize($input);
        $factor = $this->factor($user, appCode: preg_match('/^\d{6}$/', $code) === 1);
        $accepted = false;
        if (preg_match('/^\d{6}$/', $code) === 1 && $factor->secret_enc !== null) {
            $step = Totp::match(Crypt::decryptString((string) $factor->secret_enc), $code, Date::now()->getTimestamp(), (int) $factor->last_step);
            $accepted = $step !== null && (bool) DB::connection('pgsql_auth')->selectOne('select auth_api.mfa_accept(?, ?) as ok', [$user, $step])->ok;
        } elseif (preg_match('/^[a-z2-7]{10}$/', $code) === 1) {
            $accepted = (bool) DB::connection('pgsql_auth')->selectOne('select auth_api.mfa_use_recovery(?, ?) as ok', [$user, $this->hasher->hash($code)])->ok;
        }
        if (! $accepted) {
            $this->refuse($user, $ip);
        }
    }

    /**
     * Starts an enrolment, or a change of phone: a new secret that works only after confirm().
     *
     * @return array{secret: string, qrSvg: string}
     */
    public function begin(string $user, string $account): array
    {
        $secret = Totp::secret();
        DB::connection('pgsql_auth')->select('select auth_api.mfa_begin(?, ?)', [$user, Crypt::encryptString($secret)]);
        $uri = 'otpauth://totp/'.rawurlencode('EORA:'.$account).'?'.http_build_query(['secret' => $secret, 'issuer' => 'EORA'], encoding_type: PHP_QUERY_RFC3986);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(220, 2), new SvgImageBackEnd)))->writeString($uri);

        return ['secret' => $secret, 'qrSvg' => $svg];
    }

    /**
     * The first correct code of the new secret puts it to use. Every other session of the account ends.
     *
     * @return array{version: int, recoveryCodes: list<string>}
     */
    public function confirm(string $user, string $input, ?string $ip): array
    {
        $factor = $this->factor($user);
        if ($factor->pending_secret_enc === null) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Start again', 'This set-up is no longer open. Start again and scan the new code.');
        }
        $step = Totp::match(Crypt::decryptString((string) $factor->pending_secret_enc), self::normalize($input), Date::now()->getTimestamp(), 0);
        if ($step === null) {
            $this->refuse($user, $ip);
        }
        $codes = self::recoveryCodes();
        $version = DB::connection('pgsql_auth')->selectOne('select auth_api.mfa_confirm(?, ?, ?, ?::text[]) as v', [$user, $factor->pending_secret_enc, $step, $this->hashes($codes)])->v;
        if ($version === null) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Start again', 'This set-up is no longer open. Start again and scan the new code.');
        }

        return ['version' => (int) $version, 'recoveryCodes' => $codes];
    }

    /** @return list<string> ten new codes; the old ones stop working */
    public function replaceRecoveryCodes(string $user): array
    {
        $codes = self::recoveryCodes();
        if (! (bool) DB::connection('pgsql_auth')->selectOne('select auth_api.mfa_replace_recovery(?, ?::text[]) as ok', [$user, $this->hashes($codes)])->ok) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Not set up', 'Two-step sign-in is not set up for this account.');
        }

        return $codes;
    }

    public function recoveryCodesLeft(string $user): int
    {
        return (int) $this->factor($user)->recovery_left;
    }

    /**
     * D-151, D-158: the session's last code is at most 15 minutes old. An account without an authenticator passes here: where
     * a role requires one, TenantRequest has already refused the request.
     *
     * @throws DomainProblem 403 STEP_UP_REQUIRED
     */
    public function requireRecent(): void
    {
        $at = $this->auth->lastCodeAt();
        if ($at !== null && $at + self::RECENT < Date::now()->getTimestamp()) {
            throw new DomainProblem(403, 'STEP_UP_REQUIRED', 'Code needed', 'Enter a code from your authenticator app to continue.');
        }
    }

    private function factor(string $user, bool $appCode = false): stdClass
    {
        $factor = DB::connection('pgsql_auth')->selectOne('select secret_enc, pending_secret_enc, last_step, recovery_left, locked, exhausted from auth_api.mfa_factor(?)', [$user]);
        if ($appCode && (bool) $factor->exhausted) {
            throw new DomainProblem(429, 'MFA_LOCKED', 'Too many wrong codes', 'Too many wrong codes. Use a recovery code, or ask an administrator to reset two-step sign-in.');
        }
        if ((bool) $factor->locked) {
            throw new DomainProblem(429, 'MFA_LOCKED', 'Too many wrong codes', 'Too many wrong codes. Wait 15 minutes, then try again.');
        }

        return $factor;
    }

    private function refuse(string $user, ?string $ip): never
    {
        DB::connection('pgsql_auth')->select('select auth_api.mfa_failure(?, ?)', [$user, $this->hasher->hash($ip)]);

        throw new DomainProblem(422, 'MFA_CODE_INVALID', 'Code not accepted', 'This code is not correct or was already used. Wait for the next one and try again.');
    }

    private static function normalize(string $input): string
    {
        return strtolower((string) preg_replace('/[\s-]+/', '', $input));
    }

    /** @return list<string> ten codes of fifty random bits, written as "abcde-fghij" */
    private static function recoveryCodes(): array
    {
        return array_map(static function (): string {
            $code = strtolower(substr(Totp::base32(random_bytes(7)), 0, 10));

            return substr($code, 0, 5).'-'.substr($code, 5);
        }, range(1, 10));
    }

    /** @param  list<string>  $codes */
    private function hashes(array $codes): string
    {
        return '{'.implode(',', array_map(fn (string $c): string => (string) $this->hasher->hash(self::normalize($c)), $codes)).'}';
    }
}
