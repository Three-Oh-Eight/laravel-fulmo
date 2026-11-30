<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Events;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use ThreeOhEight\Fulmo\Consent\ConsentCookie;
use ThreeOhEight\Fulmo\Consent\ConsentFlags;
use ThreeOhEight\Fulmo\Consent\ConsentGeo;
use ThreeOhEight\Fulmo\Recording\Recording;

/**
 * Turns one heatmap, forms or replay beacon into the envelope Fulmo's
 * /webhook/heatmap|forms|sessions takes from a consent source.
 *
 * The browser input is validated and whitelisted first: heatmap and forms
 * carry `events` (a list of 1 to 100 objects); a replay chunk carries
 * `session_id` (`sr_{a-z0-9}_{a-z0-9}`), `chunk_index` (0 to 99999),
 * `is_start`, `is_end`, `events` (1 to 100 objects or non-empty strings,
 * the latter rrweb events packed by @rrweb/packer; an empty list only when
 * `is_end` is true, since the end chunk often has nothing left to send but
 * still tells Fulmo the session is over) and `meta` (`viewport`
 * {w, h}, `path`, `user_agent_hash`, `tid`, each dropped when malformed).
 * Anything else in the body is dropped. The inner events are passed as they
 * are: Fulmo checks them. A body flagged `is_bot: true` (the same flag
 * EventBuilder honours on a page view) yields no envelope at all: Fulmo drops
 * a bot's recording, so it is never forwarded and `is_bot` never appears in
 * an envelope. Fulmo's trackers already refuse to record in a bot browser.
 *
 * The server fields are written after that, so the browser can override none
 * of them: `endpoint`, `s` (fulmo-forwarder.site), `country`, `region`, `gpc`
 * (only when the request carried `Sec-GPC: 1`), `consent_flags` (v, a, sd,
 * om, dl, utm, mk, rec) and `received_at`. Never in the envelope: `tier`
 * (Fulmo derives it from the flags), `site`, the address or user agent.
 *
 * Whether the visitor granted recordings is not decided here: the controller
 * checks ConsentFlags::recordingsGranted() before it builds anything.
 */
final class RecordingEnvelopeBuilder
{
    public const int MAX_EVENTS = 100;

    public const int MAX_CHUNK_INDEX = 99_999;

    /**
     * rrweb's full snapshot nests one level per DOM node and child list, but
     * the envelope adds levels and json_encode() and Fulmo's decode stop at
     * 512: a deeper beacon could never be delivered, so it is malformed here.
     */
    private const int JSON_DEPTH = 500;

    private const string SESSION_ID_PATTERN = '/^sr_[a-z0-9]{1,16}_[a-z0-9]{1,16}$/D';

    private const int MAX_VIEWPORT = 100_000;

    /**
     * The envelope, or null when the beacon is malformed and must be dropped.
     * $body is the request body as the controller already read and bounded it.
     *
     * @return array<string, mixed>|null
     */
    public function build(Recording $recording, Request $request, string $body, ?Carbon $receivedAt = null): ?array
    {
        $payload = json_decode($body, true, self::JSON_DEPTH);

        if (! is_array($payload) || array_is_list($payload)) {
            return null;
        }

        // The page-view beacon's bot flag (EventBuilder): Fulmo never records
        // a bot, so its beacon is dropped here instead of forwarded.
        if (($payload['is_bot'] ?? null) === true) {
            return null;
        }

        $fields = $recording === Recording::Replay ? $this->replay($payload) : $this->events($payload);

        if ($fields === null) {
            return null;
        }

        $gpc = $request->headers->get('Sec-GPC') === '1';
        $cookie = $request->cookies->get(ConsentCookie::NAME);
        $cookie = is_string($cookie) ? $cookie : null;
        $geo = ConsentGeo::fromRequest($request);

        // Written after the browser fields: none of these can come from the body.
        $envelope = [
            ...$fields,
            'endpoint' => $recording->endpoint(),
            's' => trim((string) config('fulmo-forwarder.site', '')),
            'country' => $geo->country,
            'region' => $geo->region,
            'consent_flags' => ConsentFlags::flags($geo, $gpc, $cookie),
            'received_at' => ($receivedAt ?? Carbon::now())->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];

        if ($gpc) {
            $envelope['gpc'] = true;
        }

        return $envelope;
    }

