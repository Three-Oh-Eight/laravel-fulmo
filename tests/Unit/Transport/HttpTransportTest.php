<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ThreeOhEight\Fulmo\Recording\Recording;
use ThreeOhEight\Fulmo\Transport\HttpTransport;
use ThreeOhEight\Fulmo\Transport\TransportResult;

const TRANSPORT_URL = 'https://fulmo.example.com';

const TRANSPORT_SECRET = 'transport-secret-0123456789';

beforeEach(function () {
    config([
        'fulmo-forwarder.transport.url' => TRANSPORT_URL,
        'fulmo-forwarder.transport.source_id' => 'example-site',
        'fulmo-forwarder.transport.secret' => TRANSPORT_SECRET,
    ]);
    Cache::forget(HttpTransport::CIRCUIT_KEY);
});

/**
 * @return array<string, mixed>
 */
function transportEvent(): array
{
    return ['n' => 'pageview', 'u' => 'https://example.com/a/b', 'ip' => '203.0.113.9', 'ua' => 'UA'];
}

it('posts one signed event to the analytics webhook', function () {
    Http::fake();
    $this->freezeTime();

    (new HttpTransport)->send(transportEvent(), 'delivery-1');

    Http::assertSent(function (Request $request) {
        $body = $request->body();
        $timestamp = $request->header('X-Webhook-Timestamp')[0];

        return $request->url() === TRANSPORT_URL.'/webhook/analytics'
            && $request->method() === 'POST'
            && $body === json_encode(['events' => [transportEvent()]], JSON_UNESCAPED_SLASHES)
            && count(json_decode($body, true)['events']) === 1
            && $request->header('X-Consent-Source') === ['example-site']
            && $request->header('X-Webhook-Id') === ['delivery-1']
            && $timestamp === (string) now()->getTimestamp()
            && $request->header('X-Webhook-Signature') === ['sha256='.hash_hmac('sha256', $timestamp.'.'.$body, TRANSPORT_SECRET)];
    });
});

it('treats a 200 as delivered', function () {
    Http::fake(['*' => Http::response(['processed' => 1], 200)]);

    expect((new HttpTransport)->send(transportEvent(), 'id')->isDelivered())->toBeTrue();
});

it('posts a consent proof to the consent webhook, signed over the exact bytes', function () {
    Http::fake(['*' => Http::response('', 200)]);

    $result = (new HttpTransport)->sendProof(['consent_source' => 'accept_all'], 'proof-1');

    expect($result->isDelivered())->toBeTrue();

    Http::assertSent(function (Request $request) {
        $timestamp = $request->header('X-Webhook-Timestamp')[0];

        return $request->url() === TRANSPORT_URL.'/webhook/consent'
            && $request->body() === '{"events":[{"consent_source":"accept_all"}]}'
            && $request->header('X-Webhook-Signature') === ['sha256='.hash_hmac('sha256', $timestamp.'.'.$request->body(), TRANSPORT_SECRET)];
    });
});

it('reuses the same X-Webhook-Id on a retry', function () {
    Http::fake(['*' => Http::sequence()->push('', 500)->push('', 200)]);
    $transport = new HttpTransport;

    $first = $transport->send(transportEvent(), 'same-id');
    $second = $transport->send(transportEvent(), 'same-id');

    expect($first->isServerError())->toBeTrue()
        ->and($second->isDelivered())->toBeTrue();

    $ids = [];
    Http::assertSentCount(2);
    Http::assertSent(function (Request $request) use (&$ids) {
        $ids[] = $request->header('X-Webhook-Id')[0];

        return true;
    });

    expect(array_unique($ids))->toBe(['same-id']);
});

it('carries a 429 Retry-After header and a status through', function () {
    Http::fake(['*' => Http::response('slow down', 429, ['Retry-After' => '300'])]);

    $result = (new HttpTransport)->send(transportEvent(), 'id');

    expect($result->isThrottled())->toBeTrue()
        ->and($result->retryAfter)->toBe('300');
});

it('does not follow redirects', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'https://elsewhere.example.org'])]);

    $result = (new HttpTransport)->send(transportEvent(), 'id');

    expect($result->status)->toBe(302)
        ->and($result->isDelivered())->toBeFalse();
    Http::assertSentCount(1);
});

it('takes the timeouts from config', function () {
    $options = [];
    Http::fake(function ($request, array $guzzleOptions) use (&$options) {
        $options = $guzzleOptions;

        return Http::response('', 200);
    });

    (new HttpTransport)->send(transportEvent(), 'id');

    expect(config('fulmo-forwarder.transport.timeout'))->toBe(3)
        ->and(config('fulmo-forwarder.transport.connect_timeout'))->toBe(2)
        ->and($options['timeout'])->toEqual(3)
        ->and($options['connect_timeout'])->toEqual(2);

    config(['fulmo-forwarder.transport.timeout' => 7, 'fulmo-forwarder.transport.connect_timeout' => 5]);

    (new HttpTransport)->send(transportEvent(), 'id');

    expect($options['timeout'])->toEqual(7)
        ->and($options['connect_timeout'])->toEqual(5);
});

