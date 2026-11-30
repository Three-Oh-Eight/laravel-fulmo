<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use ThreeOhEight\Fulmo\Contracts\RecordingTransport;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Http\Controllers\RecordingController;
use ThreeOhEight\Fulmo\Recording\Recording;
use ThreeOhEight\Fulmo\Transport\HttpTransport;
use ThreeOhEight\Fulmo\Transport\TransportResult;

require_once __DIR__.'/recording-helpers.php';

/*
| The three recording routes: switches, response codes, input validation and
| their own limiters.
*/

it('registers the three named routes under the tracker prefix', function () {
    recordingBoot();

    expect(route('fulmo.heatmap', absolute: false))->toBe('/fulmo/hm')
        ->and(route('fulmo.forms', absolute: false))->toBe('/fulmo/fa')
        ->and(route('fulmo.replay', absolute: false))->toBe('/fulmo/sr')
        ->and(Route::getRoutes()->getByName('fulmo.replay')?->methods())->toContain('POST');
});

it('answers 404 and queues nothing while the feature is off', function (string $path, string $key) {
    recordingBoot(["fulmo-forwarder.{$key}.enabled" => false]);
    Queue::fake();

    recordingPost($path, recordingBody($path))->assertNotFound();

    Queue::assertNothingPushed();
})->with([
    'heatmap' => ['hm', 'heatmap'],
    'forms' => ['fa', 'forms'],
    'replay' => ['sr', 'replay'],
]);

it('answers 404 while the tracker is off, even with the feature on', function (string $path) {
    recordingBoot(['fulmo-forwarder.enabled' => false]);
    Queue::fake();

    recordingPost($path, recordingBody($path))->assertNotFound();

    Queue::assertNothingPushed();
})->with(['hm', 'fa', 'sr']);

it('is off by default', function () {
    trackerBoot();

    foreach (Recording::cases() as $recording) {
        expect(Fulmo::recordingEnabled($recording))->toBeFalse()
            ->and(Fulmo::recordingMaxBodyBytes($recording))->toBe($recording->defaultMaxBodyBytes());
    }
});

it('answers 204 and queues nothing for a malformed beacon', function (string $path, array|string $body) {
    recordingBoot();
    Queue::fake();

    recordingPost($path, $body)->assertNoContent();

    Queue::assertNothingPushed();
})->with([
    'not json' => ['hm', 'nope'],
    'a json list' => ['hm', [['type' => 'click']]],
    'no events' => ['hm', ['x' => 1]],
    'empty events' => ['fa', ['events' => []]],
    'empty heatmap events' => ['hm', ['events' => []]],
    'empty replay events, not the end' => ['sr', recordingBody('sr', ['events' => [], 'is_end' => false])],
    'empty replay events, is_end missing' => ['sr', array_diff_key(recordingBody('sr', ['events' => []]), ['is_end' => true])],
    'replay events missing on the end chunk' => ['sr', array_diff_key(recordingBody('sr', ['is_end' => true]), ['events' => true])],
    'events not a list' => ['hm', ['events' => ['a' => ['type' => 'click']]]],
    'a scalar event' => ['hm', ['events' => [['type' => 'click'], 'click']]],
    'a list event' => ['fa', ['events' => [[1, 2]]]],
    '101 events' => ['hm', ['events' => array_fill(0, 101, ['type' => 'click'])]],
    'bad session id' => ['sr', recordingBody('sr', ['session_id' => 'sr_ABC_def'])],
    'session id with newline' => ['sr', recordingBody('sr', ['session_id' => "sr_abc_def\n"])],
    'session id too long' => ['sr', recordingBody('sr', ['session_id' => 'sr_'.str_repeat('a', 17).'_b'])],
    'no session id' => ['sr', recordingBody('sr', ['session_id' => null])],
    'chunk index negative' => ['sr', recordingBody('sr', ['chunk_index' => -1])],
    'chunk index too large' => ['sr', recordingBody('sr', ['chunk_index' => 100000])],
    'chunk index a string' => ['sr', recordingBody('sr', ['chunk_index' => '1'])],
    'is_end not a bool' => ['sr', recordingBody('sr', ['is_end' => 'yes'])],
    'replay with 101 events' => ['sr', recordingBody('sr', ['events' => array_fill(0, 101, ['type' => 3])])],
]);