    /**
     * Heatmap and forms: the `events` list only.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array{events: list<array<string, mixed>|non-empty-string>}|null
     */
    private function events(array $payload): ?array
    {
        $events = $this->eventList($payload['events'] ?? null);

        return $events === null ? null : ['events' => $events];
    }

    /**
     * A replay chunk.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function replay(array $payload): ?array
    {
        $sessionId = $payload['session_id'] ?? null;
        $chunkIndex = $payload['chunk_index'] ?? null;
        $isStart = $payload['is_start'] ?? false;
        $isEnd = $payload['is_end'] ?? false;
        $events = $this->eventList($payload['events'] ?? null, packed: true, allowEmpty: $isEnd === true);

        if (! is_string($sessionId) || preg_match(self::SESSION_ID_PATTERN, $sessionId) !== 1
            || ! is_int($chunkIndex) || $chunkIndex < 0 || $chunkIndex > self::MAX_CHUNK_INDEX
            || ! is_bool($isStart) || ! is_bool($isEnd) || $events === null) {
            return null;
        }

        $chunk = [
            'session_id' => $sessionId,
            'chunk_index' => $chunkIndex,
            'is_start' => $isStart,
            'is_end' => $isEnd,
            'events' => $events,
        ];

        $meta = $this->meta($payload['meta'] ?? null);

        if ($meta !== []) {
            $chunk['meta'] = $meta;
        }

        return $chunk;
    }

    /**
     * A list of 1 to MAX_EVENTS JSON objects, else null. With $packed a
     * non-empty string is an event too: replay.js sends large rrweb events
     * compressed with @rrweb/packer, which Fulmo's sessions webhook stores and
     * its player unpacks. Heatmap and forms events are always objects. With
     * $allowEmpty (a replay end chunk only) an empty list is valid too.
     *
     * @return list<array<string, mixed>|non-empty-string>|null
     */
    private function eventList(mixed $events, bool $packed = false, bool $allowEmpty = false): ?array
    {
        if ($allowEmpty && $events === []) {
            return [];
        }

        if (! is_array($events) || $events === [] || ! array_is_list($events) || count($events) > self::MAX_EVENTS) {
            return null;
        }

        foreach ($events as $event) {
            if ($packed && is_string($event) && $event !== '') {
                continue;
            }

            if (! is_array($event) || $event === [] || array_is_list($event)) {
                return null;
            }
        }

        /** @var non-empty-list<non-empty-array<string, mixed>|non-empty-string> $events */
        return $events;
    }

    /**
     * The replay meta whitelist; a malformed entry is left out.
     *
     * @return array{viewport?: array{w: int, h: int}, path?: string, user_agent_hash?: string, tid?: string}
     */
    private function meta(mixed $meta): array
    {
        if (! is_array($meta)) {
            return [];
        }

        $kept = [];
        $viewport = $meta['viewport'] ?? null;

        if (is_array($viewport) && $this->dimension($viewport['w'] ?? null) && $this->dimension($viewport['h'] ?? null)) {
            /** @var int $w */
            $w = $viewport['w'];
            /** @var int $h */
            $h = $viewport['h'];
            $kept['viewport'] = ['w' => $w, 'h' => $h];
        }

        if (is_string($meta['path'] ?? null)) {
            $kept['path'] = mb_substr(mb_scrub($meta['path'], 'UTF-8'), 0, 1024);
        }

        if (is_string($meta['user_agent_hash'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $meta['user_agent_hash']) === 1) {
            $kept['user_agent_hash'] = $meta['user_agent_hash'];
        }

        if (is_string($meta['tid'] ?? null) && preg_match('/^[a-z0-9]{1,16}$/D', $meta['tid']) === 1) {
            $kept['tid'] = $meta['tid'];
        }

        return $kept;
    }

    private function dimension(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= self::MAX_VIEWPORT;
    }
}
