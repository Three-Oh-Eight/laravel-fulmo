<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/../Tracker/helpers.php';

/*
| Replays the exact requests the Kotlin SDK (fulmo-kotlin) captured in its
| wire fixtures against POST {prefix}/app: same method, path, headers and
| body bytes (gzip included). Copy them from
| fulmo-analytics/src/test/resources/wire/ in fulmo-kotlin to
| tests/fixtures/sdk-wire/kotlin/ after regenerating them there.
*/

/**
 * @return array{name: string, method: string, path: string, headers: array<string, string>, body_encoding: string, body: string, sent_at: int}
 */
function kotlinWireFixture(string $name): array
{
    $path = __DIR__.'/../../fixtures/sdk-wire/kotlin/'.$name.'.json';

    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

/** Replay a fixture at its own sent_at, from APP_VISITOR_IP in NL-NH through the trusted proxy. */
function kotlinWireReplay(string $name): TestResponse
{
    $fixture = kotlinWireFixture($name);

    test()->travelTo(Carbon::createFromTimestampMs($fixture['sent_at']));

    $server = appViaProxy();
    foreach ($fixture['headers'] as $header => $value) {
        $key = strtoupper(str_replace('-', '_', $header));
        $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $value;
    }

    $body = $fixture['body_encoding'] === 'base64'
        ? (string) base64_decode($fixture['body'], true)
        : $fixture['body'];

    return appRecord(test()->call($fixture['method'], $fixture['path'], [], [], [], $server, $body));
}

/** The JSON body of a fixture as the SDK serialised it, gunzipped when needed. */
function kotlinWireJsonBody(string $name): string
{
    $fixture = kotlinWireFixture($name);

    $body = $fixture['body_encoding'] === 'base64'
        ? (string) base64_decode($fixture['body'], true)
        : $fixture['body'];

    $encoding = appSchemaHeaders($fixture['headers'])['Content-Encoding'] ?? 'identity';

    return $encoding === 'gzip' ? (string) gzdecode($body) : $body;
}

afterEach(function () {
    try {
        appAssertContractShapes();
    } finally {
        $this->travelBack();
        TrustProxies::flushState();
        Request::setTrustedProxies([], -1);
    }
});

it('sends a body that matches the batch schema', function (string $name) {
    assertMatchesAppSchema(kotlinWireJsonBody($name), 'batch');
})->with(['tier1', 'tier0', 'gzip']);

it('sends headers that match the headers schema', function (string $name) {
    assertMatchesAppSchema(appSchemaHeaders(kotlinWireFixture($name)['headers']), 'headers');
})->with(['tier1', 'tier0', 'gzip']);

it('accepts the kotlin tier 1 batch and forwards the app fields on every event', function () {
    appBoot(TRACKER_HASH_ON);
    Queue::fake();

    kotlinWireReplay('tier1')
        ->assertStatus(202)
        ->assertExactJson(['accepted' => 3, 'discarded' => 0, 'rejected' => [], 'rejected_count' => 0]);

    $events = appQueuedEvents();

    expect($events)->toHaveCount(3);

    foreach ($events as $event) {
        expect($event)->toMatchArray([
            'tier' => 1,
            'platform' => 'android',
            'app_version' => '2.3.0',
            'app_build' => '412',
            'os' => 'Android 16',
            'device' => 'mobile',
            'browser' => 'Dialed',
            'browser_version' => '2.3.0',
            'consent_flags' => APP_GRANTED,
        ])->not->toHaveKeys(['ip', 'ua', 'lang', 'tz']);
        expect($event['sid'])->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
            ->and($event['tid'])->toMatch('/^[0-9a-f]{16}$/');
    }

    expect($events[0])->toMatchArray(['type' => 'event', 'path' => '/', 'evt' => ['name' => 'app_open', 'props' => ['cold' => true]]])
        ->and($events[1])->toMatchArray(['type' => 'page_view', 'path' => '/rides/detail', 'title' => 'Ride detail', 'url' => '/rides/detail'])
        ->and($events[2])->toMatchArray(['type' => 'event', 'path' => '/rides/detail', 'evt' => ['name' => 'ride_saved', 'props' => ['count' => 2, 'ok' => true]]])
        ->and($events[2])->not->toHaveKey('title');
});

it('accepts the kotlin tier 0 batch as a bare load with the hashing inputs', function () {
    appBoot(TRACKER_HASH_ON);
    Queue::fake();

    $fixture = kotlinWireFixture('tier0');

    // The SDK drops the tier 0 custom event on the device, so only the screen is on the wire.
    kotlinWireReplay('tier0')
        ->assertStatus(202)
        ->assertExactJson(['accepted' => 1, 'discarded' => 0, 'rejected' => [], 'rejected_count' => 0]);

    $events = appQueuedEvents();

    expect($events)->toHaveCount(1)
        ->and($events[0])->toMatchArray([
            'tier' => 0,
            'type' => 'load',
            'path' => '/garage',
            'platform' => 'android',
            'app_version' => '2.3.0',
            'app_build' => '412',
            'ip' => APP_VISITOR_IP,
            'ua' => $fixture['headers']['User-Agent'],
        ])
        ->not->toHaveKeys(['sid', 'tid', 'title', 'evt', 'browser', 'os', 'device', 'url']);
});

it('accepts the kotlin gzip batch byte for byte', function () {
    appBoot();
    Queue::fake();

    expect(kotlinWireFixture('gzip')['headers'])->toHaveKey('Content-Encoding', 'gzip');

    $sent = count(json_decode(kotlinWireJsonBody('gzip'), true, flags: JSON_THROW_ON_ERROR)['events']);

    kotlinWireReplay('gzip')
        ->assertStatus(202)
        ->assertExactJson(['accepted' => $sent, 'discarded' => 0, 'rejected' => [], 'rejected_count' => 0]);

    $events = appQueuedEvents();

    expect($events)->toHaveCount($sent)
        ->and(collect($events)->pluck('platform')->unique()->all())->toBe(['android'])
        ->and(collect($events)->pluck('tier')->unique()->all())->toBe([1]);
});