it('accepts exactly 100 events', function () {
    recordingBoot();
    Queue::fake();

    recordingPost('hm', ['events' => array_fill(0, 100, ['type' => 'click'])])->assertNoContent();

    expect(recordingQueuedJob()->envelope()['events'])->toHaveCount(100);
});

/** An rrweb event as @rrweb/packer's pack() turns it into a string. */
const RECORDING_PACKED_EVENT = "x\u{9c}\u{ab}V*\u{a9},HU\u{b2}2\u{d4}QJ";

it('forwards a packed string event for a replay chunk', function () {
    recordingBoot();
    Queue::fake();

    recordingPost('sr', recordingBody('sr', [
        'events' => [['type' => 4, 'timestamp' => 1700000000000, 'data' => ['width' => 1440, 'height' => 900]], RECORDING_PACKED_EVENT],
    ]))->assertNoContent();

    expect(recordingQueuedJob()->envelope()['events'])->toHaveCount(2)
        ->and(recordingQueuedJob()->envelope()['events'][1])->toBe(RECORDING_PACKED_EVENT);
});

it('forwards an empty end chunk for a replay', function () {
    recordingBoot();
    Queue::fake();

    recordingPost('sr', recordingBody('sr', [
        'chunk_index' => 3,
        'is_start' => false,
        'is_end' => true,
        'events' => [],
    ]))->assertNoContent();

    $envelope = recordingQueuedJob()->envelope();

    expect($envelope['endpoint'])->toBe('/sr')
        ->and($envelope['session_id'])->toBe('sr_abc123_def456')
        ->and($envelope['chunk_index'])->toBe(3)
        ->and($envelope['is_end'])->toBeTrue()
        ->and($envelope['events'])->toBe([]);
});

it('drops an empty string event for a replay chunk', function () {
    recordingBoot();
    Queue::fake();

    recordingPost('sr', recordingBody('sr', ['events' => [RECORDING_PACKED_EVENT, '']]))->assertNoContent();

    Queue::assertNothingPushed();
});

it('drops a string event for heatmap and forms', function (string $path) {
    recordingBoot();
    Queue::fake();

    recordingPost($path, ['events' => [['type' => 'click'], RECORDING_PACKED_EVENT]])->assertNoContent();

    Queue::assertNothingPushed();
})->with(['hm', 'fa']);

it('answers 204 and forwards nothing for a beacon flagged as a bot', function (string $path) {
    recordingBoot();
    Queue::fake();

    recordingPost($path, recordingBody($path, ['is_bot' => true]))->assertNoContent();

    Queue::assertNothingPushed();
})->with(['hm', 'fa', 'sr']);

it('sends nothing to Fulmo for a bot beacon in sync mode', function () {
    app()->instance(RecordingTransport::class, new class implements RecordingTransport
    {
        public function sendRecording(Recording $recording, array $envelope, string $deliveryId): TransportResult
        {
            throw new RuntimeException('must not be called');
        }
    });
    recordingBoot(['fulmo-forwarder.dispatch.mode' => 'sync']);
    Log::spy();

    recordingPost('sr', recordingBody('sr', ['is_bot' => true]))->assertNoContent();

    Log::shouldNotHaveReceived('error');
});

it('forwards a beacon without is_bot when the flag is not true', function (mixed $flag) {
    recordingBoot();
    Queue::fake();

    recordingPost('hm', recordingBody('hm', ['is_bot' => $flag]))->assertNoContent();

    expect(recordingQueuedJob()->envelope())->not->toHaveKeys(['is_bot', 'ua', 'ip', 'user_agent']);
})->with([
    'false' => [false],
    'a string' => ['true'],
    'one' => [1],
]);

