<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Controllers;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ThreeOhEight\Fulmo\Fulmo;

/**
 * `GET {prefix}/perf.js`: the vendored Fulmo performance module
 * (public/fulmo-perf.min.js, see public/VERSION), the file track.js loads
 * from the tag's data-perf attribute. A static file: whether it is requested
 * at all is decided in the browser (tier 1 or more, collect.perf, no bot,
 * consent stored before the page started). 404 while the tracker is off
 * (EnsureEnabled) or while performance.enabled is off. It sets no cookie and
 * reads no consent.
 */
final class PerformanceScriptController
{
    public const string FILE = __DIR__.'/../../../public/fulmo-perf.min.js';

    public function __invoke(Fulmo $fulmo): BinaryFileResponse
    {
        abort_unless($fulmo->performanceEnabled() && is_file(self::FILE), 404);

        $response = new BinaryFileResponse(self::FILE, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ], true, null, true, true);

        return $response->setPublic()->setMaxAge(3600);
    }
}
