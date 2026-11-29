<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Controllers;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ThreeOhEight\Fulmo\Fulmo;

/**
 * `GET {consent_prefix}/consent.js`: the vendored Fulmo consent bundle
 * (public/fulmo-consent.min.js, see public/VERSION), the banner the one
 * <x-fulmo::scripts /> call renders as its first tag. Served from the
 * package itself, so `composer update` ships a new bundle without
 * `vendor:publish`. A static file: it sets no cookie and reads no consent.
 * 404 while the consent side is off (EnsureEnabled).
 *
 * Caching follows the ?v= query exactly as PerformanceScriptController does:
 * a year as immutable under the file's own content version, SHORT_MAX_AGE
 * otherwise.
 */
final class ConsentScriptController
{
    public const string FILE = __DIR__.'/../../../public/fulmo-consent.min.js';

    public const int VERSIONED_MAX_AGE = 31536000;

    public const int SHORT_MAX_AGE = 300;

    public function __invoke(Request $request, Fulmo $fulmo): BinaryFileResponse
    {
        abort_unless(is_file(self::FILE), 404);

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
