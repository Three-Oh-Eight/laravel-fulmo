<?php

declare(strict_types=1);

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;
use ThreeOhEight\Fulmo\Transport\HttpTransport;
use ThreeOhEight\Fulmo\Transport\TransportResult;

require_once __DIR__.'/helpers.php';

/*
| dispatch.mode decides when ForwardEvent runs: queued (default), after the
| response, or inline without touching the queue. The transport is swappable.
*/

it('queues ForwardEvent on the default connection and queue', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), 'v=3&a=1')->assertNoContent();

    $job = trackerQueuedJob();

    expect($job->connection)->toBeNull()
        ->and($job->queue)->toBeNull()
        ->and($job->deliveryId)->toMatch('/^[0-9a-f-]{36}$/');
});

it('queues ForwardEvent on dispatch.connection and dispatch.queue', function () {
    trackerBoot([
        'fulmo-forwarder.dispatch.mode' => 'queue',
        'fulmo-forwarder.dispatch.connection' => 'redis',
        'fulmo-forwarder.dispatch.queue' => 'fulmo-events',
    ]);
    Queue::fake();

    trackerPost(trackerBeacon(), 'v=3&a=1')->assertNoContent();

    Queue::assertPushedOn('fulmo-events', ForwardEvent::class);

    expect(trackerQueuedJob()->connection)->toBe('redis');
});

it('gives every beacon its own delivery id', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), 'v=3&a=1');
    trackerPost(trackerBeacon(), 'v=3&a=1');

    $ids = Queue::pushed(ForwardEvent::class)->map->deliveryId->all();

    expect($ids)->toHaveCount(2)->and($ids[0])->not->toBe($ids[1]);
});

it('delivers in after_response mode once the response terminates', function () {
    $transport = new TrackerFakeTransport;
    app()->instance(EventTransport::class, $transport);
    trackerBoot([...TRACKER_HASH_ON, 'fulmo-forwarder.dispatch.mode' => 'after_response']);

    trackerPost(trackerBeacon())->assertNoContent();

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['event'])->toMatchArray(['tier' => 0, 'ip' => TRACKER_VISITOR_IP]);
});

it('calls the transport inline in sync mode and pushes nothing', function () {
    $transport = new TrackerFakeTransport;
    app()->instance(EventTransport::class, $transport);
    trackerBoot([...TRACKER_HASH_ON, 'fulmo-forwarder.dispatch.mode' => 'sync']);
    Queue::fake();
    Bus::fake();

    trackerPost(trackerBeacon())->assertNoContent();

    Queue::assertNothingPushed();
    Bus::assertNothingDispatched();

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['event'])->toMatchArray(['tier' => 0, 'type' => 'load', 'ip' => TRACKER_VISITOR_IP, 'ua' => 'TestAgent/1.0'])
        ->and($transport->calls[0]['id'])->toMatch('/^[0-9a-f-]{36}$/');
});

it('keeps ip and ua out of the sync transport call at tier zero by default', function (string $mode) {
    $transport = new TrackerFakeTransport;
    app()->instance(EventTransport::class, $transport);
    trackerBoot(['fulmo-forwarder.dispatch.mode' => $mode]);

    trackerPost(trackerBeacon(), '', ['HTTP_USER_AGENT' => 'SecretBrowser/1.0'])->assertNoContent();

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['event']['tier'])->toBe(0)
        ->and($transport->calls[0]['event'])->not->toHaveKey('ip')->not->toHaveKey('ua')->not->toHaveKey('vh');
})->with(['after_response', 'sync']);

it('keeps ip and ua out of the sync transport call above tier zero', function () {
    $transport = new TrackerFakeTransport;
    app()->instance(EventTransport::class, $transport);
    trackerBoot([...TRACKER_HASH_ON, 'fulmo-forwarder.dispatch.mode' => 'sync']);

    trackerPost(trackerBeacon(), 'v=3&a=1')->assertNoContent();

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['event'])->not->toHaveKey('ip')->not->toHaveKey('ua');
});

it('answers 204 when the transport throws in sync mode', function () {
    app()->instance(EventTransport::class, new TrackerFakeTransport(fn () => throw new RuntimeException('boom')));
    trackerBoot(['fulmo-forwarder.dispatch.mode' => 'sync']);

    trackerPost(trackerBeacon())->assertNoContent();
});