it('answers 413 when the envelope would exceed Fulmo\'s body cap', function (string $path, array $body) {
    recordingBoot([
        'fulmo-forwarder.heatmap.max_body_bytes' => 2_000_000,
        'fulmo-forwarder.replay.max_body_bytes' => 2_000_000,
    ]);
    Queue::fake();

    recordingPost($path, $body)->assertStatus(413);

    Queue::assertNothingPushed();
})->with([
    'hm' => ['hm', ['events' => [['type' => 'click', 'pad' => str_repeat('x', 100_000)]]]],
    'sr' => ['sr', recordingBody('sr', ['events' => [str_repeat('x', 1_200_000)]])],
]);

it('answers 204 for an envelope over Fulmo\'s cap when consent is refused', function (string $consent) {
    recordingBoot(['fulmo-forwarder.replay.max_body_bytes' => 2_000_000]);
    Queue::fake();

    recordingPost('sr', recordingBody('sr', ['events' => [str_repeat('x', 1_200_000)]]), consent: $consent)->assertNoContent();

    Queue::assertNothingPushed();
})->with([
    'no rec' => ['v=3&a=1'],
    'no cookie' => [''],
]);

it('writes the server fields over a replay body carrying string events', function () {
    recordingBoot();
    Queue::fake();

    recordingPost('sr', recordingBody('sr', [
        'events' => [RECORDING_PACKED_EVENT],
        'endpoint' => '/hm',
        's' => 'evil.example',
        'country' => 'US',
        'region' => 'CA',
        'consent_flags' => ['rec' => 1, 'a' => 1],
        'received_at' => '2000-01-01T00:00:00.000Z',
        'gpc' => false,
        'tier' => 2,
        'site' => 'evil.example',
    ]))->assertNoContent();

    $envelope = recordingQueuedJob()->envelope();

    expect($envelope['endpoint'])->toBe('/sr')
        ->and($envelope['s'])->toBe(trim((string) config('fulmo-forwarder.site')))
        ->and($envelope['country'])->toBe('NL')
        ->and($envelope['region'])->toBe('NH')
        ->and($envelope['consent_flags'])->not->toBe(['rec' => 1, 'a' => 1])
        ->and($envelope['received_at'])->not->toBe('2000-01-01T00:00:00.000Z')
        ->and($envelope)->not->toHaveKeys(['gpc', 'tier', 'site'])
        ->and($envelope['events'])->toBe([RECORDING_PACKED_EVENT]);
});

it('answers 413 above the body limit, from the route as well', function (string $path, int $limit, bool $globalGuard) {
    recordingBoot(['fulmo-forwarder.routes.global_body_guard' => $globalGuard]);
    Queue::fake();

    recordingPost($path, recordingBody($path), server: ['CONTENT_LENGTH' => (string) ($limit + 1)])->assertStatus(413);

    Queue::assertNothingPushed();
})->with([
    'hm' => ['hm', 65536],
    'fa' => ['fa', 65536],
    'sr' => ['sr', 1000000],
])->with(['global guard' => true, 'route only' => false]);

it('refuses a body larger than the limit without Content-Length', function () {
    recordingBoot(['fulmo-forwarder.heatmap.max_body_bytes' => 64]);
    Queue::fake();

    recordingPost('hm', ['events' => [['type' => 'click', 'pad' => str_repeat('x', 100)]]], server: ['CONTENT_LENGTH' => ''])->assertStatus(413);

    Queue::assertNothingPushed();
});

it('limits each recording apart from the page views', function () {
    recordingBoot([
        'fulmo-forwarder.limits.heatmap_per_ip' => 1,
        'fulmo-forwarder.limits.tracker_per_ip' => 1,
    ]);
    Queue::fake();

    recordingPost('hm', recordingBody('hm'))->assertNoContent();
    recordingPost('hm', recordingBody('hm'))->assertTooManyRequests();

    // The page-view and other recording buckets are untouched by the heatmap's.
    recordingPost('fa', recordingBody('fa'))->assertNoContent();
    recordingPost('sr', recordingBody('sr'))->assertNoContent();
    trackerPost(trackerBeacon(), 'v=3&a=1')->assertNoContent();
    trackerPost(trackerBeacon(), 'v=3&a=1')->assertTooManyRequests();

    recordingPost('fa', recordingBody('fa'))->assertNoContent();
});

