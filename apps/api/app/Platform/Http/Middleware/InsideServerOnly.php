<?php

declare(strict_types=1);

namespace App\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A route that exists only for checks inside the server (D-159): a request that came through Cloudflare, which always sets
 * CF-Connecting-IP, gets 404. Decided by Laravel after routing, so it holds however the path is written.
 */
final class InsideServerOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->headers->has('CF-Connecting-IP')) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
