<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Recording\Recording;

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

it('caps recordings with their own global limit', function () {
    recordingBoot(['fulmo-forwarder.limits.replay_global' => 1]);
    Queue::fake();

    recordingPost('sr', recordingBody('sr'))->assertNoContent();
    recordingPost('sr', recordingBody('sr'), server: ['HTTP_X_FORWARDED_FOR' => '198.51.100.200'])->assertTooManyRequests();
    recordingPost('hm', recordingBody('hm'))->assertNoContent();
});
