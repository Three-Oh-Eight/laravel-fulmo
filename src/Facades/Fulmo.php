<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static bool enabled() Whether the tracker is on (FULMO_TRACKER_ENABLED); gates the beacon route.
 * @method static bool consentEnabled() Whether the consent banner and its routes are on (FULMO_CONSENT_ENABLED).
 * @method static string site()
 * @method static string scriptUrl()
 * @method static bool trackerEnabled() enabled() plus a site and a script URL; renders the loader, decides cspSources().
 * @method static string trackerBase()
 * @method static string consentBase()
 * @method static void routes()
 * @method static void registerRateLimiters()
 * @method static array cspSources(string $directive = 'script-src')
 * @method static string|null cspNonce()
 * @method static void transportUsing(?\Closure $events = null, ?\Closure $proofs = null)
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
