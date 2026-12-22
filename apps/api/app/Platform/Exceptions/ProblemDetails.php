<?php

declare(strict_types=1);

namespace App\Platform\Exceptions;

use App\Platform\Auth\SessionExpiredException;
use App\Platform\Messages\Message;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * RFC 9457 problem+json rendering for /api/* (doc 24 §5, ADR-0013).
 * Internal details never leak: 5xx responses carry a generic message plus a reference for support.
 */
final class ProblemDetails
{
    public const TYPE_BASE = 'https://errors.eora.app/';

    /** Policy reasons are never echoed: they can reveal permission names, scopes or other tenants' records. */
    private const array FORBIDDEN = ['status' => 403, 'code' => 'FORBIDDEN', 'title' => 'Forbidden', 'detail' => null];

    /** Serialization failure, deadlock, lock timeout (doc 24 §4): nothing was committed and a retry may succeed. */
    private const array RETRYABLE_SQLSTATES = ['40001', '40P01', '55P03'];

    /**
     * @return array{status: int, code: string, title: string, detail: string|null, message?: Message, errors?: array<string, array<int, string>>, errorMessages?: array<string, list<array{key: string, params: object}|null>>}
     */
    public static function describe(Throwable $e, bool $debug): array
    {
        return match (true) {
            $e instanceof ValidationException => self::told(422, 'VALIDATION_FAILED', Message::of('problem.validation')) + FieldMessages::of($e),
            $e instanceof DomainProblem => ['status' => $e->status, 'code' => $e->errorCode, 'title' => $e->title, 'detail' => $e->detail] + ($e->told !== null ? ['message' => $e->told] : []),
            $e instanceof SessionExpiredException => ['status' => 401, 'code' => 'SESSION_EXPIRED', 'title' => 'Session expired', 'detail' => null],
            $e instanceof AuthenticationException => ['status' => 401, 'code' => 'UNAUTHENTICATED', 'title' => 'Authentication required', 'detail' => null],
            // ADR-0006 / D-B1-08: a stale or missing XSRF token on a stateful request
            $e instanceof TokenMismatchException => ['status' => 419, 'code' => 'CSRF_TOKEN_MISMATCH', 'title' => 'Security token expired', 'detail' => null],
            // Laravel prepares AuthorizationException as AccessDeniedHttpException (or a plain HttpException for
            // denyWithStatus/denyAsNotFound) before this renderer runs; the status mapping below covers both.
            $e instanceof AuthorizationException, $e instanceof AccessDeniedHttpException => self::FORBIDDEN,
            $e instanceof ThrottleRequestsException => ['status' => 429, 'code' => 'RATE_LIMITED', 'title' => 'Too many requests', 'detail' => null],
            $e instanceof NotFoundHttpException => ['status' => 404, 'code' => 'NOT_FOUND', 'title' => 'Not found', 'detail' => null],
            self::retryable($e) => self::told(503, 'RETRYABLE_CONFLICT', Message::of('problem.retry')),
            $e instanceof MethodNotAllowedHttpException => ['status' => 405, 'code' => 'METHOD_NOT_ALLOWED', 'title' => 'Method not allowed', 'detail' => null],
            $e instanceof HttpExceptionInterface && $e->getStatusCode() < 500 => match ($e->getStatusCode()) {
                401 => ['status' => 401, 'code' => 'UNAUTHENTICATED', 'title' => 'Authentication required', 'detail' => null],
                403 => self::FORBIDDEN,
                419 => ['status' => 419, 'code' => 'CSRF_TOKEN_MISMATCH', 'title' => 'Security token expired', 'detail' => null],
                404 => ['status' => 404, 'code' => 'NOT_FOUND', 'title' => 'Not found', 'detail' => null],
                default => ['status' => $e->getStatusCode(), 'code' => 'MALFORMED_REQUEST', 'title' => 'Request rejected', 'detail' => null],
            },
            $debug => [
                'status' => $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500,
                'code' => 'INTERNAL_ERROR', 'title' => 'Internal error', 'detail' => $e->getMessage(),
            ],
            default => self::told($e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500, 'INTERNAL_ERROR', Message::of('problem.internal')),
        };
    }

    /** @return array{status: int, code: string, title: string, detail: string, message: Message} */
    private static function told(int $status, string $code, Message $message): array
    {
        return ['status' => $status, 'code' => $code, 'title' => $message->title(), 'detail' => $message->text(), 'message' => $message];
    }

    public static function render(Throwable $e, bool $debug): JsonResponse
    {
        $p = self::describe($e, $debug);
        $correlationId = (string) (Context::get('correlation_id') ?? '');

        $body = array_filter([
            'type' => self::TYPE_BASE.$p['code'],
            'title' => $p['title'],
            'status' => $p['status'],
            'code' => $p['code'],
            'detail' => $p['detail'],
            'message' => ($p['message'] ?? null)?->toArray(),
            'correlationId' => $correlationId !== '' ? $correlationId : null,
            'reference' => self::reference($correlationId),
            'errors' => $p['errors'] ?? null,
            'errorMessages' => $p['errorMessages'] ?? null,
        ], static fn ($v) => $v !== null);

        $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : (self::retryable($e) ? ['Retry-After' => '1'] : []);

        return new JsonResponse($body, $p['status'], [...$headers, 'Content-Type' => 'application/problem+json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function retryable(Throwable $e): bool
    {
        return $e instanceof QueryException && in_array((string) $e->getCode(), self::RETRYABLE_SQLSTATES, true);
    }

    /** Short, user-quotable reference derived from the correlation id (e.g. "q4zt-8m2k"). */
    public static function reference(string $correlationId): ?string
    {
        if ($correlationId === '') {
            return null;
        }
        $tail = strtolower(substr(preg_replace('/[^A-Za-z0-9]/', '', $correlationId) ?? '', -8));

        return strlen($tail) === 8 ? substr($tail, 0, 4).'-'.substr($tail, 4) : null;
    }
}
