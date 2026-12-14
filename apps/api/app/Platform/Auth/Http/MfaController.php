<?php

declare(strict_types=1);

namespace App\Platform\Auth\Http;

use App\Platform\Access\Authorizer;
use App\Platform\Auth\AuthSession;
use App\Platform\Auth\Mfa\Mfa;
use App\Platform\Auth\SessionExpiredException;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The signed-in user's own authenticator (A4, D-158): set up, change of phone, recovery codes, turning it off where no role
 * requires it. Codes themselves are entered at `POST /auth/mfa/verify` (AuthController).
 */
final class MfaController
{
    public function __construct(
        private readonly AuthSession $auth,
        private readonly Mfa $mfa,
        private readonly TenantTransaction $transaction,
        private readonly Authorizer $authorizer,
    ) {}

    /** Whether two-step sign-in is on, whether a role requires it, and how many recovery codes are left. */
    public function show(): JsonResponse
    {
        $user = $this->user();

        return response()->json(['data' => [
            'enrolled' => $user->mfa_enrolled_at !== null,
            'required' => $this->required($user),
            'enrolledAt' => $user->mfa_enrolled_at === null ? null : (string) $user->mfa_enrolled_at,
            'recoveryCodesLeft' => $user->mfa_enrolled_at === null ? 0 : $this->mfa->recoveryCodesLeft((string) $user->id),
        ]]);
    }

    /**
     * Start: a new secret as a QR code and as text. With an authenticator in use this is a change of phone and needs a code at
     * most 15 minutes old; the old phone keeps working until the new one is confirmed. The first set-up needs a sign-in that
     * recent, so a session left open cannot be bound to a stranger's phone.
     */
    public function begin(): JsonResponse
    {
        $user = $this->user();
        if ($user->mfa_enrolled_at !== null) {
            $this->mfa->requireRecent();
        } elseif ($this->auth->loggedInAt() + Mfa::RECENT < Date::now()->getTimestamp()) {
            throw new DomainProblem(403, 'SIGN_IN_AGAIN', 'Sign in again', 'For your safety, sign out and sign in again before setting up two-step sign-in.');
        }

        return response()->json(['data' => $this->mfa->begin((string) $user->id, (string) $user->email_display)], 201);
    }

    /** The first code of the new secret turns it on. Answers with ten recovery codes, shown once; every other session ends. */
    public function confirm(Request $request): JsonResponse
    {
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:20']])['code'];
        $user = $this->user();
        $result = $this->mfa->confirm((string) $user->id, $code, $request->ip());
        $this->auth->mfaEnrolled($result['version']);

        return response()->json(['data' => [
            /** @var list<string> */
            'recoveryCodes' => $result['recoveryCodes'],
        ]]);
    }

    /** Ten new recovery codes, shown once; the old ones stop working. Needs a code at most 15 minutes old. */
    public function recoveryCodes(): JsonResponse
    {
        $user = $this->user();
        $this->mfa->requireRecent();

        return response()->json(['data' => [
            /** @var list<string> */
            'recoveryCodes' => $this->mfa->replaceRecoveryCodes((string) $user->id),
        ]]);
    }

    /** Turn it off. Refused while a role in any of the account's tenants requires it; needs a code at most 15 minutes old. */
    public function disable(): Response
    {
        $user = $this->user();
        if ($this->required($user)) {
            throw new DomainProblem(409, 'MFA_REQUIRED', 'Required for your roles', 'Your roles require two-step sign-in.');
        }
        $this->mfa->requireRecent();
        $version = DB::connection('pgsql_auth')->selectOne('select auth_api.mfa_disable(?) as v', [$user->id])->v;
        if ($version !== null) {
            $this->auth->mfaRemoved((int) $version);
        }

        return response()->noContent();
    }

    private function user(): stdClass
    {
        $id = $this->auth->requireUser();
        $user = $this->transaction->run(TenantContext::tenantless($id), fn (EoraPostgresConnection $db) => $db->selectOne(
            'select id, email_display, credential_version, mfa_enrolled_at from users where id = ?', [$id]));
        if ($user === null || (int) $user->credential_version !== $this->auth->credentialVersion()) {
            $this->auth->end();

            throw new SessionExpiredException('Credentials changed.');
        }

        return $user;
    }

    /** The authenticator belongs to the account, so every tenant it is active in counts, not only the one that is open. */
    private function required(stdClass $user): bool
    {
        if (! Mfa::enforced()) {
            return false;
        }
        $tenants = $this->transaction->run(TenantContext::tenantless((string) $user->id), fn (EoraPostgresConnection $db) => $db->select('select id from tenants'));
        foreach ($tenants as $tenant) {
            if ($this->transaction->run(new TenantContext((string) $tenant->id, (string) $user->id), fn (EoraPostgresConnection $db) => $this->authorizer->privileged($db))) {
                return true;
            }
        }

        return false;
    }
}
