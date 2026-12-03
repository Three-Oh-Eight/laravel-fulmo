<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Events;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use ThreeOhEight\Fulmo\Consent\ConsentCookie;
use ThreeOhEight\Fulmo\Consent\ConsentFlags;
use ThreeOhEight\Fulmo\Consent\ConsentGeo;

/**
 * Turns one track.js beacon posted to the tracker endpoint into the analytics
 * event Fulmo's /webhook/analytics stores, with the rules of Fulmo's edge:
 * every field is picked, coerced and truncated one by one according to the
 * visitor's consent tier, so nothing else the script sends can reach Fulmo.
 *
 * The tier and flags are resolved here exactly as the consent config resolves
 * them (ConsentFlags: the stored choice, else the strategy default, GPC
 * capping a US visitor at 1, capped by the categories this site offers and
 * consent.max_tier), never taken from the body. Tier 0 drops an `exit` and
 * collapses every other type but 404 to a bare `load` with the country but
 * no subdivision; URL,
 * referrer, client and session data, the region, the tracker id and the `q`
 * search term need tier 1; query strings with UTM keys need tier 2. The `utm`
 * object carries campaign source, medium and name at every tier, term and
 * content only at tier 2 with `utm` granted (utm()). The `url` never carries its fragment, nor `utm_*` query keys
 * unless `utm` is granted. The `path` never carries a query or fragment, and
 * the `ref`, an exit's `exit_url` and every event prop holding a URL (the
 * `href` of an outbound or download click) are reduced to
 * `scheme://host[:port]path` (referrer(), propUrl()). An outbound click and an exit's `exit_url` need
 * `om`, a download click `dl`, a scroll depth event `sd`. A `perf` beacon needs tier 1 and
 * fulmo-forwarder.performance.enabled, else it is dropped (see performance()).
 *
 * Fulmo derives its own tier from `consent_flags` (`{v, a, sd, om, dl, utm,
 * mk}` as 0/1), so those flags are clamped to the tier applied here. `gpc` is
 * sent as `true` only when the request carried `Sec-GPC: 1`.
 *
 * By default no event carries the visitor's address or user agent, so a tier
 * 0 event holds nothing that identifies the visitor. Only with
 * fulmo-forwarder.consent.cookieless_visitor_hash on does a tier 0 event carry
 * `ip` (the visitor's address, only when it is a valid IP) and `ua` (the
 * User-Agent header, cut at 512), in transit only: Fulmo truncates and hashes
 * them into a daily cookieless visitor id and discards both. That is personal
 * data sent without consent. At tier 1 and up neither is ever sent, and
 * neither is ever logged.
 *
 * Never forwarded: a cookie, the address or user agent string (above tier 0
 * at all, at tier 0 unless the setting above is on),
 * geo beyond country and subdivision (ConsentGeo), and the device extras
 * track.js adds (scr, lang, tz, tz_offset_min, state, policy_version, and its
 * own `gpc`, which the header replaces). `s` is always fulmo-forwarder.site,
 * whatever the beacon's query says.
 */
final class EventBuilder
{
    public const array TYPES = ['load', 'page_view', 'event', 'exit', '404', 'perf'];

    /** Types that need a session id once the visitor is at tier 1 or up. */
    private const array SESSION_BOUND_TYPES = ['page_view', 'event', 'exit'];

    /**
     * Query keys kept at every tier, the one added from tier 1 (a search
     * term can say something about the visitor, so it needs analytics
     * consent) and the ones added at tier 2.
     */
    private const array BASE_QUERY_KEYS = ['page'];

    private const array IDENTIFIED_QUERY_KEYS = ['q'];

    private const array UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    /** Campaign keys sent as the `utm` object at every tier, and the ones that need tier 2 with `utm` granted. */
    private const array CAMPAIGN_KEYS = ['utm_source', 'utm_medium', 'utm_campaign'];

    private const array MARKETING_CAMPAIGN_KEYS = ['utm_term', 'utm_content'];

    /** Every character a `utm` value may keep (a regex character class body), and its length cap. */
    private const string CAMPAIGN_VALUE_CHARACTERS = 'A-Za-z0-9 ._\-+\/:';