it('defaults replay to 240 per IP and 900 globally in config', function () {
    expect(config('fulmo-forwarder.limits.replay_per_ip'))->toBe(240)
        ->and(config('fulmo-forwarder.limits.replay_global'))->toBe(900);
});

it('limits replay to 240 per IP from the code default when the config keys are absent', function () {
    recordingBoot();
    config(['fulmo-forwarder.limits' => collect(config('fulmo-forwarder.limits'))->except(['replay_per_ip', 'replay_global'])->all()]);
    Queue::fake();

    expect(config()->has('fulmo-forwarder.limits.replay_per_ip'))->toBeFalse()
        ->and(config()->has('fulmo-forwarder.limits.replay_global'))->toBeFalse();

    foreach (range(1, 240) as $i) {
        expect(recordingPost('sr', recordingBody('sr'))->status())->not->toBe(429);
    }

    recordingPost('sr', recordingBody('sr'))->assertTooManyRequests();
});

it('logs an over-cap beacon at most once a minute', function () {
    recordingBoot(['fulmo-forwarder.heatmap.max_body_bytes' => 2_000_000]);
    Cache::forget(RecordingController::OVERSIZED_LOGGED_KEY);
    Queue::fake();
    Log::spy();

    $body = ['events' => [['type' => 'click', 'pad' => str_repeat('x', 100_000)]]];

    recordingPost('hm', $body)->assertStatus(413);
    recordingPost('hm', $body)->assertStatus(413);

    Log::shouldHaveReceived('warning')->once()
        ->with('Fulmo recording beacon dropped: over Fulmo body cap.', ['exception' => RecordingController::class, 'code' => 413]);
    Queue::assertNothingPushed();
});

it('logs a failed sync delivery through the controller once a minute, status and webhook id only', function () {
    recordingBoot([
        'fulmo-forwarder.dispatch.mode' => 'sync',
        'fulmo-forwarder.transport.url' => 'https://fulmo.example.com',
        'fulmo-forwarder.transport.source_id' => 'example-site',
        'fulmo-forwarder.transport.secret' => 'sync-secret-0123456789',
    ]);
    Cache::forget('fulmo-forwarder:sync-retry-logged');
    Cache::forget(HttpTransport::CIRCUIT_KEY);
    Cache::forget(Recording::Heatmap->circuitKey());
    Http::fake(['*' => Http::response('', 503)]);
    Queue::fake();
    Log::spy();

    recordingPost('hm', recordingBody('hm'))->assertNoContent();
    recordingPost('hm', recordingBody('hm'))->assertNoContent();

    Http::assertSentCount(2);
    Queue::assertNothingPushed();
    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => $message === 'Fulmo recording not delivered on the sync connection, not retried.'
            && array_keys($context) === ['status', 'webhook_id']
            && $context['status'] === 503
            && is_string($context['webhook_id'])
    );
});

it('answers 204 and logs class and code only when forwarding throws', function () {
    app()->instance(RecordingTransport::class, new class implements RecordingTransport
    {
        public function sendRecording(Recording $recording, array $envelope, string $deliveryId): TransportResult
        {
            throw new RuntimeException('private-page-content', 7);
        }
    });
    recordingBoot(['fulmo-forwarder.dispatch.mode' => 'sync']);
    Log::spy();

    recordingPost('hm', recordingBody('hm'))->assertNoContent();

    Log::shouldHaveReceived('error')->once()
        ->with('Fulmo recording beacon could not be forwarded.', ['exception' => RuntimeException::class, 'code' => 7]);
});

it('caps recordings with their own global limit', function () {
    recordingBoot(['fulmo-forwarder.limits.replay_global' => 1]);
    Queue::fake();

    recordingPost('sr', recordingBody('sr'))->assertNoContent();
    recordingPost('sr', recordingBody('sr'), server: ['HTTP_X_FORWARDED_FOR' => '198.51.100.200'])->assertTooManyRequests();
    recordingPost('hm', recordingBody('hm'))->assertNoContent();
});
