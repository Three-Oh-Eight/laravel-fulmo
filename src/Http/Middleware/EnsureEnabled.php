<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use ThreeOhEight\Fulmo\Fulmo;
use ThreeOhEight\Fulmo\Recording\Recording;

/**
 * 404 for an endpoint whose side is switched off, so nothing answers that no
 * rendered tag calls. The parameter names the side: `tracker` (the beacon,
 * Fulmo::enabled()), `consent` (the banner's config and consent-log,
 * Fulmo::consentEnabled()), `any` (the config track.js and the banner
 * share, served while either is on), or `heatmap`, `forms` and `replay`
 * (a recording beacon, Fulmo::recordingEnabled()), or `app` (the native app
 * ingest, Fulmo::appEnabled()).
 */
final class EnsureEnabled
{
    public const string TRACKER = 'tracker';

    public const string CONSENT = 'consent';

    public const string ANY = 'any';

    public const string HEATMAP = 'heatmap';

    public const string FORMS = 'forms';

    public const string REPLAY = 'replay';

    /** The native app ingest, Fulmo::appEnabled(). */
    public const string APP = 'app';

    public function __construct(private readonly Fulmo $fulmo) {}

    public function handle(Request $request, Closure $next, string $side = self::TRACKER): Response
    {
        $enabled = match ($side) {
            self::CONSENT => $this->fulmo->consentEnabled(),
            self::ANY => $this->fulmo->enabled() || $this->fulmo->consentEnabled(),
            self::HEATMAP => $this->fulmo->recordingEnabled(Recording::Heatmap),
            self::FORMS => $this->fulmo->recordingEnabled(Recording::Forms),
            self::REPLAY => $this->fulmo->recordingEnabled(Recording::Replay),
            self::APP => $this->fulmo->appEnabled(),
            default => $this->fulmo->enabled(),
        };

        abort_unless($enabled, 404);

        return $next($request);
    }
}
