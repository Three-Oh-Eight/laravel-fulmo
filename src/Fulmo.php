<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo;

use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use ThreeOhEight\Fulmo\Consent\ConsentRateKey;
use ThreeOhEight\Fulmo\Consent\ConsentRecordBuilder;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Contracts\RecordingTransport;
use ThreeOhEight\Fulmo\Http\Controllers\ConsentConfigController;
use ThreeOhEight\Fulmo\Http\Controllers\ConsentLogController;
use ThreeOhEight\Fulmo\Http\Controllers\PerformanceScriptController;
use ThreeOhEight\Fulmo\Http\Controllers\RecordingController;
use ThreeOhEight\Fulmo\Http\Controllers\RecordingScriptController;
use ThreeOhEight\Fulmo\Http\Controllers\TrackerController;
use ThreeOhEight\Fulmo\Http\Controllers\TrackerScriptController;
use ThreeOhEight\Fulmo\Http\Middleware\EnsureEnabled;
use ThreeOhEight\Fulmo\Http\Middleware\RejectOversizedBody;
use ThreeOhEight\Fulmo\Recording\Recording;
use ThreeOhEight\Fulmo\Tracker\ScriptVersion;

class Fulmo
{
    public const string TRACKER_LIMITER = 'fulmo-tracker';

    public const string CONSENT_CONFIG_LIMITER = 'fulmo-consent-config';

    public const string CONSENT_LOG_LIMITER = 'fulmo-consent-log';

    /** Config requests per minute per address; the banner and track.js fetch it once per page at most. */
    public const int CONSENT_CONFIG_PER_MINUTE = 120;

    /** Where the fulmo-assets tag publishes the consent bundle, relative to the public path and the site root. */
    public const string CONSENT_SCRIPT_PATH = 'vendor/fulmo/fulmo-consent.min.js';

    /** The route path of the bundled track.js relative to the tracker prefix. */
    public const string TRACKER_SCRIPT_PATH = 'track.js';

    /** The query parameter that carries a shipped file's content version. */
    public const string VERSION_QUERY = 'v';

    /** Hex characters of the sha256 content hash kept as the version. */
    public const int VERSION_LENGTH = 12;

    /**
     * Content versions by absolute path, memoized for the life of this
     * (singleton) instance, so one process hashes each file once.
     *
     * @var array<string, string>
     */
    private array $assetVersions = [];

    public function __construct(private readonly Container $app) {}

    /**
     * Whether the tracker is switched on (fulmo-forwarder.enabled,
     * FULMO_TRACKER_ENABLED): it gates POST {prefix}/e. The consent side does
     * not depend on it; see consentEnabled().
     */
    public function enabled(): bool
    {
        return (bool) config('fulmo-forwarder.enabled', false);
    }

    /**
     * Whether the consent side is switched on (fulmo-forwarder.consent.enabled,
     * FULMO_CONSENT_ENABLED, default true): the banner bundle tag and the
     * consent config and consent-log routes, whatever enabled() says.
     */
    public function consentEnabled(): bool
    {
        return (bool) config('fulmo-forwarder.consent.enabled', true);
    }

    /** The site Fulmo knows this app by: the tags' data-site and every event's `s`. */
    public function site(): string
    {
        return trim((string) config('fulmo-forwarder.site', ''));
    }

    /**
     * Whether the loader injects the track.js this package ships (GET
     * {prefix}/track.js, public/fulmo-track.min.js): script_url is null or
     * empty, the default.
     */
    public function usesBundledTracker(): bool
    {
        return trim((string) config('fulmo-forwarder.script_url', '')) === '';
    }

    /**
     * The bare track.js URL: script_url when set (an external track.js, for
     * example https://fulmo.io/js/track.js), else the same-origin path of
     * GET {prefix}/track.js.
     */
    public function scriptUrl(): string
    {
        if ($this->usesBundledTracker()) {
            return $this->trackerBase().'/'.self::TRACKER_SCRIPT_PATH;
        }

        return trim((string) config('fulmo-forwarder.script_url', ''));
    }

