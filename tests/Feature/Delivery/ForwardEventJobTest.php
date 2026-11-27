<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;
use ThreeOhEight\Fulmo\Transport\HttpTransport;
use ThreeOhEight\Fulmo\Transport\TransportResult;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    deliveryConfigure();
    Cache::forget(HttpTransport::CIRCUIT_KEY);
    Cache::forget(ForwardEvent::AUTH_REFUSED_KEY);
});

/** A job whose queue handle reports the given attempt and expects the given release. */
function eventJobAtAttempt(int $attempt, ?int $expectRelease): ForwardEvent
{
    $handle = Mockery::mock(QueueJob::class);
    $handle->shouldReceive('attempts')->andReturn($attempt);

    if ($expectRelease === null) {
        $handle->shouldNotReceive('release');
    } else {
        $handle->shouldReceive('release')->once()->with($expectRelease);
    }

    $job = new ForwardEvent(deliveryEvent(), 'delivery-1');
    $job->setJob($handle);

    return $job;
}

it('has 4 tries and backoff of 30, 120 and 600 seconds', function () {
    $job = new ForwardEvent(deliveryEvent(), 'id');

    expect($job->tries)->toBe(4)
        ->and($job->backoff())->toBe([30, 120, 600]);
});

it('does nothing more after a delivery', function () {
    $log = deliveryRecordLog();
    $transport = deliveryFakeTransport();
    $job = eventJobAtAttempt(1, null);

    $job->handle($transport);

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['id'])->toBe('delivery-1')
        ->and($log->calls)->toBe([]);
});

it('releases with the backoff for the attempt on a 5xx or an unreachable Fulmo', function (TransportResult $result, int $attempt, int $delay) {
    $log = deliveryRecordLog();

    eventJobAtAttempt($attempt, $delay)->handle(deliveryFakeTransport(fn () => $result));

    expect($log->calls)->toBe([]);
})->with([
    '503 first attempt' => [fn () => TransportResult::response(503), 1, 30],
    '500 second attempt' => [fn () => TransportResult::response(500), 2, 120],
    'unreachable third attempt' => [fn () => TransportResult::unreachable('timeout'), 3, 600],
]);

it('releases while the circuit breaker is open', function () {
    eventJobAtAttempt(1, 30)->handle(deliveryFakeTransport(fn () => TransportResult::skipped(TransportResult::SKIPPED_CIRCUIT_OPEN)));
});

it('drops the event after the last try and logs only status and delivery id', function () {
    $log = deliveryRecordLog();

    eventJobAtAttempt(4, null)->handle(deliveryFakeTransport(fn () => TransportResult::response(503)));

    expect($log->level('warning'))->toHaveCount(1)
        ->and($log->level('warning')[0]['context'])->toBe(['status' => 503, 'webhook_id' => 'delivery-1']);
});

it('drops silently when not configured or insecure', function (string $reason) {
    $log = deliveryRecordLog();

    eventJobAtAttempt(1, null)->handle(deliveryFakeTransport(fn () => TransportResult::skipped($reason)));

    expect($log->calls)->toBe([]);
})->with([TransportResult::SKIPPED_NOT_CONFIGURED, TransportResult::SKIPPED_INSECURE]);

it('releases a 429 after at least two minutes, longer when Retry-After asks', function (string $retryAfter, int $delay) {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => $retryAfter])]);
    $job = new ForwardEvent(deliveryEvent(), 'delivery-1');
    $job->withFakeQueueInteractions();

    $job->handle(new HttpTransport);

    $job->assertReleased($delay);
})->with([
    'asks for 300' => ['300', 300],
    'asks for 30, floor applies' => ['30', 120],
    'no header, floor applies' => ['', 120],
    'wild value is capped' => ['999999', 3600],
]);

it('computes the throttled delay from an HTTP date too', function () {
    $this->freezeTime();

    expect(ForwardEvent::throttledDelay(gmdate('D, d M Y H:i:s', now()->getTimestamp() + 500).' GMT'))->toBe(500)
        ->and(ForwardEvent::throttledDelay('garbage'))->toBe(120);
});

it('logs a 401 or 403 once per day', function (int $status) {
    $log = deliveryRecordLog();
    $transport = deliveryFakeTransport(fn () => TransportResult::response($status));

    (new ForwardEvent(deliveryEvent(), 'a'))->handle($transport);
    (new ForwardEvent(deliveryEvent(), 'b'))->handle($transport);

    expect($log->level('error'))->toHaveCount(1)
        ->and($log->level('error')[0]['context'])->toBe(['status' => $status, 'webhook_id' => 'a']);

    $this->travel(25)->hours();
    (new ForwardEvent(deliveryEvent(), 'c'))->handle($transport);

    expect($log->level('error'))->toHaveCount(2);
})->with([401, 403]);

it('refuses 400, 413, 422 and 3xx for good with a warning and no release', function (int $status) {
    $log = deliveryRecordLog();

    eventJobAtAttempt(1, null)->handle(deliveryFakeTransport(fn () => TransportResult::response($status)));

    expect($log->level('warning'))->toHaveCount(1)
        ->and($log->level('warning')[0]['context'])->toBe(['status' => $status, 'webhook_id' => 'delivery-1']);
})->with([400, 413, 422, 302]);

it('never logs the event, ip, ua or the secret', function () {
    $log = deliveryRecordLog();

    foreach ([TransportResult::response(500), TransportResult::response(401), TransportResult::response(422), TransportResult::response(429), TransportResult::unreachable('connect failed')] as $result) {
        Cache::forget(ForwardEvent::AUTH_REFUSED_KEY);
        eventJobAtAttempt(4, null)->handle(deliveryFakeTransport(fn () => $result));
    }

    expect($log->calls)->not->toBeEmpty();

    foreach (deliveryForbiddenInLogs() as $forbidden) {
        expect($log->dump())->not->toContain($forbidden);
    }
});

it('uses the same delivery id on every retry through the real transport', function () {
    Http::fake(['*' => Http::sequence()->push('', 503)->push('', 200)]);
    $job = new ForwardEvent(deliveryEvent(), 'stable-id');
    $job->withFakeQueueInteractions();

    $job->handle(new HttpTransport);
    $job->handle(new HttpTransport);

    $ids = [];
    Http::assertSent(function ($request) use (&$ids) {
        $ids[] = $request->header('X-Webhook-Id')[0];

        return true;
    });

    expect($ids)->toBe(['stable-id', 'stable-id']);
});

it('honours dispatch.connection and dispatch.queue', function () {
    config(['fulmo-forwarder.dispatch.connection' => 'redis', 'fulmo-forwarder.dispatch.queue' => 'fulmo']);

    $job = new ForwardEvent(deliveryEvent(), 'id');

    expect($job->connection)->toBe('redis')
        ->and($job->queue)->toBe('fulmo');

    Queue::fake();
    ForwardEvent::dispatch(deliveryEvent(), 'id');

    Queue::assertPushedOn('fulmo', ForwardEvent::class);
});

it('uses the application default when connection and queue are null', function () {
    $job = new ForwardEvent(deliveryEvent(), 'id');

    expect($job->connection)->toBeNull()
        ->and($job->queue)->toBeNull();
});

it('runs through dispatchSync with a transport bound in the container', function () {
    $transport = deliveryFakeTransport();
    $this->app->instance(EventTransport::class, $transport);

    ForwardEvent::dispatchSync(deliveryEvent(), 'sync-id');

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['id'])->toBe('sync-id')
        ->and($transport->calls[0]['payload'])->toBe(deliveryEvent());
});
