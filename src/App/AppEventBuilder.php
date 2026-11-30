<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\App;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use ThreeOhEight\Fulmo\Consent\ConsentFlags;
use ThreeOhEight\Fulmo\Consent\ConsentGeo;
use ThreeOhEight\Fulmo\Events\EventBuilder;

/**
 * Turns the events of one native app batch into Fulmo source events, the
 * rules of docs/app-ingest.md sections 2 to 6: the `app` object checked
 * field by field, the tier resolved once per batch from the app's consent
 * claim through ConsentFlags (never taken from the app), every event checked
 * and either forwarded, discarded by the tier rules or rejected with a
 * reason. A screen is a `page_view` (tier 0: a bare `load`); a custom event
 * and `app_open` need tier 1.
 *
 * Nothing from the host app's user (id, email, token) is read here. `ip` and
 * `ua` are added at tier 0 only, and only with
 * fulmo-forwarder.consent.cookieless_visitor_hash on (EventBuilder's rule).
 */
final class AppEventBuilder
{
    public const string FORWARD = 'forward';

    public const string DISCARD = 'discard';

    public const string REJECT = 'reject';

    /** A `sent_at` further than this from server time is ignored (offset 0). */
    public const int MAX_SKEW_MS = 7 * 86_400_000;

    public const string APP_OPEN = 'app_open';

    private const int MAX_PATH_LENGTH = 256;

    private const int MAX_TITLE_LENGTH = 128;

    private const string PATH_PATTERN = '#^/$|^(/[a-z][a-z0-9_-]{0,47}){1,8}$#D';

    private const string IDENTIFIER_SEGMENT_PATTERN = '/^[a-f0-9_-]{8,}$/D';

    private const string TID_PATTERN = '/^[0-9a-f]{16}$/D';

    /** track.js's own events, gated by web-only categories apps always send as 0. */
    private const array WEB_CATEGORY_EVENTS = ['outbound_click', 'download_click', 'scroll_depth'];

    private const array CONSENT_KEYS = ['a', 'sd', 'om', 'dl', 'utm', 'mk'];

    /** @var array<string, string> */
    private const array APP_FIELDS = [
        'name' => '/^[A-Za-z0-9._-]{1,64}$/D',
        'version' => '/^[0-9A-Za-z.+_-]{1,32}$/D',
        'build' => '/^[0-9A-Za-z._-]{1,32}$/D',
        'os' => '/^(iOS|iPadOS|Android) [0-9]{1,3}(\.[0-9]{1,3}){0,2}$/D',
    ];

    public function __construct(private readonly EventBuilder $web) {}

    /**
     * The checked `app` object, only the forwarded fields. `lang` and `tz`
     * are not forwarded in v1 and so never refuse a batch.
     *
     * @return array{platform: string, name: string, version: string, build: string, os: string, device: string}
     *
     * @throws AppBatchRejected
     */
    public function app(mixed $app): array
    {
        if (! is_array($app) || ($app !== [] && array_is_list($app))) {
            throw AppBatchRejected::invalidApp('app');
        }

        if (! in_array($app['platform'] ?? null, ['ios', 'android'], true)) {
            throw AppBatchRejected::invalidApp('platform');
        }

        foreach (self::APP_FIELDS as $field => $pattern) {
            if (! is_string($app[$field] ?? null) || preg_match($pattern, $app[$field]) !== 1) {
                throw AppBatchRejected::invalidApp($field);
            }
        }

        if (! in_array($app['device'] ?? null, ['mobile', 'tablet'], true)) {
            throw AppBatchRejected::invalidApp('device');
        }

        return [
            'platform' => $app['platform'],
            'name' => $app['name'],
            'version' => $app['version'],
            'build' => $app['build'],
            'os' => $app['os'],
            'device' => $app['device'],
        ];
    }

    /**
     * The app's consent claim as the granular fulmo_consent cookie (section
     * 6.1): every flag an integer 0 or 1 and `v` a positive integer, missing
     * flags 0 and a missing `v` 3. Absent or invalid is the explicit "no
     * choice" cookie, so an opt-out strategy default never grants tier 1.
     * `rec` is always 0.
     */
    public function consentCookie(mixed $consent): string
    {
        $none = 'v=3&a=0&sd=0&om=0&dl=0&utm=0&mk=0&rec=0';

        if (! is_array($consent) || ($consent !== [] && array_is_list($consent))) {
            return $none;
        }

        $v = $consent['v'] ?? 3;

        if (! is_int($v) || $v < 1) {
            return $none;
        }

        $pairs = ['v='.$v];

        foreach (self::CONSENT_KEYS as $key) {
            $flag = $consent[$key] ?? 0;

            if ($flag !== 0 && $flag !== 1) {
                return $none;
            }

            $pairs[] = $key.'='.$flag;
        }

        if (($rec = $consent['rec'] ?? 0) !== 0 && $rec !== 1) {
            return $none;
        }

        return implode('&', $pairs).'&rec=0';
    }

    /**
     * The tier and flags of the batch: ConsentFlags on the synthetic cookie,
     * without GPC (apps have no such signal).
     *
     * @return array{0: int, 1: array{v: int, a: int, sd: int, om: int, dl: int, utm: int, mk: int, rec: int}}
     */
    public function consent(ConsentGeo $geo, string $cookie): array
    {
        $tier = ConsentFlags::tier($geo, false, $cookie);

        return [$tier, ConsentFlags::flags($geo, false, $cookie, $tier)];
    }