    /**
     * The track.js URL the loader injects, always with ?v= once a version is
     * known. The bundled copy carries the content version of the vendored
     * file, like the performance and recording scripts. An external
     * script_url carries the version Fulmo publishes at {script_url}.version
     * (ScriptVersion, read from the app cache, refreshed after the response),
     * so a new track.js is fetched at once despite its one year max-age; it
     * is bare while no version is known or script_version.enabled is off.
     */
    public function trackerScriptUrl(): string
    {
        $url = $this->scriptUrl();

        if ($this->usesBundledTracker()) {
            return $this->versionedUrl($url, TrackerScriptController::FILE);
        }

        $version = $this->app->make(ScriptVersion::class)->current($url);

        if ($version === null) {
            return $url;
        }

        $fragment = '';

        if (($hash = strpos($url, '#')) !== false) {
            $fragment = substr($url, $hash);
            $url = substr($url, 0, $hash);
        }

        return $url.(str_contains($url, '?') ? '&' : '?').self::VERSION_QUERY.'='.$version.$fragment;
    }

    /**
     * Whether the inline loader renders and may inject track.js: enabled()
     * plus a site (scriptUrl() always has a value). It also decides
     * cspSources().
     */
    public function trackerEnabled(): bool
    {
        return $this->enabled() && $this->site() !== '';
    }

    /** Whether performance monitoring is switched on (fulmo-forwarder.performance.enabled, FULMO_PERFORMANCE_ENABLED). */
    public function performanceEnabled(): bool
    {
        return (bool) config('fulmo-forwarder.performance.enabled', false);
    }

    /**
     * Whether a recording feature is switched on: the tracker (enabled())
     * plus fulmo-forwarder.{heatmap|forms|replay}.enabled
     * (FULMO_HEATMAP_ENABLED, FULMO_FORMS_ENABLED, FULMO_REPLAY_ENABLED,
     * each off by default). It gates POST {prefix}/hm|fa|sr.
     */
    public function recordingEnabled(Recording $recording): bool
    {
        return $this->enabled() && (bool) config('fulmo-forwarder.'.$recording->configKey().'.enabled', false);
    }

    /** The request body limit in bytes of a recording beacon: its max_body_bytes, else the default. */
    public function recordingMaxBodyBytes(Recording $recording): int
    {
        $limit = config('fulmo-forwarder.'.$recording->configKey().'.max_body_bytes');

        return is_numeric($limit) && (int) $limit > 0 ? (int) $limit : $recording->defaultMaxBodyBytes();
    }

    /**
     * track.js's data-perf: the same-origin path of GET {prefix}/perf.js
     * while the tracker and performance monitoring are on, else null (no
     * attribute, so track.js never loads the module). It carries the
     * vendored module's content version (?v=), so a new release is fetched
     * at once by CDNs and browsers.
     */
    public function performanceScriptUrl(): ?string
    {
        if (! $this->enabled() || ! $this->performanceEnabled()) {
            return null;
        }

        return $this->versionedUrl($this->trackerBase().'/perf.js', PerformanceScriptController::FILE);
    }

    /** The route path of a recording script relative to the tracker prefix: heatmap.js, forms.js or replay.js. */
    private function recordingScriptPath(Recording $recording): string
    {
        return $recording->configKey().'.js';
    }

    /**
     * A recording script's src: the same-origin path of
     * GET {prefix}/heatmap.js|forms.js|replay.js with the vendored file's
     * content version (?v=), so a new release is fetched at once. The tag is
     * type="text/plain" until the visitor grants Analytics and Recordings.
     */
    public function recordingScriptUrl(Recording $recording): string
    {
        return $this->versionedUrl(
            $this->trackerBase().'/'.$this->recordingScriptPath($recording),
            RecordingScriptController::file($recording),
        );
    }

    /**
     * The consent bundle's src: /vendor/fulmo/fulmo-consent.min.js with the
     * content version (?v=) of the copy published in the public path, the
     * file the web server really serves, so the URL changes on every
     * republish with new content. Without a published copy the URL carries
     * no version.
     */
    public function consentScriptUrl(): string
    {
        return $this->versionedUrl('/'.self::CONSENT_SCRIPT_PATH, public_path(self::CONSENT_SCRIPT_PATH));
    }

    /**
     * A file's content version: the first VERSION_LENGTH hex characters of
     * its sha256, memoized per process. Null when the file is missing or
     * unreadable; a miss is not memoized, so a later publish is picked up.
     */
    public function assetVersion(string $path): ?string
    {
        if (isset($this->assetVersions[$path])) {
            return $this->assetVersions[$path];
        }

        $hash = is_file($path) && is_readable($path) ? hash_file('sha256', $path) : false;

        if ($hash === false) {
            return null;
        }

        return $this->assetVersions[$path] = substr($hash, 0, self::VERSION_LENGTH);
    }

