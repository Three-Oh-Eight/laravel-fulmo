<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Consent;

use Illuminate\Http\Request;

/**
 * The visitor's country and subdivision for the consent layer, from the
 * request headers named in fulmo-forwarder.consent.trusted_geo_headers
 * (by default Cloudflare's `CF-IPCountry` and `CF-Region-Code`). The proxy
 * derives them from the address; the address itself is never kept.
 *
 * Those headers are believed only when the request really came from a
 * trusted proxy (`$request->isFromTrustedProxy()`, the application's
 * TrustProxies configuration). Anyone who reaches the origin directly can
 * send any header, and a forged country header must not take the wall down,
 * so an untrusted request is unknown geo, which is the strict wall. This
 * needs the web server to pass the real TCP peer as REMOTE_ADDR.
 *
 * The country must be on the ISO 3166-1 alpha-2 allowlist
 * (ConsentStrategy::knownCountry: `T1`, `XX` and garbage are unknown, which
 * is the strict wall); the subdivision is kept only when it is a two-letter
 * code, the shape the US state rules need. Without a region header (or with
 * `region` configured as null) a US visitor is UsOptout, as the tier table
 * says. Never an IP.
 */
final readonly class ConsentGeo
{
    public function __construct(
        public ?string $country,
        public ?string $region,
    ) {}

    public static function fromRequest(Request $request): self
    {
        if (! $request->isFromTrustedProxy()) {
            return new self(null, null);
        }

        $region = self::header($request, self::headerName('region'));

        return new self(
            ConsentStrategy::knownCountry(self::header($request, self::headerName('country'))),
            $region !== null && preg_match('/^[A-Za-z]{2}$/', $region) === 1 ? strtoupper($region) : null,
        );
    }

    /** The configured header for `country` or `region`, null when unset. */
    private static function headerName(string $key): ?string
    {
        $name = config('fulmo-forwarder.consent.trusted_geo_headers.'.$key);

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    private static function header(Request $request, ?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        $value = $request->headers->get($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