it('logs only the exception class and code when the sync transport throws', function () {
    app()->instance(EventTransport::class, new TrackerFakeTransport(fn () => throw new RuntimeException(
        'insert failed: {"ip":"203.0.113.9","ua":"SecretBrowser/1.0","path":"/private-page"}', 42,
    )));
    trackerBoot([...TRACKER_HASH_ON, 'fulmo-forwarder.dispatch.mode' => 'sync']);
    $log = trackerRecordLog();

    trackerPost(trackerBeacon(['path' => '/private-page']), '', ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'SecretBrowser/1.0'])->assertNoContent();

    expect($log->calls)->toHaveCount(1)
        ->and($log->calls[0]['context'])->toBe(['exception' => RuntimeException::class, 'code' => 42])
        ->and($log->dump())->not->toContain('203.0.113.9')
        ->not->toContain('SecretBrowser')
        ->not->toContain('private-page');
});

it('refuses a body over max_body_bytes sent without Content-Length', function () {
    $raw = (string) json_encode(trackerBeacon());
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => strlen($raw) - 1]);
    Queue::fake();

    // 204, not the middleware's 413: no length was declared, so only the bounded read can refuse it.
    trackerPost($raw, 'v=3&a=1')->assertNoContent();

    Queue::assertNothingPushed();
});

it('accepts a body of exactly max_body_bytes', function () {
    $raw = (string) json_encode(trackerBeacon());
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => strlen($raw)]);
    Queue::fake();

    trackerPost($raw, 'v=3&a=1')->assertNoContent();

    Queue::assertPushed(ForwardEvent::class, 1);
});

it('binds the HTTP transport by default', function () {
    expect(app(EventTransport::class))->toBeInstanceOf(HttpTransport::class);
});

it('swaps the event transport through Fulmo::transportUsing', function () {
    $transport = new TrackerFakeTransport;
    $received = null;

    Fulmo::transportUsing(events: function (Container $container) use ($transport, &$received): EventTransport {
        $received = $container;

        return $transport;
    });
    trackerBoot(['fulmo-forwarder.dispatch.mode' => 'sync']);

    trackerPost(trackerBeacon())->assertNoContent();

    expect($received)->toBeInstanceOf(Container::class)
        ->and(app(EventTransport::class))->toBe($transport)
        ->and($transport->calls)->toHaveCount(1);
});

it('swaps the event transport with a plain container binding', function () {
    $transport = new TrackerFakeTransport;
    app()->singleton(EventTransport::class, fn () => $transport);
    trackerBoot(['fulmo-forwarder.dispatch.mode' => 'sync']);

    trackerPost(trackerBeacon())->assertNoContent();

    expect(app(EventTransport::class))->toBe($transport)
        ->and($transport->calls)->toHaveCount(1);
});

it('logs nothing from the request path in any mode', function (string $mode) {
    $transport = new TrackerFakeTransport;
    app()->instance(EventTransport::class, $transport);
    trackerBoot([...TRACKER_HASH_ON, 'fulmo-forwarder.dispatch.mode' => $mode]);
    $log = trackerRecordLog();
    Queue::fake();

    trackerPost(trackerBeacon(), '', ['HTTP_USER_AGENT' => 'SecretBrowser/1.0'])->assertNoContent();

    expect($log->calls)->toBe([]);
})->with(['queue', 'after_response', 'sync']);

it('never logs the address, user agent or event when Fulmo refuses a tier zero event', function (int $status) {
    $transport = new TrackerFakeTransport(fn () => TransportResult::response($status));
    app()->instance(EventTransport::class, $transport);
    trackerBoot([...TRACKER_HASH_ON, 'fulmo-forwarder.dispatch.mode' => 'sync']);
    Cache::flush();
    $log = trackerRecordLog();

    trackerPost(trackerBeacon(['path' => '/private-page']), '', ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'SecretBrowser/1.0'])->assertNoContent();

    expect($transport->calls[0]['event'])->toMatchArray(['ip' => '203.0.113.9', 'ua' => 'SecretBrowser/1.0'])
        ->and($log->calls)->not->toBe([])
        ->and($log->dump())->not->toContain('203.0.113.9')
        ->not->toContain('SecretBrowser')
        ->not->toContain('private-page')
        ->not->toContain('smuggled-visitor-hash');
})->with([
    'bad request' => [400],
    'unauthorized' => [401],
    'invalid body' => [422],
]);
