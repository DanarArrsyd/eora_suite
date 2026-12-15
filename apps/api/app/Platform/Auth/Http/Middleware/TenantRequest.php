<?php

declare(strict_types=1);

namespace App\Platform\Auth\Http\Middleware;

use App\Platform\Access\Authorizer;
use App\Platform\Auth\AuthSession;
use App\Platform\Auth\Mfa\Mfa;
use App\Platform\Auth\SessionExpiredException;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Business-route unit of work (doc 25 §6.2): the whole request runs inside one TenantTransaction with the signed
 * context of the session's user and active tenant. Inside it, the user's credential version and ACTIVE membership
 * are re-checked under RLS (R-39), and an account whose roles here approve or administer access gets nothing without an
 * authenticator (D-158) — also when the role was granted during the session. One user sends at most `eora.requests_per_minute` requests (D-159). GET runs read-only. 2xx/3xx commit; any 4xx/5xx response rolls back. A route that
 * opts in with `tenant:retry` runs again, up to three times, after a deadlock or a serialization failure (ADR-0014
 * §3) — only routes whose work is idempotent and has no effect outside the transaction (ledger postings).
 */
final class TenantRequest
{
    public function __construct(private readonly AuthSession $auth, private readonly TenantTransaction $transaction, private readonly Authorizer $authorizer) {}

    public function handle(Request $request, Closure $next, string ...$options): Response
    {
        $user = $this->auth->requireUser(); // includes the absolute lifetime (D-B1-05)
        $tenant = $this->auth->tenantId() ?? throw new AccessDeniedHttpException('No active tenant.');
        // D-159: one signed-in user, all tenants and tabs together; counted before any database work
        $key = 'requests:user:'.$user;
        if (! RateLimiter::attempt($key, (int) config('eora.requests_per_minute'), static fn (): bool => true)) {
            throw new ThrottleRequestsException(headers: ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        try {
            return $this->transaction->run(new TenantContext($tenant, $user), function (EoraPostgresConnection $db) use ($request, $next, $user): Response {
                if ($request->isMethodSafe()) {
                    $db->statement('set local transaction_read_only = on');
                }
                $row = $db->selectOne(
                    "select u.credential_version from users u join memberships m on m.user_id = u.id and m.status = 'ACTIVE' where u.id = ?",
                    [$user],
                );
                if ($row === null || (int) $row->credential_version !== $this->auth->credentialVersion()) {
                    throw new SessionExpiredException('Session no longer valid.');
                }

                // a session without a code belongs to an account without an authenticator: enrolling ends the other sessions
                if ($this->auth->mfaAt() === null && Mfa::enforced() && $this->authorizer->privileged($db)) {
                    throw new DomainProblem(403, 'MFA_ENROLLMENT_REQUIRED', 'Two-step sign-in needed', 'Your roles require two-step sign-in. Set it up to continue.');
                }

                $response = $next($request);
                if ($response->getStatusCode() >= 400) {
                    throw new RollbackWithResponse($response);
                }

                return $response;
            }, attempts: in_array('retry', $options, true) && ! $request->isMethodSafe() ? 3 : 1);
        } catch (RollbackWithResponse $rollback) {
            return $rollback->response;
        } catch (SessionExpiredException $e) {
            $this->auth->end();

            throw $e;
        }
    }
}
