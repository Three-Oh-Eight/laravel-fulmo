<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use ThreeOhEight\Fulmo\App\AppBatchReader;
use ThreeOhEight\Fulmo\Consent\ConsentRecordBuilder;
use ThreeOhEight\Fulmo\Fulmo;
use ThreeOhEight\Fulmo\Recording\Recording;

/**
 * Global middleware, prepended by the provider while
 * fulmo-forwarder.routes.global_body_guard is on, so an oversized body for a
 * Fulmo POST endpoint is refused on its Content-Length before TrimStrings and
 * ConvertEmptyStringsToNull json-decode it. RejectOversizedBody is route
 * middleware and so only runs after the global stack has parsed the body; it
 * stays as the second line. The answer is the same: 413 with no-store, also
 * while the endpoint's feature is switched off. A request without a numeric
 * Content-Length is measured by its body instead.
 */
final class GuardFulmoBodySize
{
    public function handle(Request $request, Closure $next): Response
    {
        $limit = $this->limit($request);

        if ($limit !== null && RejectOversizedBody::bodyLength($request) > $limit) {
            return response()->noContent(413)->header('Cache-Control', 'no-store');
        }

        return $next($request);
    }

    /**
     * The guarded POST paths, normalised, with each one's body limit in bytes.
     * A new endpoint adds one entry here.
     *
     * @return array<string, int>
     */
    public static function limits(): array
    {
        $fulmo = app(Fulmo::class);
        $tracker = $fulmo->trackerBase();
        $consent = $fulmo->consentBase();

        return [
            self::normalise($tracker.'/e') => (int) config('fulmo-forwarder.routes.max_body_bytes', 16384),
            self::normalise($consent.'/consent-log') => ConsentRecordBuilder::MAX_BODY_BYTES,
            self::normalise($tracker.'/hm') => $fulmo->recordingMaxBodyBytes(Recording::Heatmap),
            self::normalise($tracker.'/fa') => $fulmo->recordingMaxBodyBytes(Recording::Forms),
            self::normalise($tracker.'/sr') => $fulmo->recordingMaxBodyBytes(Recording::Replay),
            self::normalise($tracker.'/app') => app(AppBatchReader::class)->maxBodyBytes(),
        ];
    }

    private function limit(Request $request): ?int
    {
        // The real method: isMethod() honours X-HTTP-Method-Override and
        // _method, so an override would skip the guard while the body is
        // still parsed.
        if ($request->getRealMethod() !== 'POST' || ! (bool) config('fulmo-forwarder.routes.global_body_guard', true)) {
            return null;
        }

        // Route matching URL-decodes the path, so the guard must as well:
        // otherwise POST /fulmo/%65 reaches the route unguarded.
        return self::limits()[self::normalise($request->decodedPath())] ?? null;
    }

    /**
     * A path without leading, trailing or repeated slashes, so an empty
     * route prefix yields "e", as the route's own URI does.
     */
    private static function normalise(string $path): string
    {
        return trim((string) preg_replace('#/+#', '/', $path), '/');
    }
}
