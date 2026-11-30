<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;

const APP_SITE = 'dialed.at';

const APP_BATCH_ID = '6f1c2b7e-9d4a-4c1b-8e2f-0a3b5c7d9e11';

const APP_SID = '0b7e3c1a-5d2f-4e8a-9b6c-1f2e3d4c5b6a';

const APP_TID = 'a3f09c41d27e6b85';

const APP_UA = 'Dialed/2.3.0 (iOS 26.1; iPhone)';

const APP_VISITOR_IP = '203.0.113.7';

const APP_PROXY_IP = '172.70.1.1';

const APP_GRANTED = ['v' => 3, 'a' => 1, 'sd' => 0, 'om' => 0, 'dl' => 0, 'utm' => 0, 'mk' => 0, 'rec' => 0];

/**
 * Enable the tracker and the app ingest (no host middleware unless given),
 * apply overrides, then register the routes.
 *
 * @param  array<string, mixed>  $overrides
 */
function appBoot(array $overrides = []): void
{
    $GLOBALS['fulmoAppResponses'] = [];

    config(array_merge([
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => APP_SITE,
        'fulmo-forwarder.app.enabled' => true,
        'fulmo-forwarder.app.middleware' => [],
        'logging.default' => 'null',
    ], $overrides));

    Fulmo::routes();
}

/** Trust the proxy at APP_PROXY_IP for the X-Forwarded-For and CF geo headers. */
function appTrustProxy(): void
{
    TrustProxies::at(['172.70.0.0/12']);
    TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR);
    Request::setTrustedProxies(['172.70.0.0/12'], Request::HEADER_X_FORWARDED_FOR);
}

/** The server vars of a request from APP_VISITOR_IP in NL-NH through the trusted proxy. */
function appViaProxy(): array
{
    appTrustProxy();

    return [
        'REMOTE_ADDR' => APP_PROXY_IP,
        'HTTP_X_FORWARDED_FOR' => APP_VISITOR_IP,
        'HTTP_CF_IPCOUNTRY' => 'NL',
        'HTTP_CF_REGION_CODE' => 'NH',
    ];
}

/**
 * A batch as the iOS SDK sends it. $consent null leaves `consent` out (no choice).
 *
 * @param  list<mixed>  $events
 * @param  array<string, mixed>|null  $consent
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function appBatch(array $events, ?array $consent = APP_GRANTED, array $overrides = []): array
{
    $batch = [
        'sent_at' => now()->getTimestampMs(),
        'app' => ['platform' => 'ios', 'name' => 'Dialed', 'version' => '2.3.0', 'build' => '412', 'os' => 'iOS 26.1', 'device' => 'mobile', 'lang' => 'nl', 'tz' => 'Europe/Amsterdam'],
        'events' => $events,
    ];

    if ($consent !== null) {
        $batch['consent'] = $consent;
    }

    return array_merge($batch, $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function appScreen(array $overrides = []): array
{
    return array_merge([
        'type' => 'page_view',
        'ts' => now()->getTimestampMs() - 1000,
        'path' => '/rides/detail',
        'title' => 'Ride detail',
        'sid' => APP_SID,
        'tid' => APP_TID,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function appOpen(array $overrides = []): array
{
    return array_merge([
        'type' => 'event',
        'ts' => now()->getTimestampMs() - 2000,
        'path' => '/',
        'evt' => ['name' => 'app_open', 'props' => ['cold' => true]],
        'sid' => APP_SID,
        'tid' => APP_TID,
    ], $overrides);
}

/**
 * Post one batch. A server var set to null is left out (e.g. the batch id header).
 *
 * @param  array<string, mixed>|string  $body
 * @param  array<string, string|null>  $server
 */
function appPost(array|string $body, array $server = []): TestResponse
{
    $server = array_filter(array_merge([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_FULMO_BATCH_ID' => APP_BATCH_ID,
        'HTTP_USER_AGENT' => APP_UA,
        'REMOTE_ADDR' => APP_VISITOR_IP,
    ], $server), fn (?string $value): bool => $value !== null);

    return appRecord(test()->call('POST', '/fulmo/app', [], [], [], $server, is_string($body) ? $body : (string) json_encode($body)));
}

/** Remember a response for appAssertContractShapes(). */
function appRecord(TestResponse $response): TestResponse
{
    $GLOBALS['fulmoAppResponses'][] = $response;

    return $response;
}

/**
 * Check every recorded response and every queued ForwardEvent payload against
 * the shipped schemas, then forget the responses. A 202 body must match
 * response-accepted, a JSON error body response-error; the host middleware's
 * own answers (401, 403, 429) and bodiless 404 or 413 are outside the contract.
 */
function appAssertContractShapes(): void
{
    $responses = $GLOBALS['fulmoAppResponses'] ?? [];
    $GLOBALS['fulmoAppResponses'] = [];

    foreach ($responses as $response) {
        $status = $response->getStatusCode();
        $isJson = str_contains((string) $response->headers->get('Content-Type'), 'json');

        if ($status === 202) {
            assertMatchesAppSchema($response->getContent(), 'response-accepted');
        } elseif ($status >= 400 && $isJson && ! in_array($status, [401, 403, 429], true)) {
            assertMatchesAppSchema($response->getContent(), 'response-error');
        }
    }

    if (Queue::getFacadeRoot() instanceof QueueFake) {
        foreach (appQueuedEvents() as $event) {
            assertMatchesAppSchema($event, 'forwarded-event');
        }
    }
}

/** @return list<array<string, mixed>> */
function appQueuedEvents(): array
{
    return Queue::pushed(ForwardEvent::class)->map(fn (ForwardEvent $job): array => $job->event)->values()->all();
}

/** @return list<string> */
function appQueuedIds(): array
{
    return Queue::pushed(ForwardEvent::class)->map(fn (ForwardEvent $job): string => $job->deliveryId)->values()->all();
}

/** A stand-in for the host app's guard: 401 unless X-Test-Token is `ok`. */
final class AppRequiresTestToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->headers->get('X-Test-Token') !== 'ok') {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return $next($request);
    }
}
