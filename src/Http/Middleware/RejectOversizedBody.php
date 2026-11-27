<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a POST whose declared Content-Length is over the limit with a 413,
 * before the controller reads the body at all. The limit is the middleware
 * parameter, else fulmo-forwarder.routes.max_body_bytes. A request without a
 * numeric Content-Length passes; the controllers measure the body themselves.
 */
final class RejectOversizedBody
{
    public function handle(Request $request, Closure $next, ?string $maxBytes = null): Response
    {
        $limit = $maxBytes !== null && ctype_digit($maxBytes)
            ? (int) $maxBytes
            : (int) config('fulmo-forwarder.routes.max_body_bytes', 16384);

        $length = $request->headers->get('Content-Length');

        if (is_string($length) && ctype_digit($length) && (int) $length > $limit) {
            return response()->noContent(413)->header('Cache-Control', 'no-store');
        }

        return $next($request);
    }
}