    /** The URL with ?v={assetVersion($path)}, or the bare URL when the file has no version. */
    private function versionedUrl(string $url, string $path): string
    {
        $version = $this->assetVersion($path);

        return $version === null ? $url : $url.'?'.self::VERSION_QUERY.'='.$version;
    }

    /** track.js's data-base: the same-origin path its config and beacons use. */
    public function trackerBase(): string
    {
        return '/'.trim((string) config('fulmo-forwarder.routes.prefix', 'fulmo'), '/');
    }

    /** The consent bundle's data-base. */
    public function consentBase(): string
    {
        return '/'.trim((string) config('fulmo-forwarder.routes.consent_prefix', 'consent'), '/');
    }

    /**
     * Register the tracker and consent routes. Call it outside the web group.
     *
     * GET {consent_prefix}/config and GET {prefix}/config answer the banner's
     * and track.js's configuration; POST {consent_prefix}/consent-log takes a
     * consent proof and POST {prefix}/e a beacon. The two POSTs are sent with
     * credentials omitted, so routes.without_middleware (session, CSRF) is
     * stripped from them. EnsureEnabled and RejectOversizedBody run first:
     * the consent routes answer while consentEnabled(), the beacon while
     * enabled() (the tracker), and GET {prefix}/config while either is on.
     * GET {prefix}/track.js serves the bundled tracker while enabled() is on.
     * GET {prefix}/perf.js serves the performance module while enabled() and
     * performanceEnabled() are both on. POST {prefix}/hm, {prefix}/fa and
     * {prefix}/sr (routes fulmo.heatmap, fulmo.forms, fulmo.replay) take the
     * recording beacons while recordingEnabled() says so, each with its own
     * body limit and limiter (Recording::limiter()).
     */
    public function routes(): void
    {
        $without = array_values(array_filter(
            (array) config('fulmo-forwarder.routes.without_middleware', []),
            static fn (mixed $middleware): bool => is_string($middleware) && $middleware !== '',
        ));

        Route::prefix(trim($this->consentBase(), '/'))
            ->name('fulmo.consent.')
            ->middleware(EnsureEnabled::class.':'.EnsureEnabled::CONSENT)
            ->group(function () use ($without): void {
                Route::get('config', ConsentConfigController::class)
                    ->middleware('throttle:'.self::CONSENT_CONFIG_LIMITER)
                    ->name('config');

                Route::post('consent-log', ConsentLogController::class)
                    ->middleware([
                        RejectOversizedBody::class.':'.ConsentRecordBuilder::MAX_BODY_BYTES,
                        'throttle:'.self::CONSENT_LOG_LIMITER,
                    ])
                    ->withoutMiddleware($without)
                    ->name('log');
            });

        Route::prefix(trim($this->trackerBase(), '/'))
            ->name('fulmo.')
            ->group(function () use ($without): void {
                Route::get('config', ConsentConfigController::class)
                    ->middleware([
                        EnsureEnabled::class.':'.EnsureEnabled::ANY,
                        'throttle:'.self::CONSENT_CONFIG_LIMITER,
                    ])
                    ->name('config');

                Route::get(self::TRACKER_SCRIPT_PATH, TrackerScriptController::class)
                    ->middleware(EnsureEnabled::class.':'.EnsureEnabled::TRACKER)
                    ->withoutMiddleware($without)
                    ->name('track');

                Route::get('perf.js', PerformanceScriptController::class)
                    ->middleware(EnsureEnabled::class.':'.EnsureEnabled::TRACKER)
                    ->withoutMiddleware($without)
                    ->name('perf');

                Route::post('e', TrackerController::class)
                    ->middleware([
                        EnsureEnabled::class.':'.EnsureEnabled::TRACKER,
                        RejectOversizedBody::class,
                        'throttle:'.self::TRACKER_LIMITER,
                    ])
                    ->withoutMiddleware($without)
                    ->name('event');

                foreach (Recording::cases() as $recording) {
                    Route::get($this->recordingScriptPath($recording), RecordingScriptController::class)
                        ->middleware(EnsureEnabled::class.':'.$recording->configKey())
                        ->withoutMiddleware($without)
                        ->defaults('recording', $recording->value)
                        ->name($recording->configKey().'-script');

                    Route::post($recording->routePath(), RecordingController::class)
                        ->middleware([
                            EnsureEnabled::class.':'.$recording->configKey(),
                            RejectOversizedBody::class.':'.$this->recordingMaxBodyBytes($recording),
                            'throttle:'.$recording->limiter(),
                        ])
                        ->withoutMiddleware($without)
                        ->defaults('recording', $recording->value)
                        ->name($recording->configKey());
                }
            });
    }

