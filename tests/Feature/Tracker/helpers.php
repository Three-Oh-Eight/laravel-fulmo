<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;
use ThreeOhEight\Fulmo\Transport\TransportResult;

const TRACKER_SITE = 'example.com';

const TRACKER_VISITOR_IP = '198.51.100.9';

const TRACKER_PROXY_IP = '172.70.1.1';

/** The opt-in that makes a tier 0 event carry the visitor's ip and ua. */
const TRACKER_HASH_ON = ['fulmo-forwarder.consent.cookieless_visitor_hash' => true];

/**
 * Enable the forwarder, apply config overrides, then register the routes.
 *
 * @param  array<string, mixed>  $overrides
 */
function trackerBoot(array $overrides = []): void
{
    config(array_merge([
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => TRACKER_SITE,
        'logging.default' => 'null',
    ], $overrides));

    Fulmo::routes();
}

/** Trust the proxy at TRACKER_PROXY_IP, as an app's TrustProxies would. */
function trackerTrustProxy(): void
{
    TrustProxies::at(['172.70.0.0/12']);
    TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR);
    Request::setTrustedProxies(['172.70.0.0/12'], Request::HEADER_X_FORWARDED_FOR);
}

/**
 * A track.js page_view beacon as it is sent at tier 1 and up.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function trackerBeacon(array $overrides = []): array
{
    return array_merge([
        'type' => 'page_view',
        'ts' => now()->getTimestampMs(),
        'url' => '/blog/post?utm_source=news&q=term',
        'path' => '/blog/post',
        'ref' => 'https://www.example.org',
        'sid' => 's_abc123',
        'lang' => 'en-GB',
        'scr' => '1440x900',
        'browser' => 'Firefox',
        'browser_version' => '133',
        'os' => 'macOS',
        'device' => 'desktop',
        'tz' => 'Europe/Amsterdam',
        'tz_offset_min' => -60,
        'country' => 'ZZ',
        'state' => 'XX',
        'policy_version' => 3,
        'region' => 'EU',
        'gpc' => true,
        'qs' => ['utm_source' => 'news', 'utm_medium' => 'mail', 'q' => 'term', 'token' => 'secret'],
        'tid' => 'ab12cd34',
        'user_agent' => 'Smuggled/1.0',
        'ip' => '203.0.113.77',
        'vh' => 'smuggled-visitor-hash',
    ], $overrides);
}

/**
 * Post one beacon. The address is the beacon's REMOTE_ADDR, no proxy is trusted
 * unless the test calls trackerTrustProxy().
 *
 * @param  array<string, mixed>|string  $payload
 * @param  array<string, string>  $server
 */
function trackerPost(array|string $payload, string $consent = '', array $server = [], string $uri = '/fulmo/e'): TestResponse
{
    return test()->call('POST', $uri, [], $consent === '' ? [] : ['fulmo_consent' => $consent], [], [
        'CONTENT_TYPE' => 'application/json',
        'REMOTE_ADDR' => TRACKER_VISITOR_IP,
        'HTTP_USER_AGENT' => 'TestAgent/1.0',
        ...$server,
    ], is_string($payload) ? $payload : (string) json_encode($payload));
}

/** The one queued job, after asserting exactly one was pushed. */
function trackerQueuedJob(): ForwardEvent
{
    Queue::assertPushed(ForwardEvent::class, 1);

    return Queue::pushed(ForwardEvent::class)->first();
}

/** @return array<string, mixed> */
function trackerQueuedEvent(): array
{
    return trackerQueuedJob()->event;
}

/** An EventTransport double recording every event. */
final class TrackerFakeTransport implements EventTransport
{
    /** @var list<array{event: array<string, mixed>, id: string}> */
    public array $calls = [];

    /** @param  Closure(): TransportResult|null  $responder */
    public function __construct(private readonly ?Closure $responder = null) {}

    public function send(array $event, string $deliveryId): TransportResult
    {
        $this->calls[] = ['event' => $event, 'id' => $deliveryId];

        return $this->responder !== null ? ($this->responder)() : TransportResult::delivered();
    }
}

/**
 * Records every call on the log facade. The framework's deprecation notices
 * (HandleExceptions writes them to the `deprecations` channel, e.g. a Symfony
 * deprecation inside Illuminate\Http\Response) go to $deprecations, not $calls:
 * they are not this package logging.
 */
final class TrackerLogRecorder
{
    /** @var list<array{level: string, message: mixed, context: mixed}> */
    public array $calls = [];

    public ?self $deprecations = null;

    public function channel(?string $channel = null): self
    {
        if ($channel === 'deprecations') {
            return $this->deprecations ??= new self;
        }

        $this->calls[] = ['level' => 'channel', 'message' => $channel, 'context' => []];

        return $this;
    }

    /** @param  array<int, mixed>  $arguments */
    public function __call(string $level, array $arguments): void
    {
        $this->calls[] = ['level' => $level, 'message' => $arguments[0] ?? null, 'context' => $arguments[1] ?? []];
    }

    public function dump(): string
    {
        return (string) json_encode($this->calls);
    }
}

function trackerRecordLog(): TrackerLogRecorder
{
    $recorder = new TrackerLogRecorder;
    Log::swap($recorder);

    return $recorder;
}