it('opens the circuit breaker after a connection failure and skips without an HTTP call', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        throw new ConnectionException('cURL error 28: timed out');
    });
    $transport = new HttpTransport;

    $first = $transport->send(transportEvent(), 'id');

    expect($first->isUnreachable())->toBeTrue()
        ->and($transport->tripped())->toBeTrue();

    $second = $transport->send(transportEvent(), 'id');
    $proof = $transport->sendProof(['a' => 1], 'id');

    expect($second->isSkipped())->toBeTrue()
        ->and($second->skipped)->toBe(TransportResult::SKIPPED_CIRCUIT_OPEN)
        ->and($proof->skipped)->toBe(TransportResult::SKIPPED_CIRCUIT_OPEN)
        ->and($calls)->toBe(1);
});

it('keeps the circuit open for 60 seconds and sends again after that', function () {
    $down = true;
    Http::fake(function () use (&$down) {
        if ($down) {
            throw new ConnectionException('refused');
        }

        return Http::response('', 200);
    });
    $transport = new HttpTransport;
    $transport->send(transportEvent(), 'id');

    $this->travel(59)->seconds();
    expect($transport->tripped())->toBeTrue();

    $this->travel(2)->seconds();
    expect($transport->tripped())->toBeFalse();

    $down = false;

    expect($transport->send(transportEvent(), 'id')->isDelivered())->toBeTrue();
});

it('opens only the recording\'s own circuit on a recording connection failure', function () {
    Http::fake(fn () => throw new ConnectionException('refused'));
    $transport = new HttpTransport;

    $result = $transport->sendRecording(Recording::Forms, ['endpoint' => '/fa'], 'id');

    expect($result->isUnreachable())->toBeTrue()
        ->and(Cache::has(HttpTransport::CIRCUIT_KEY))->toBeFalse()
        ->and($transport->tripped())->toBeFalse()
        ->and(Cache::has('fulmo-forwarder:circuit-open:fa'))->toBeTrue();

    Cache::forget('fulmo-forwarder:circuit-open:fa');
});

it('keeps recordings flowing while the events circuit is open', function () {
    Http::fake(['*' => Http::response('', 200)]);
    Cache::put(HttpTransport::CIRCUIT_KEY, true, 60);

    $result = (new HttpTransport)->sendRecording(Recording::Replay, ['endpoint' => '/sr'], 'id');

    expect($result->isDelivered())->toBeTrue()
        ->and(Cache::has(HttpTransport::CIRCUIT_KEY))->toBeTrue();

    Http::assertSentCount(1);
});

it('does not open the circuit on an HTTP error status', function () {
    Http::fake(['*' => Http::response('', 500)]);
    $transport = new HttpTransport;

    $transport->send(transportEvent(), 'id');

    expect($transport->tripped())->toBeFalse();
});

it('skips without an HTTP call when not configured', function (string $key) {
    config(['fulmo-forwarder.transport.'.$key => '']);
    Http::fake();

    $event = (new HttpTransport)->send(transportEvent(), 'id');
    $proof = (new HttpTransport)->sendProof(['a' => 1], 'id');

    expect($event->skipped)->toBe(TransportResult::SKIPPED_NOT_CONFIGURED)
        ->and($proof->skipped)->toBe(TransportResult::SKIPPED_NOT_CONFIGURED);
    Http::assertNothingSent();
})->with(['url', 'source_id', 'secret']);

it('skips a non-https url outside local and testing', function () {
    $this->app['env'] = 'production';
    config(['fulmo-forwarder.transport.url' => 'http://fulmo.example.com']);
    Http::fake();

    $result = (new HttpTransport)->send(transportEvent(), 'id');

    expect($result->skipped)->toBe(TransportResult::SKIPPED_INSECURE);
    Http::assertNothingSent();
});

it('allows plain http in the testing environment', function () {
    config(['fulmo-forwarder.transport.url' => 'http://fulmo.example.com']);
    Http::fake(['*' => Http::response('', 200)]);

    expect((new HttpTransport)->send(transportEvent(), 'id')->isDelivered())->toBeTrue();
});

it('tolerates a trailing slash on the url', function () {
    config(['fulmo-forwarder.transport.url' => TRANSPORT_URL.'/']);
    Http::fake(['*' => Http::response('', 200)]);

    (new HttpTransport)->send(transportEvent(), 'id');

    Http::assertSent(fn (Request $request) => $request->url() === TRANSPORT_URL.'/webhook/analytics');
});
