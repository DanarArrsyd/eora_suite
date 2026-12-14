<?php

use App\Platform\Auth\AuthSession;
use App\Platform\Auth\Http\Middleware\FlushSecurityEvents;
use App\Platform\Auth\Http\Middleware\TenantRequest;
use App\Platform\Exceptions\ProblemDetails;
use App\Platform\Exceptions\QueryFailureReport;
use App\Platform\Http\Middleware\AssignCorrelationId;
use App\Platform\Http\Middleware\SecurityHeaders;
use App\Platform\Security\SecurityEvent;
use App\Platform\Security\SecurityEventRecorder;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api',
    )
    ->withCommands([__DIR__.'/../app/Platform/Auth/Delivery', __DIR__.'/../app/Platform/Auth/Mfa', __DIR__.'/../app/Platform/Provisioning', __DIR__.'/../app/Platform/Outbox', __DIR__.'/../app/Platform/Demo', __DIR__.'/../app/Platform/Export', __DIR__.'/../app/Platform/Import', __DIR__.'/../app/Modules/Inventory/Console', __DIR__.'/../app/Modules/Delivery/Console', __DIR__.'/../app/Modules/Planning/Console', __DIR__.'/../app/Modules/Production/Console'])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([SecurityHeaders::class, AssignCorrelationId::class]);
        // Sanctum stateful SPA (ADR-0006): session cookie + XSRF for requests from the app's own origin
        $middleware->statefulApi();
        $middleware->api(prepend: [FlushSecurityEvents::class]);
        $middleware->alias(['tenant' => TenantRequest::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // the values of a failed query never reach the log (D-159)
        $exceptions->report(function (QueryException|DeadlockException $e): void {
            QueryFailureReport::log($e);
        })->stop();
        // Every /api/* error is RFC 9457 problem+json (doc 24 §5); other paths keep Laravel defaults.
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*')) {
                $response = ProblemDetails::render($e, (bool) config('app.debug'));

                // denied access of a signed-in user becomes a durable security event (doc 25 §8, T-ISO-01)
                // (being asked for a code or for the set-up of an authenticator is no denied access)
                $code = $response->getData(true)['code'] ?? null;
                if (in_array($response->getStatusCode(), [403, 404], true) && ! in_array($code, ['STEP_UP_REQUIRED', 'MFA_ENROLLMENT_REQUIRED', 'SIGN_IN_AGAIN'], true) && $request->hasSession() && app(AuthSession::class)->userId() !== null) {
                    $correlation = (string) (Context::get('correlation_id') ?? '');
                    app(SecurityEventRecorder::class)->record(new SecurityEvent(
                        action: match ($response->getStatusCode() === 403 ? $code : 'NOT_FOUND') {
                            'NOT_FOUND' => 'access.not_found',
                            'SCOPE_FORBIDDEN' => 'access.scope_forbidden',
                            'SOD_VIOLATION' => 'access.sod_violation',
                            default => 'access.forbidden',
                        },
                        route: substr((string) ($request->route()?->getName() ?? $request->path()), 0, 200),
                        httpStatus: $response->getStatusCode(),
                        correlationId: preg_match('/^[A-Za-z0-9_-]{8,64}$/', $correlation) === 1 ? $correlation : null,
                    ));
                }

                return $response;
            }

            return null;
        });
    })->create();
