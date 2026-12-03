<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static bool enabled() Whether the tracker is on (FULMO_TRACKER_ENABLED); gates the beacon route.
 * @method static bool consentEnabled() Whether the consent banner and its routes are on (FULMO_CONSENT_ENABLED).
 * @method static string site()
 * @method static bool usesBundledTracker() Whether script_url is unset, so the loader injects the bundled GET {prefix}/track.js.
 * @method static string scriptUrl() The bare track.js URL: script_url, else {prefix}/track.js.
 * @method static string trackerScriptUrl() scriptUrl() with ?v= (the bundled file's content hash, or the version Fulmo publishes for an external script_url) when one is known.
 * @method static bool trackerEnabled() enabled() plus a site; renders the loader, decides cspSources().
 * @method static bool shouldTrack() trackerEnabled() and not excluded(); renders the loader (track.js, perf, recordings).
 * @method static void excludeUsing(?\Closure $callback) Exclude visitors from measurement; the callback gets the request and wins over exclude.resolver; null removes it.
 * @method static bool excluded(?\Illuminate\Http\Request $request = null) Whether the visitor is excluded, memoized per request; false without a resolver.
 * @method static bool performanceEnabled()
 * @method static bool recordingEnabled(\ThreeOhEight\Fulmo\Recording\Recording $recording) The tracker plus that feature's enabled switch; gates POST {prefix}/hm|fa|sr.
 * @method static int recordingMaxBodyBytes(\ThreeOhEight\Fulmo\Recording\Recording $recording) The feature's max_body_bytes, else its default.
 * @method static string|null performanceScriptUrl() GET {prefix}/perf.js with ?v= (the module's content version), null while off.
 * @method static string recordingScriptUrl(\ThreeOhEight\Fulmo\Recording\Recording $recording) GET {prefix}/heatmap.js|forms.js|replay.js with ?v= (the vendored file's content version).
 * @method static array<string, string> recordingScriptUrls() The versioned URL of every recording script that is on, keyed by feature.
 * @method static string consentScriptUrl() GET {consent_prefix}/consent.js with ?v= (the vendored bundle's content version).
 * @method static \Illuminate\Support\HtmlString scripts() Every Fulmo script tag, once per request; the same as <x-fulmo::scripts /> and @fulmoScripts.
 * @method static bool claimScripts() True the first time per request, so the scripts render once.
 * @method static string|null assetVersion(string $path) First 12 hex characters of the file's sha256, null when missing.
 * @method static string trackerBase()
 * @method static string consentBase()
 * @method static void routes()
 * @method static void registerRateLimiters()
 * @method static array cspSources(string $directive = 'script-src')
 * @method static string|null cspNonce()
 * @method static void transportUsing(?\Closure $events = null, ?\Closure $proofs = null, ?\Closure $recordings = null)
 *
 * @see \ThreeOhEight\Fulmo\Fulmo
 */
class Fulmo extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \ThreeOhEight\Fulmo\Fulmo::class;
    }
}