    /** now - sent_at, or 0 when sent_at is more than seven days off. */
    public function offset(int $sentAt, Carbon $receivedAt): int
    {
        $offset = (int) $receivedAt->getTimestampMs() - $sentAt;

        return abs($offset) > self::MAX_SKEW_MS ? 0 : $offset;
    }

    /**
     * One app event: [FORWARD, event], [DISCARD, null] (dropped on purpose
     * by the tier rules) or [REJECT, reason] (section 7.3).
     *
     * @param  array{platform: string, name: string, version: string, build: string, os: string, device: string}  $app
     * @param  array{v: int, a: int, sd: int, om: int, dl: int, utm: int, mk: int, rec: int}  $flags
     * @return array{0: string, 1: array<string, mixed>|string|null}
     */
    public function build(
        mixed $event,
        array $app,
        int $tier,
        array $flags,
        ConsentGeo $geo,
        int $offsetMs,
        Carbon $receivedAt,
        Request $request,
    ): array {
        if (! is_array($event) || ($event !== [] && array_is_list($event))) {
            return [self::REJECT, 'not_an_object'];
        }

        $type = $event['type'] ?? null;

        if ($type !== 'page_view' && $type !== 'event') {
            return [self::REJECT, 'invalid_type'];
        }

        $ts = $event['ts'] ?? null;
        $nowMs = (int) $receivedAt->getTimestampMs();

        if (! is_int($ts)) {
            return [self::REJECT, 'ts_out_of_range'];
        }

        $ts += $offsetMs;

        if ($ts < $nowMs - EventBuilder::MAX_PAST_MS || $ts > $nowMs + EventBuilder::MAX_FUTURE_MS) {
            return [self::REJECT, 'ts_out_of_range'];
        }

        $path = $event['path'] ?? null;

        if (! $this->validPath($path)) {
            return [self::REJECT, 'invalid_path'];
        }

        $title = null;

        if (array_key_exists('title', $event)) {
            if ($type !== 'page_view' || ! $this->validTitle($event['title'])) {
                return [self::REJECT, 'invalid_title'];
            }

            $title = $event['title'];
        }

        $evt = null;

        if ($type === 'event') {
            $evt = $this->web->evt($event['evt'] ?? null);

            if ($evt === null) {
                return [self::REJECT, 'invalid_evt'];
            }

            if (in_array($evt['name'], self::WEB_CATEGORY_EVENTS, true)) {
                return [self::REJECT, 'category_denied'];
            }

            if ($evt['name'] === self::APP_OPEN) {
                $evt['props'] = is_bool($evt['props']['cold'] ?? null) ? ['cold' => $evt['props']['cold']] : [];
            }
        }

        // Tier 0 keeps screens only, as a bare `load`; custom events and app_open never leave.
        if ($tier === 0 && $type === 'event') {
            return [self::DISCARD, null];
        }

        $identified = $tier >= 1;
        $sid = null;
        $tid = null;

        if ($identified) {
            $sid = $event['sid'] ?? null;

            if (! is_string($sid) || preg_match(AppBatchReader::UUID_V4_PATTERN, $sid) !== 1) {
                return [self::REJECT, 'missing_sid'];
            }

            if (array_key_exists('tid', $event)) {
                $tid = $event['tid'];

                if (! is_string($tid) || preg_match(self::TID_PATTERN, $tid) !== 1) {
                    return [self::REJECT, 'invalid_tid'];
                }
            }
        }

        $out = [
            'endpoint' => '/e',
            's' => trim((string) config('fulmo-forwarder.site', '')),
            'tier' => $tier,
            'type' => $identified ? $type : 'load',
            'ts' => $ts,
            'path' => $path,
            'received_at' => $receivedAt->format('Y-m-d\TH:i:s.v\Z'),
            'country' => $geo->country,
            'region' => $identified ? $geo->region : null,
            'consent_flags' => $flags,
            'platform' => $app['platform'],
            'app_version' => $app['version'],
            'app_build' => $app['build'],
        ];

        if (! $identified) {
            if ((bool) config('fulmo-forwarder.consent.cookieless_visitor_hash', false)) {
                $out += $this->web->cookielessVisitor($request);
            }

            return [self::FORWARD, $out];
        }

        if ($tid !== null) {
            $out['tid'] = $tid;
        }

        $out += [
            'url' => $path,
            'ref' => '',
            'sid' => $sid,
            'browser' => $app['name'],
            'browser_version' => $app['version'],
            'os' => $app['os'],
            'device' => $app['device'],
        ];

        if ($title !== null) {
            $out['title'] = $title;
        }

        if ($evt !== null) {
            $out['evt'] = $evt;
        }

        return [self::FORWARD, $out];
    }

    /**
     * A screen template (section 4): lowercase segments starting with a
     * letter, 1 to 8 of them, at most 256 characters, no segment shaped like
     * a hex id, UUID or hash.
     *
     * @phpstan-assert-if-true string $path
     */
    private function validPath(mixed $path): bool
    {
        if (! is_string($path) || strlen($path) > self::MAX_PATH_LENGTH || preg_match(self::PATH_PATTERN, $path) !== 1) {
            return false;
        }

        foreach (explode('/', substr($path, 1)) as $segment) {
            if (preg_match(self::IDENTIFIER_SEGMENT_PATTERN, $segment) === 1) {
                return false;
            }
        }

        return true;
    }

    private function validTitle(mixed $title): bool
    {
        if (! is_string($title) || ! mb_check_encoding($title, 'UTF-8')) {
            return false;
        }

        $length = mb_strlen($title, 'UTF-8');

        return $length >= 1 && $length <= self::MAX_TITLE_LENGTH && preg_match('/\p{Cc}/u', $title) !== 1;
    }
}