    private const int CAMPAIGN_VALUE_MAX = 100;

    /** The prefix of every campaign key (UTM_KEYS and the rest) dropped from `url` without `utm`. */
    private const string CAMPAIGN_KEY_PREFIX = 'utm_';

    /** track.js's exit triggers; any other `exit_reason` is sent as ''. */
    private const array EXIT_REASONS = ['pagehide', 'visibilityhidden', 'beforeunload', 'unload'];

    /** A client clock may be an hour behind or five minutes ahead (also the app ingest window, AppEventBuilder). */
    public const int MAX_PAST_MS = 3_600_000;

    public const int MAX_FUTURE_MS = 300_000;

    private const int MAX_EVENT_PROPS = 20;

    private const int MAX_PROP_LENGTH = 1000;

    /** Event prop keys that always hold a URL (track.js's outbound and download clicks), compared lowercased. */
    private const array URL_PROP_KEYS = ['href', 'url'];

    /** Schemes that make a prop value URL-like on a bare `scheme:` prefix (no `//` needed), see urlProp(). */
    private const array URL_SCHEMES = ['http', 'https', 'ftp', 'mailto', 'tel', 'javascript', 'data'];

    public const int MAX_USER_AGENT_LENGTH = 512;

    /** track.js's own event names and the category each needs. */
    private const string OUTBOUND_EVENT = 'outbound_click';

    private const string DOWNLOAD_EVENT = 'download_click';

    private const string SCROLL_EVENT = 'scroll_depth';

