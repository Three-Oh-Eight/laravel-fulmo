<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Controllers;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ThreeOhEight\Fulmo\Fulmo;
use ThreeOhEight\Fulmo\Recording\Recording;

/**
 * `GET {prefix}/heatmap.js|forms.js|replay.js`: the vendored Fulmo recording
 * scripts (public/fulmo-heatmap.min.js, fulmo-forms.min.js and
 * fulmo-replay.min.js, see public/VERSION). They are rendered by
 * <x-fulmo::tracker /> as `type="text/plain" data-consent="a rec"` tags, which
 * the banner activates only after the visitor granted Analytics and
 * Recordings. A static file: it sets no cookie and reads no consent. 404 while
 * the feature is off (Fulmo::recordingEnabled(), which includes the tracker).
 *
 * Caching follows the ?v= query exactly as PerformanceScriptController does:
 * a year as immutable under the file's own content version, SHORT_MAX_AGE
 * otherwise.
 */
final class RecordingScriptController
{
    public const int VERSIONED_MAX_AGE = 31536000;

    public const int SHORT_MAX_AGE = 300;

    public function __invoke(Request $request, Fulmo $fulmo, string $recording): BinaryFileResponse
    {
        $feature = Recording::from($recording);
        $file = self::file($feature);

        abort_unless($fulmo->recordingEnabled($feature) && is_file($file), 404);

        $response = new BinaryFileResponse($file, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ], true, null, true, true);

        $requested = $request->query(Fulmo::VERSION_QUERY);
        $current = $fulmo->assetVersion($file);

        if ($current !== null && $requested === $current) {
            return $response->setPublic()->setMaxAge(self::VERSIONED_MAX_AGE)->setImmutable();
        }

        return $response->setPublic()->setMaxAge(self::SHORT_MAX_AGE);
    }

    /** The vendored script of a feature. */
    public static function file(Recording $recording): string
    {
        return __DIR__.'/../../../public/'.$recording->scriptFile();
    }
}
