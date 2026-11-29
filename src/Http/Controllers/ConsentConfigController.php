<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use ThreeOhEight\Fulmo\Consent\ConsentCategories;
use ThreeOhEight\Fulmo\Consent\ConsentCookie;
use ThreeOhEight\Fulmo\Consent\ConsentFlags;
use ThreeOhEight\Fulmo\Consent\ConsentGeo;
use ThreeOhEight\Fulmo\Consent\ConsentStrategy;
use ThreeOhEight\Fulmo\Consent\CookieLaw;

/**
 * `GET {consent_prefix}/config` and `GET {prefix}/config`: the configuration
 * the Fulmo consent bundle and track.js boot from, field for field the shape
 * fulmo-edge `src/config.rs` `ConfigResponse` serialises, with the same
 * strategy rules (ConsentStrategy). `collect` holds the gates track.js reads,
 * derived from the visitor's resolved consent; the tracker endpoint still
 * enforces tier and categories server-side whatever the script sends.
 *
 * Geo comes from the trusted proxy headers (ConsentGeo); unknown geo is the
 * strict wall. Every strategy field (`strategy`, the banner fields,
 * `requireConsent`, `collect`) follows the effective strategy, so the
 * consent.minimum_strategy floor included; `region`, `country`, `state` and
 * `lawLabel` stay the visitor's own. The banner copy is fulmo::consent_banner in banner.locale,
 * else the application locale, else English. The body depends on the
 * visitor's geo, GPC signal, cookie and locale, so no cache may keep it:
 * `private, no-store` (so even a CDN "cache everything" rule cannot hand one
 * visitor's geo answer to another) and an explicit no-store for CDNs.
 */
final class ConsentConfigController
{
    public const string FALLBACK_LOCALE = 'en';

    public function __invoke(Request $request): JsonResponse
    {
        $site = trim((string) config('fulmo-forwarder.site', ''));
        $geo = ConsentGeo::fromRequest($request);
        $gpc = $request->headers->get('Sec-GPC') === '1';
        $cookie = $request->cookies->get(ConsentCookie::NAME);
        $cookie = is_string($cookie) ? $cookie : null;
        $strategy = ConsentStrategy::resolve($geo->country, $geo->region);
        $region = ConsentStrategy::region($geo->country);
        $locale = $this->locale();
        $lawLabel = CookieLaw::label($geo->country, $locale);

        return response()
            ->json([
                'site' => $site,
                'endpoint' => '/e',
                'ttlSec' => 600,
                'version' => '2025-08-20',
                // track.js only stores it with its cached config, never reads it back.
                'cacheKey' => $site !== '' ? $site : 'global',
                'sessionTtlSec' => 1800,
                'fields' => ['url' => 'path', 'ref' => 'path', 'pathMax' => 1024],
                'collect' => $this->collect($geo, $gpc, $cookie),
                'region' => $region,
                'country' => $geo->country,
                ...($lawLabel !== null ? ['lawLabel' => $lawLabel] : []),
                'state' => $geo->region,
                'requireConsent' => $strategy->requiresConsent(),
                'strategy' => $strategy->wireName(),
                ...$strategy->bannerConfig(),
                'gpcDetected' => $gpc,
                'accentColor' => $this->accent(),
                'categories' => ConsentCategories::offered(),
                'translations' => [
                    'locale' => $locale,
                    'strings' => $this->strings($locale),
                ],
            ])
            ->header('Cache-Control', 'private, no-store')
            ->header('CDN-Cache-Control', 'no-store')
            ->header('Cloudflare-CDN-Cache-Control', 'no-store')
            ->header('Vary', 'Accept, Accept-Language, Sec-GPC, Cookie');
    }

    /**
     * The gates track.js reads, from the visitor's resolved flags (the
     * cookie's choices, else the strategy defaults; ConsentFlags), the way
     * Fulmo's own ConfigController derives them. `events` covers outbound and
     * download clicks; the tracker endpoint drops each kind whose category is
     * off. `scrollDepth` only with `sd`, `utm` only with the UTM category,
     * `perf` only with performance.enabled on and Analytics granted.
     * `heatmap`, `forms` and `replay` only with their `*.enabled` switch on
     * (default off) and recordings granted (ConsentFlags::recordingsGranted).
     *
     * @return array{pageView: bool, events: bool, exit: bool, scrollDepth: bool, utm: bool, hashAsPage: bool, perf: bool, heatmap: bool, forms: bool, replay: bool}
     */
    private function collect(ConsentGeo $geo, bool $gpc, ?string $cookie): array
    {
        $flags = ConsentFlags::flags($geo, $gpc, $cookie);
        $recordings = ConsentFlags::recordingsGranted($geo, $gpc, $cookie);

        return [
            'pageView' => true,
            'events' => $flags['om'] === 1 || $flags['dl'] === 1,
            'exit' => true,
            'scrollDepth' => $flags['sd'] === 1,
            'utm' => $flags['utm'] === 1,
            'hashAsPage' => false,
            'perf' => (bool) config('fulmo-forwarder.performance.enabled', false) && $flags['a'] === 1,
            'heatmap' => $recordings && (bool) config('fulmo-forwarder.heatmap.enabled', false),
            'forms' => $recordings && (bool) config('fulmo-forwarder.forms.enabled', false),
            'replay' => $recordings && (bool) config('fulmo-forwarder.replay.enabled', false),
        ];
    }

    /** banner.locale, else the application locale, as long as banner copy exists for it. */
    private function locale(): string
    {
        $configured = config('fulmo-forwarder.banner.locale');
        $locale = is_string($configured) && $configured !== '' ? $configured : app()->getLocale();

        return Lang::hasForLocale('fulmo::consent_banner', $locale) ? $locale : self::FALLBACK_LOCALE;
    }

    /** banner.accent when it is a #rrggbb colour, else empty (the bundle's own accent). */
    private function accent(): string
    {
        $accent = config('fulmo-forwarder.banner.accent');

        return is_string($accent) && preg_match('/^#[0-9a-fA-F]{6}$/', $accent) === 1 ? $accent : '';
    }

    /**
     * The banner copy, with the links from banner.*_url; an unset URL is
     * empty, which hides the link.
     *
     * @return array<string, mixed>
     */
    private function strings(string $locale): array
    {
        $strings = trans('fulmo::consent_banner', [], $locale);

        return [
            ...(is_array($strings) ? $strings : []),
            'privacy_url' => $this->url('privacy_url'),
            'imprint_url' => $this->url('imprint_url'),
            'forget_url' => $this->url('forget_url'),
        ];
    }

    private function url(string $key): string
    {
        $url = config('fulmo-forwarder.banner.'.$key);

        return is_string($url) ? trim($url) : '';
    }
}
