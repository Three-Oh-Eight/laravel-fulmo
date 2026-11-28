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
 * numeric Content-Length is measured by its body instead.
 */
final class RejectOversizedBody
{
    public function handle(Request $request, Closure $next, ?string $maxBytes = null): Response
    {
        $limit = $maxBytes !== null && ctype_digit($maxBytes)
            ? (int) $maxBytes
            : (int) config('fulmo-forwarder.routes.max_body_bytes', 16384);

        if (self::bodyLength($request) > $limit) {
            return response()->noContent(413)->header('Cache-Control', 'no-store');
        }

        return $next($request);
    }

    /** The declared Content-Length, else the length of the body itself. */
    public static function bodyLength(Request $request): int
    {
        $length = $request->headers->get('Content-Length');

        if (is_string($length) && ctype_digit($length)) {
            return (int) $length;
        }

        return strlen($request->getContent());
    }
}
