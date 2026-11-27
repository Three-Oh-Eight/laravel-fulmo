<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use ThreeOhEight\Fulmo\Fulmo;

/**
 * 404 for the tracker and consent endpoints while the forwarder is off: the
 * banner and the loader only render while it is on, so nothing legitimate
 * calls them then.
 */
final class EnsureEnabled
{
    public function __construct(private readonly Fulmo $fulmo) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->fulmo->enabled(), 404);

        return $next($request);
    }
}
