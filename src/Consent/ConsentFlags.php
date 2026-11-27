<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Consent;

/**
 * The visitor's resolved consent, the one source for both the tracker config
 * (the `collect` gates of the consent config endpoint) and the beacons
 * (the event builder): the tier and the per-category flags, from the trusted
 * proxy geo, Sec-GPC and the fulmo_consent cookie.
 */
final class ConsentFlags
{
    /**
     * The tier (0 to 2): ConsentStrategy::tier (the stored choice, else the
     * strategy default, GPC capping a US visitor at 1), then capped by what
     * this site offers: without `a` it is 0, without `utm` at most 1. Last,
     * fulmo-forwarder.consent.max_tier caps it.
     */
    public static function tier(ConsentGeo $geo, bool $gpc, ?string $cookie): int
    {
        $tier = ConsentStrategy::tier($geo->country, $geo->region, $gpc, $cookie);

        if (! ConsentCategories::isOffered('a')) {
            return 0;
        }

        $tier = ConsentCategories::isOffered('utm') ? $tier : min($tier, 1);

        return min($tier, self::maxTier());
    }

    /** The configured tier cap, clamped to 0 to 2 (2 when unset). */
    public static function maxTier(): int
    {
        $max = config('fulmo-forwarder.consent.max_tier', 2);

        return max(0, min(2, is_numeric($max) ? (int) $max : 2));
    }

    /**
     * The choices per category, which Fulmo turns into the stored tier: the
     * cookie's when it is readable, else the defaults of the visitor's
     * strategy (optin_strict and optin off, optout and none on). Then, as
     * consent.js's constrain(): a category this site does not offer is 0,
     * and GPC sets `mk` to 0 everywhere. `v` is the cookie's policy version,
     * else 3. Last, `a` and `utm` are clamped to the tier, so the tier Fulmo
     * derives from the flags is exactly the one applied here. The clamp only
     * ever lowers a flag.
     *
     * @return array{v: int, a: int, sd: int, om: int, dl: int, utm: int, mk: int}
     */
    public static function flags(ConsentGeo $geo, bool $gpc, ?string $cookie, ?int $tier = null): array
    {
        $tier ??= self::tier($geo, $gpc, $cookie);
        $banner = ConsentStrategy::resolve($geo->country, $geo->region)->bannerConfig();
        $stored = ConsentCookie::flags($cookie);
        $defaultOn = in_array($banner['bannerType'], ['optout', 'none'], true);
        $offered = ConsentCategories::offered();

        $flags = ['v' => $stored['v'] ?? 3];

        foreach (ConsentCategories::ALL as $key) {
            $on = $stored[$key] ?? $defaultOn;

            if (! in_array($key, $offered, true) || ($key === 'mk' && $gpc)) {
                $on = false;
            }

            $flags[$key] = $on ? 1 : 0;
        }

        if ($tier < 1) {
            $flags['a'] = 0;
        }

        if ($tier < 2) {
            $flags['utm'] = 0;
        }

        /** @var array{v: int, a: int, sd: int, om: int, dl: int, utm: int, mk: int} $flags */
        return $flags;
    }
}
