<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Controllers;

use Illuminate\Http\Request;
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
 *
 * Caching follows the ?v= query. When it equals the module's content version
 * (the URL Fulmo::performanceScriptUrl() emits) the answer is cached for a
 * year as immutable: new content gets a new URL. Without the query, or with
 * another version (an old page, or a rolling deploy where this server still
 * has a different file), it is cached for SHORT_MAX_AGE only, so a CDN never
 * pins this content to a URL that names other content.
 */
final class PerformanceScriptController
{
    public const string FILE = __DIR__.'/../../../public/fulmo-perf.min.js';

    public const int VERSIONED_MAX_AGE = 31536000;

    public const int SHORT_MAX_AGE = 300;

    public function __invoke(Request $request, Fulmo $fulmo): BinaryFileResponse
    {
        abort_unless($fulmo->performanceEnabled() && is_file(self::FILE), 404);

        $response = new BinaryFileResponse(self::FILE, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ], true, null, true, true);

        $requested = $request->query(Fulmo::VERSION_QUERY);
        $current = $fulmo->assetVersion(self::FILE);

        if ($current !== null && $requested === $current) {
            return $response->setPublic()->setMaxAge(self::VERSIONED_MAX_AGE)->setImmutable();
        }

        return $response->setPublic()->setMaxAge(self::SHORT_MAX_AGE);
    }
}
