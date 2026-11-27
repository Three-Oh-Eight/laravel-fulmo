<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;
use ThreeOhEight\Fulmo\Jobs\ForwardConsentProof;
use ThreeOhEight\Fulmo\Transport\TransportResult;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    deliveryConfigure();
    Cache::forget(ForwardConsentProof::AUTH_REFUSED_KEY);
});

it('makes one attempt', function () {
    expect((new ForwardConsentProof(['a' => 1], 'id'))->tries)->toBe(1);
});

it('passes the record and delivery id to the transport', function () {
    $transport = deliveryFakeTransport();

    (new ForwardConsentProof(['consent_source' => 'accept_all'], 'proof-1'))->handle($transport);

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0])->toBe(['payload' => ['consent_source' => 'accept_all'], 'id' => 'proof-1']);
});

it('drops silently on delivered or skipped', function (TransportResult $result) {
    $log = deliveryRecordLog();

    (new ForwardConsentProof(['a' => 1], 'id'))->handle(deliveryFakeTransport(fn () => $result));

    expect($log->calls)->toBe([]);
})->with([
    'delivered' => [fn () => TransportResult::delivered()],
    'not configured' => [fn () => TransportResult::skipped(TransportResult::SKIPPED_NOT_CONFIGURED)],
    'insecure' => [fn () => TransportResult::skipped(TransportResult::SKIPPED_INSECURE)],
    'circuit open' => [fn () => TransportResult::skipped(TransportResult::SKIPPED_CIRCUIT_OPEN)],
]);

it('logs an unreachable Fulmo as a warning with the delivery id only', function () {
    $log = deliveryRecordLog();

    (new ForwardConsentProof(['a' => 1], 'proof-1'))->handle(deliveryFakeTransport(fn () => TransportResult::unreachable('boom')));

    expect($log->level('warning'))->toHaveCount(1)
        ->and($log->level('warning')[0]['context'])->toBe(['webhook_id' => 'proof-1']);
});

it('logs a 401 or 403 once per day', function (int $status) {
    $log = deliveryRecordLog();
    $transport = deliveryFakeTransport(fn () => TransportResult::response($status));

    (new ForwardConsentProof(['a' => 1], 'a'))->handle($transport);
    (new ForwardConsentProof(['a' => 1], 'b'))->handle($transport);

    expect($log->level('error'))->toHaveCount(1);

    $this->travel(25)->hours();
    (new ForwardConsentProof(['a' => 1], 'c'))->handle($transport);

    expect($log->level('error'))->toHaveCount(2);
})->with([401, 403]);

it('logs other refusals as warnings with status and delivery id', function (int $status) {
    $log = deliveryRecordLog();

    (new ForwardConsentProof(['a' => 1], 'proof-1'))->handle(deliveryFakeTransport(fn () => TransportResult::response($status)));

    expect($log->level('warning'))->toHaveCount(1)
        ->and($log->level('warning')[0]['context'])->toBe(['status' => $status, 'webhook_id' => 'proof-1']);
})->with([400, 422, 429, 503]);

it('never logs the record, ip, ua or the secret', function () {
    $log = deliveryRecordLog();

    foreach ([TransportResult::response(500), TransportResult::response(401), TransportResult::response(422), TransportResult::unreachable('connect failed')] as $result) {
        Cache::forget(ForwardConsentProof::AUTH_REFUSED_KEY);
        (new ForwardConsentProof(deliveryEvent(), 'id'))->handle(deliveryFakeTransport(fn () => $result));
    }

    expect($log->calls)->not->toBeEmpty();

    foreach (deliveryForbiddenInLogs() as $forbidden) {
        expect($log->dump())->not->toContain($forbidden);
    }
});

it('honours dispatch.connection and dispatch.queue', function () {
    config(['fulmo-forwarder.dispatch.connection' => 'redis', 'fulmo-forwarder.dispatch.queue' => 'fulmo']);

    $job = new ForwardConsentProof(['a' => 1], 'id');

    expect($job->connection)->toBe('redis')
        ->and($job->queue)->toBe('fulmo');

    Queue::fake();
    ForwardConsentProof::dispatch(['a' => 1], 'id');

    Queue::assertPushedOn('fulmo', ForwardConsentProof::class);
});

it('runs through dispatchSync with a transport bound in the container', function () {
    $transport = deliveryFakeTransport();
    $this->app->instance(ConsentProofTransport::class, $transport);

    ForwardConsentProof::dispatchSync(['a' => 1], 'sync-id');

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['id'])->toBe('sync-id');
});
