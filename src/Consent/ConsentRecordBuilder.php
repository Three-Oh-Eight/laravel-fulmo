<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Consent;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use stdClass;

/**
 * Turns a banner POST to the consent-log endpoint into the proof record
 * Fulmo's /webhook/consent stores, with the same validation as Fulmo's edge.
 *
 * Fields are picked one by one, so nothing else the client sends and no
 * request header but the ones named here can reach Fulmo. There is no field
 * that could carry an IP: geo is the country and subdivision only
 * (ConsentGeo), and user_agent is always null: no user agent string is
 * stored, here or at Fulmo.
 *
 * A request with `Sec-GPC: 1` is stored with `mk = 0` whatever the client
 * sent; a site that does not offer `mk` stores it as 0 anyway.
 */
final class ConsentRecordBuilder
{
    /** Largest accepted body in bytes (8 KiB). */
    public const int MAX_BODY_BYTES = 8 * 1024;

    /** Recorded when the client sends no policy_version (the edge's rule). */
    public const int DEFAULT_POLICY_VERSION = 2;

    public const array CONSENT_SOURCES = ['accept_all', 'save', 'reject_all', 'gpc', 'cmp_onetrust', 'cmp_cookiebot', 'cmp_tcf'];

    /** Flags kept from consent_flags, each the integer 0 or 1. */
    public const array BINARY_FLAGS = ConsentCategories::ALL;

    private const int TC_STRING_MAX_CHARS = 2000;

    /**
     * The record, or null when the request must be silently refused (no site
     * configured, wrong site, oversized or invalid body).
     *
     * @return array{endpoint: string, s: string, tracker_id: ?string, consent_flags: array<string, int>, consent_source: string, policy_version: int, cmp_tc_string: ?string, country: ?string, region: ?string, gpc: bool, dnt: bool, user_agent: null, received_at: string}|null
     */
    public function build(Request $request, ?Carbon $receivedAt = null): ?array
    {
        $site = (string) config('fulmo-forwarder.site');

        if ($site === '' || $request->query('s') !== $site) {
            return null;
        }

        // Read at most one byte past the limit: a chunked request without
        // Content-Length passes RejectOversizedBody and must not be read whole.
        $stream = $request->getContent(true);
        $raw = is_resource($stream) ? stream_get_contents($stream, self::MAX_BODY_BYTES + 1) : false;

        if (! is_string($raw) || strlen($raw) > self::MAX_BODY_BYTES) {
            return null;
        }

        $payload = json_decode($raw, false);

        if (! $payload instanceof stdClass) {
            return null;
        }

        $body = get_object_vars($payload);
        $gpc = $request->headers->get('Sec-GPC') === '1';

        $trackerId = $this->trackerId($body);
        $flags = $this->flags($body['consent_flags'] ?? null, $gpc);
        $source = $body['consent_source'] ?? null;
        $policyVersion = $this->policyVersion($body);
        $tcString = $this->tcString($body);

        if ($trackerId === false || $flags === null || ! is_string($source) || ! in_array($source, self::CONSENT_SOURCES, true) || $policyVersion === null || $tcString === false) {
            return null;
        }

        $geo = ConsentGeo::fromRequest($request);

        return [
            'endpoint' => '/consent-log',
            's' => $site,
            'tracker_id' => $trackerId,
            'consent_flags' => $flags,
            'consent_source' => $source,
            'policy_version' => $policyVersion,
            'cmp_tc_string' => $tcString,
            'country' => $geo->country,
            'region' => $geo->region,
            'gpc' => $gpc,
            'dnt' => $request->headers->get('DNT') === '1',
            'user_agent' => null,
            'received_at' => ($receivedAt ?? Carbon::now())->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }

    /**
     * Absent or null, else `^[a-z0-9]{1,16}$`; false when invalid.
     *
     * @param  array<string, mixed>  $body
     */
    private function trackerId(array $body): string|false|null
    {
        $value = $body['tracker_id'] ?? null;

        if ($value === null) {
            return null;
        }

        return is_string($value) && preg_match('/^[a-z0-9]{1,16}$/', $value) === 1 ? $value : false;
    }

    /**
     * The known flags, or null when the value is not an object, a known flag
     * breaks its rule, or nothing known is left (no choice proven at all).
     *
     * @return array<string, int>|null
     */
    private function flags(mixed $value, bool $gpc): ?array
    {
        if (! $value instanceof stdClass) {
            return null;
        }

        $kept = [];
        $offered = ConsentCategories::offered();

        foreach (get_object_vars($value) as $key => $flag) {
            if (in_array($key, self::BINARY_FLAGS, true)) {
                if ($flag !== 0 && $flag !== 1) {
                    return null;
                }

                // A category this site does not offer was never shown, so it
                // cannot have been granted: stored as 0.
                if (! in_array($key, $offered, true)) {
                    $flag = 0;
                }
            } elseif ($key === 'v') {
                if (! is_int($flag)) {
                    return null;
                }
            } else {
                continue;
            }

            $kept[(string) $key] = $flag;
        }

        if ($kept === []) {
            return null;
        }

        if ($gpc) {
            $kept['mk'] = 0;
        }

        // Recordings need Analytics and are off under GPC.
        if (isset($kept['rec']) && ($gpc || ($kept['a'] ?? 0) !== 1)) {
            $kept['rec'] = 0;
        }

        return $kept;
    }

    /**
     * Absent gives the default; otherwise an integer of at least 1 (null is
     * refused, as in the edge).
     *
     * @param  array<string, mixed>  $body
     */
    private function policyVersion(array $body): ?int
    {
        if (! array_key_exists('policy_version', $body)) {
            return self::DEFAULT_POLICY_VERSION;
        }

        $value = $body['policy_version'];

        return is_int($value) && $value >= 1 ? $value : null;
    }

    /**
     * Absent or null, else a string of at most 2000 characters; false when
     * invalid.
     *
     * @param  array<string, mixed>  $body
     */
    private function tcString(array $body): string|false|null
    {
        $value = $body['cmp_tc_string'] ?? null;

        if ($value === null) {
            return null;
        }

        return is_string($value) && mb_strlen($value) <= self::TC_STRING_MAX_CHARS ? $value : false;
    }
}