    /**
     * The event, or null when the beacon must be silently dropped (not JSON,
     * an unknown type, a timestamp out of range, a missing session id, an
     * event whose category is off).
     *
     * @return array<string, mixed>|null
     */
    public function build(Request $request, ?Carbon $receivedAt = null): ?array
    {
        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload) || array_is_list($payload)) {
            return null;
        }

        $receivedAt = ($receivedAt ?? Carbon::now())->utc();
        $type = $payload['type'] ?? null;
        $ts = $payload['ts'] ?? null;
        $nowMs = (int) $receivedAt->getTimestampMs();

        if (! in_array($type, self::TYPES, true) || ! is_int($ts) || $ts < $nowMs - self::MAX_PAST_MS || $ts > $nowMs + self::MAX_FUTURE_MS) {
            return null;
        }

        $gpc = $request->headers->get('Sec-GPC') === '1';
        $cookie = $request->cookies->get(ConsentCookie::NAME);
        $cookie = is_string($cookie) ? $cookie : null;
        $geo = ConsentGeo::fromRequest($request);
        $tier = ConsentFlags::tier($geo, $gpc, $cookie);
        $flags = ConsentFlags::flags($geo, $gpc, $cookie, $tier);

        // Checked before the tier 0 collapse: a perf beacon never becomes a `load`.
        if ($type === 'perf') {
            return $this->performance($payload, $tier, $flags, $geo, $gpc, $ts, $receivedAt);
        }

        // A tier 0 exit is dropped: collapsed to a `load` it would count a second page view.
        if ($tier === 0 && $type === 'exit') {
            return null;
        }

        if ($tier === 0 && $type !== '404') {
            $type = 'load';
        }

        $identified = $tier >= 1;
        $sid = $this->token($payload['sid'] ?? null, '/^[A-Za-z0-9_-]{1,128}$/');

        if ($identified && in_array($type, self::SESSION_BOUND_TYPES, true) && $sid === null) {
            return null;
        }

        if ($type === 'event' && ! $this->eventAllowed($payload['evt'] ?? null, $flags)) {
            return null;
        }

        $path = $this->path($payload['path'] ?? null);

        $event = [
            'endpoint' => '/e',
            's' => trim((string) config('fulmo-forwarder.site', '')),
            'tier' => $tier,
            'type' => $type,
            'ts' => $ts,
            'path' => $path,
            'received_at' => $receivedAt->format('Y-m-d\TH:i:s.v\Z'),
            'country' => $geo->country,
            // A tier 0 beacon carries the country, never the subdivision.
            'region' => $identified ? $geo->region : null,
            'consent_flags' => $flags,
        ];

        if ($gpc) {
            $event['gpc'] = true;
        }

        if ($tier === 0 && (bool) config('fulmo-forwarder.consent.cookieless_visitor_hash', false)) {
            $event += $this->cookielessVisitor($request);
        }

        // The tracker id links events to one browser, so it needs analytics consent.
        if ($identified && ($tid = $this->token($payload['tid'] ?? null, '/^[a-z0-9]{1,16}$/')) !== null) {
            $event['tid'] = $tid;
        }

        if (($payload['is_bot'] ?? null) === true) {
            $event['is_bot'] = true;
        }

        if ($identified) {
            // A 404 beacon names its referrer origin under its own key.
            $ref = $type === '404' ? ($payload['referrer_origin'] ?? null) : ($payload['ref'] ?? null);

            $event += array_filter([
                'url' => $this->url($payload['url'] ?? null, $flags['utm'] === 1) ?? $path,
                'ref' => $this->referrer($ref) ?? '',
                'sid' => $sid,
                'browser' => $this->string($payload['browser'] ?? null, 64),
                'browser_version' => $this->string($payload['browser_version'] ?? null, 32),
                'os' => $this->string($payload['os'] ?? null, 64),
                'device' => $this->string($payload['device'] ?? null, 32),
                'evt' => $type === 'event' ? $this->evt($payload['evt'] ?? null) : null,
            ], fn (mixed $value): bool => $value !== null);
        }

        if ($type === 'exit') {
            // Only track.js's own triggers, so the reason can never carry a URL.
            $reason = $payload['exit_reason'] ?? null;
            $event['exit_reason'] = in_array($reason, self::EXIT_REASONS, true) ? $reason : '';

            // The page the visitor left for is outbound data: it needs `om`. Reduced like a
            // referrer, so its query and fragment never leave; an unusable URL is left out.
            if ($flags['om'] === 1 && ($exitUrl = $this->referrer($payload['exit_url'] ?? null)) !== null) {
                $event['exit_url'] = $exitUrl;
            }
        }

        $qs = $this->qs($payload['qs'] ?? null, $tier, $flags['utm'] === 1);

        if ($qs !== []) {
            $event['qs'] = $qs;
        }

        $utm = $this->utm($payload['qs'] ?? null, $tier >= 2 && $flags['utm'] === 1);

        if ($utm !== []) {
            $event['utm'] = $utm;
        }

        return $event;
    }

    /**
     * A `perf` beacon: only with fulmo-forwarder.performance.enabled on and at
     * tier 1 or up, else null (dropped, never turned into a `load`). The
     * envelope carries no session or tracker id, no address and no user
     * agent at any tier and whatever cookieless_visitor_hash says; the
     * performance fields are PerformanceFields' whitelist, and an event
     * without any metric is dropped.
     *
     * @param  array<array-key, mixed>  $payload
     * @param  array{v: int, a: int, sd: int, om: int, dl: int, utm: int, mk: int}  $flags
     * @return array<string, mixed>|null
     */
    private function performance(array $payload, int $tier, array $flags, ConsentGeo $geo, bool $gpc, int $ts, Carbon $receivedAt): ?array
    {
        if (! (bool) config('fulmo-forwarder.performance.enabled', false) || $tier < 1) {
            return null;
        }

        $fields = PerformanceFields::validate($payload);

        if ($fields === null) {
            return null;
        }

        $event = [
            'endpoint' => '/e',
            's' => trim((string) config('fulmo-forwarder.site', '')),
            'tier' => $tier,
            'type' => 'perf',
            'ts' => $ts,
            'path' => $this->path($payload['path'] ?? null),
            'received_at' => $receivedAt->format('Y-m-d\TH:i:s.v\Z'),
            'country' => $geo->country,
            'region' => $geo->region,
            'consent_flags' => $flags,
        ];

        if ($gpc) {
            $event['gpc'] = true;
        }

        return $event + $fields;
    }

    /**
     * Whether an `event` beacon's category was granted: track.js's outbound
     * clicks need `om`, its download clicks `dl`, and its scroll depth events
     * `sd`. Other event names pass.
     *
     * @param  array{v: int, a: int, sd: int, om: int, dl: int, utm: int, mk: int}  $flags
     */
    private function eventAllowed(mixed $evt, array $flags): bool
    {
        $name = is_array($evt) && is_string($evt['name'] ?? null) ? $evt['name'] : null;

        return match ($name) {
            self::OUTBOUND_EVENT => $flags['om'] === 1,
            self::DOWNLOAD_EVENT => $flags['dl'] === 1,
            self::SCROLL_EVENT => $flags['sd'] === 1,
            default => true,
        };
    }

    /**
     * The visitor's address and user agent for a tier 0 event, added only
     * when fulmo-forwarder.consent.cookieless_visitor_hash is on, which Fulmo
     * turns into a daily cookieless visitor hash and then discards. The
     * address is $request->ip() (the visitor behind a trusted proxy, see
     * TrustProxies), sent only when it is a valid IPv4 or IPv6 address; the
     * user agent is cut at 512 characters. A missing or invalid value is left
     * out.
     *
     * @return array{ip?: string, ua?: string}
     */
    public function cookielessVisitor(Request $request): array
    {
        $ip = (string) $request->ip();

        return array_filter([
            'ip' => filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null,
            'ua' => $this->string($request->userAgent(), self::MAX_USER_AGENT_LENGTH),
        ], fn (?string $value): bool => $value !== null && $value !== '');
    }

    /** A string, scrubbed to UTF-8 and cut to $max characters; null otherwise. */
    private function string(mixed $value, int $max): ?string
    {
        return is_string($value) ? mb_substr(mb_scrub($value, 'UTF-8'), 0, $max) : null;
    }

    /**
     * The beacon's `path` cut at its first `?` or `#` (no query, no
     * fragment), scrubbed to UTF-8 and cut to 1024 characters; `/` when the
     * beacon has no string path or nothing is left after the cut (as Fulmo
     * maps an empty path to `/`).
     */
    private function path(mixed $value): string
    {
        if (! is_string($value)) {
            return '/';
        }

        $value = mb_scrub($value, 'UTF-8');
        $path = mb_substr(substr($value, 0, strcspn($value, '?#')), 0, 1024);

        return $path === '' ? '/' : $path;
    }

    /**
     * A beacon's referrer reduced to `scheme://host[:port]path`, cut at 2048
     * bytes, or null. The rules are Fulmo's (WebhookController::sourceReferrer()),
     * pinned in Fulmo's `tests/fixtures/referrer_normalisation.json`:
     *  1. a string, trimmed of ASCII space, tab, CR and LF; empty is null;
     *  2. any backslash, ASCII whitespace or control character, or non-ASCII
     *     byte left anywhere is null (browsers read `\` as `/`, so a
     *     backslash could plant a fake host);
     *  3. the scheme is `http` or `https` plus `://`, case-insensitive;
     *  4. the authority runs to the first `/`, `?` or `#`; userinfo up to the
     *     last `@` is dropped;
     *  5. the host is a bracketed IPv6 literal or 1 to 253 of `a-z0-9._-`
     *     with no empty label but one optional trailing dot, lowercased;
     *  6. an optional port of 1 to 5 digits valued 1 to 65535, written back
     *     without leading zeros; an empty port is null;
     *  7. the path is kept as sent, query and fragment are dropped.
     */
    private function referrer(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value, " \t\r\n");

        if ($value === '' || str_contains($value, '\\') || preg_match('/[^\x21-\x7E]/', $value) === 1) {
            return null;
        }

        if (preg_match('#^(https?)://#i', $value, $schemeMatch) !== 1) {
            return null;
        }

        $scheme = strtolower($schemeMatch[1]);
        $rest = substr($value, strlen($schemeMatch[0]));

        $authorityLength = strcspn($rest, '/?#');
        $authority = substr($rest, 0, $authorityLength);
        $tail = substr($rest, $authorityLength);
        $path = substr($tail, 0, strcspn($tail, '?#'));

        $userinfoEnd = strrpos($authority, '@');
        $hostPort = $userinfoEnd === false ? $authority : substr($authority, $userinfoEnd + 1);

        if (preg_match('/^(?<host>\[[0-9a-f:.]+\]|[a-z0-9._-]+)(?::(?<port>[0-9]{1,5}))?$/iD', $hostPort, $hostMatch) !== 1) {
            return null;
        }

        $host = strtolower($hostMatch['host']);

        if (! str_starts_with($host, '[')
            && (strlen($host) > 253 || preg_match('/^[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\.?$/D', $host) !== 1)) {
            return null;
        }

        $portSuffix = '';

        if (($hostMatch['port'] ?? '') !== '') {
            $port = (int) $hostMatch['port'];

            if ($port < 1 || $port > 65535) {
                return null;
            }

            $portSuffix = ":{$port}";
        }

        return substr("{$scheme}://{$host}{$portSuffix}{$path}", 0, 2048);
    }

    private function token(mixed $value, string $pattern): ?string
    {
        return is_string($value) && preg_match($pattern, $value) === 1 ? $value : null;
    }

    /**
     * track.js's own event shape: a name of word characters, dots and dashes
     * and up to twenty scalar props. A prop that holds a URL (urlProp()) is
     * reduced by propUrl() and left out when that gives nothing. Shared with
     * the app ingest (AppEventBuilder), so both apply the same caps.
     *
     * @return array{name: string, props: array<string, string|int|float|bool>}|null
     */
    public function evt(mixed $value): ?array
    {
        if (! is_array($value) || ! is_string($value['name'] ?? null) || preg_match('/^[A-Za-z0-9_.-]{1,255}$/', $value['name']) !== 1) {
            return null;
        }

        $props = [];

        foreach (is_array($value['props'] ?? null) ? $value['props'] : [] as $key => $prop) {
            if (count($props) >= self::MAX_EVENT_PROPS) {
                break;
            }

            if (! is_string($key) || preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $key) !== 1) {
                continue;
            }

            if (is_string($prop) && $this->urlProp($key, $prop)) {
                $reduced = $this->propUrl($prop);

                if ($reduced !== null) {
                    $props[$key] = substr($reduced, 0, self::MAX_PROP_LENGTH);
                }
            } elseif (is_string($prop)) {
                $props[$key] = mb_substr(mb_scrub($prop, 'UTF-8'), 0, self::MAX_PROP_LENGTH);
            } elseif (is_int($prop) || is_bool($prop) || (is_float($prop) && is_finite($prop))) {
                $props[$key] = $prop;
            }
        }

        return ['name' => $value['name'], 'props' => $props];
    }

    /**
     * Whether an event prop holds a URL. The rule, mirrored by Fulmo's server:
     *  1. the key is `href` or `url` (case-insensitive), the props track.js
     *     puts on its outbound and download clicks; or
     *  2. after leading ASCII whitespace and control characters, the value
     *     starts with `//`, with any `scheme://` (scheme `[a-z][a-z0-9+.-]*`),
     *     or with one of the URL_SCHEMES followed by `:`, all case-insensitive
     *     (so `https:host/x?q`, `mailto:a@b?subject=x` and `tel:+31...` count).
     * Any other colon is plain text: `label: x`, `10:30` and `note:abc` are not
     * URL-like and are kept as sent. A URL-like value is reduced by propUrl():
     * http(s) by the referrer rule, everything else dropped.
     */
    private function urlProp(string $key, string $value): bool
    {
        return in_array(strtolower($key), self::URL_PROP_KEYS, true)
            || preg_match('#^[\x00-\x20]*(?://|[a-z][a-z0-9+.-]*://|(?:'.implode('|', self::URL_SCHEMES).'):)#i', $value) === 1;
    }

    /**
     * A URL prop reduced like a referrer (referrer()): `scheme://host[:port]path`,
     * no userinfo, query or fragment. A same-site path (one `/`, not `//`) is
     * cut at its first `?` or `#`. Anything else (another scheme, a relative
     * or protocol-relative URL, a malformed one) is null, so the prop is left
     * out rather than forwarded raw.
     */
    private function propUrl(string $value): ?string
    {
        $reduced = $this->referrer($value);

        if ($reduced !== null) {
            return $reduced;
        }

        $value = trim($value, " \t\r\n");

        if (! str_starts_with($value, '/') || str_starts_with($value, '//')
            || str_contains($value, '\\') || preg_match('/[^\x21-\x7E]/', $value) === 1) {
            return null;
        }

        return substr($value, 0, strcspn($value, '?#'));
    }

    /**
     * The tier 1+ `url` (track.js sends pathname, query and hash): the
     * fragment always dropped, and unless the `utm` category is granted every
     * query key whose PHP-normalised name (campaignKey()) starts with `utm_`.
     * The query is rewritten only when a key was dropped, so a url without
     * campaign keys is the same, byte for byte, whatever the consent; a bare
     * trailing `?` is kept in both cases. Cut to 2048. Null when the beacon
     * has no string url.
     */
    private function url(mixed $value, bool $utmGranted): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $url = explode('#', mb_scrub($value, 'UTF-8'), 2)[0];

        if (! $utmGranted && str_contains($url, '?')) {
            [$base, $query] = explode('?', $url, 2);
            $pairs = explode('&', $query);
            $kept = array_filter($pairs, fn (string $pair): bool => ! $this->campaignKey($pair));

            if (count($kept) !== count($pairs)) {
                $kept = array_filter($kept, fn (string $pair): bool => $pair !== '');
                $url = $kept === [] ? $base : $base.'?'.implode('&', $kept);
            }
        }

        return mb_substr($url, 0, 2048);
    }

    /**
     * Whether a `key=value` pair names a campaign key once PHP normalises the
     * name as parse_str() does: decoded, lowercased, `.` and space as `_`,
     * leading spaces, `+` and `_` stripped. So `+utm_source`, `%20utm_source`,
     * `utm.source` and `utm%5Fsource` are all campaign keys.
     */
    private function campaignKey(string $pair): bool
    {
        $name = ltrim(strtr(strtolower(urldecode(explode('=', $pair, 2)[0])), '. ', '__'), '_ +');

        return str_starts_with($name, self::CAMPAIGN_KEY_PREFIX);
    }

    /**
     * The allow-listed query keys, `q` from tier 1, UTM only at tier 2 with
     * the `utm` category granted, each cut to 256.
     *
     * @return array<string, string>
     */
    private function qs(mixed $value, int $tier, bool $utmGranted): array
    {
        if (! is_array($value)) {
            return [];
        }

        $allowed = [
            ...self::BASE_QUERY_KEYS,
            ...($tier >= 1 ? self::IDENTIFIED_QUERY_KEYS : []),
            ...($tier >= 2 && $utmGranted ? self::UTM_KEYS : []),
        ];
        $kept = [];

        foreach ($allowed as $key) {
            if (is_string($value[$key] ?? null)) {
                $kept[$key] = mb_substr(mb_scrub($value[$key], 'UTF-8'), 0, 256);
            }
        }

        return $kept;
    }

    /**
     * The UTM parameters as Fulmo's `utm` object, from the beacon's `qs`:
     * `source`, `medium` and `campaign` at every tier (they describe the link,
     * not the visitor), `term` and `content` only at tier 2 with the `utm`
     * category granted. Each value keeps only CAMPAIGN_VALUE_CHARACTERS, is
     * trimmed and cut to CAMPAIGN_VALUE_MAX; an empty value is left out
     * (Fulmo's App\Ingest\CampaignFields applies the same rules).
     *
     * @return array<string, string>
     */
    private function utm(mixed $qs, bool $marketing): array
    {
        if (! is_array($qs)) {
            return [];
        }

        $utm = [];

        foreach ([...self::CAMPAIGN_KEYS, ...($marketing ? self::MARKETING_CAMPAIGN_KEYS : [])] as $key) {
            $value = $qs[$key] ?? null;

            if (! is_string($value)) {
                continue;
            }

            $value = (string) preg_replace('/[^'.self::CAMPAIGN_VALUE_CHARACTERS.']/', '', $value);
            $value = trim(substr(trim($value, ' '), 0, self::CAMPAIGN_VALUE_MAX), ' ');

            if ($value !== '') {
                $utm[substr($key, 4)] = $value;
            }
        }

        return $utm;
    }
}
