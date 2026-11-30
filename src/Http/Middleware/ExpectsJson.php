<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks the request as a JSON API call (Accept: application/json) for
 * POST {prefix}/app, so the host app's guard answers 401 JSON instead of a
 * redirect to its login page, and its exception handler renders every error
 * as JSON, without the host configuring shouldRenderJsonWhen(). The service
 * provider puts it first in the middleware priority, so it runs before the
 * host's Authenticate and limiter even when the routes sit in a group.
 */
final class ExpectsJson
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        // Symfony memoizes the parsed Accept header; drop a copy read earlier.
        (function (): void {
            $this->acceptableContentTypes = null;
        })->call($request);

        return $next($request);
    }
}
