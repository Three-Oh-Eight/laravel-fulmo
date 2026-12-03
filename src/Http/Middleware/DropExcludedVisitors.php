<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use ThreeOhEight\Fulmo\Fulmo;

/**
 * 204 without forwarding anything when the visitor is excluded from
 * measurement (Fulmo::excluded(), set with Fulmo::excludeUsing() or
 * exclude.resolver). On POST {prefix}/e, {prefix}/app and {prefix}/hm|fa|sr,
 * last in each route's list, so the 404 check, the body limit, the limiter
 * and on the app route the host's guard run first. It only sees a user when
 * the host mounts the routes with a session (the web group) or a guard; the
 * scripts component is the primary check. The consent routes never carry it.
 */
final class DropExcludedVisitors
{
    public function __construct(private readonly Fulmo $fulmo) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->fulmo->excluded($request)) {
            return response()->noContent()->header('Cache-Control', 'no-store');
        }

        return $next($request);
    }
}