    /**
     * The route limiters, registered at boot so a cached route file finds
     * them. Per address (an IPv6 /64 counts as one, ConsentRateKey) and, for
     * the two POSTs, a global ceiling, so many addresses together cannot
     * flood the outbox or the queue.
     */
    public function registerRateLimiters(): void
    {
        RateLimiter::for(self::TRACKER_LIMITER, static fn (Request $request): array => [
            Limit::perMinute((int) config('fulmo-forwarder.limits.tracker_per_ip', 120))
                ->by(ConsentRateKey::for('fulmo-tracker', $request)),
            Limit::perMinute((int) config('fulmo-forwarder.limits.tracker_global', 600))
                ->by('fulmo-tracker:global'),
        ]);

        RateLimiter::for(self::CONSENT_CONFIG_LIMITER, static fn (Request $request): Limit => Limit::perMinute(self::CONSENT_CONFIG_PER_MINUTE)
            ->by(ConsentRateKey::for('consent-config', $request)));

        RateLimiter::for(self::CONSENT_LOG_LIMITER, static fn (Request $request): array => [
            Limit::perMinute((int) config('fulmo-forwarder.limits.consent_log_per_ip', 20))
                ->by(ConsentRateKey::for('consent-log', $request)),
            Limit::perMinute((int) config('fulmo-forwarder.limits.consent_log', 100))
                ->by('consent-log:global'),
        ]);

        // One limiter per recording feature, apart from the page-view one, so
        // a busy replay never costs a visitor their page views.
        foreach (Recording::cases() as $recording) {
            $name = $recording->limiter();
            $key = $recording->configKey();
            [$perIp, $global] = match ($recording) {
                Recording::Heatmap, Recording::Forms => [60, 1200],
                Recording::Replay => [240, 900],
            };

            RateLimiter::for($name, static fn (Request $request): array => [
                Limit::perMinute((int) config("fulmo-forwarder.limits.{$key}_per_ip", $perIp))
                    ->by(ConsentRateKey::for($name, $request)),
                Limit::perMinute((int) config("fulmo-forwarder.limits.{$key}_global", $global))
                    ->by($name.':global'),
            ]);
        }
    }

    /**
     * Origins the app's Content-Security-Policy must allow for one directive:
     * the exact track.js URL in script-src while the tracker is enabled with
     * an external script_url, nothing otherwise. The bundled track.js, the
     * consent bundle and every beacon use this origin, which 'self' covers.
     *
     * @return list<string>
     */
    public function cspSources(string $directive = 'script-src'): array
    {
        if ($directive !== 'script-src' || ! $this->trackerEnabled() || $this->usesBundledTracker()) {
            return [];
        }

        return [$this->scriptUrl()];
    }

    /**
     * The CSP nonce for the two script tags, from fulmo-forwarder.csp_nonce:
     * null for none, a class name (resolved from the container and invoked)
     * or any other callable, called at render time. An empty answer is null.
     */
    public function cspNonce(): ?string
    {
        $resolver = config('fulmo-forwarder.csp_nonce');

        if ($resolver === null || $resolver === '') {
            return null;
        }

        if (is_string($resolver) && class_exists($resolver)) {
            $resolver = $this->app->make($resolver);
        }

        if (! is_callable($resolver)) {
            return null;
        }

        $nonce = $this->app->call($resolver);

        return is_string($nonce) && $nonce !== '' ? $nonce : null;
    }

    /**
     * Swap the transport that delivers tracker events, consent proofs or
     * recordings, for example with an in-process one. Each resolver receives
     * the container and returns the transport; null leaves that one as it is,
     * so recordings keep the HTTP transport when only events are swapped. A
     * plain container binding of EventTransport, ConsentProofTransport or
     * RecordingTransport in the app does the same.
     *
     * @param  (Closure(Container): EventTransport)|null  $events
     * @param  (Closure(Container): ConsentProofTransport)|null  $proofs
     * @param  (Closure(Container): RecordingTransport)|null  $recordings
     */
    public function transportUsing(?Closure $events = null, ?Closure $proofs = null, ?Closure $recordings = null): void
    {
        if ($events !== null) {
            $this->app->singleton(EventTransport::class, $events);
        }

        if ($proofs !== null) {
            $this->app->singleton(ConsentProofTransport::class, $proofs);
        }

        if ($recordings !== null) {
            $this->app->singleton(RecordingTransport::class, $recordings);
        }
    }
}
