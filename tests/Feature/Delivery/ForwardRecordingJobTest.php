<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Contracts\RecordingTransport;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;
use ThreeOhEight\Fulmo\Jobs\ForwardRecording;
use ThreeOhEight\Fulmo\Recording\Recording;
use ThreeOhEight\Fulmo\Transport\HttpTransport;
use ThreeOhEight\Fulmo\Transport\TransportResult;
use ThreeOhEight\Fulmo\Transport\WebhookSigner;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    deliveryConfigure();
    Cache::forget(HttpTransport::CIRCUIT_KEY);

    foreach (Recording::cases() as $recording) {
        Cache::forget($recording->circuitKey());
    }

    Cache::forget(ForwardRecording::AUTH_REFUSED_KEY);
    Cache::forget(ForwardEvent::AUTH_REFUSED_KEY);
});

/** A recording transport double; the responder gets the recording, envelope and id. */
final class RecordingFakeTransport implements RecordingTransport
{
    /** @var list<array{recording: Recording, envelope: array<string, mixed>, id: string}> */
    public array $calls = [];

    /**
     * @param  Closure(): TransportResult  $responder
     */
    public function __construct(private Closure $responder) {}

    public function sendRecording(Recording $recording, array $envelope, string $deliveryId): TransportResult
    {
        $this->calls[] = ['recording' => $recording, 'envelope' => $envelope, 'id' => $deliveryId];

        return ($this->responder)();
    }
}

function recordingFakeTransport(?Closure $responder = null): RecordingFakeTransport
{
    return new RecordingFakeTransport($responder ?? fn (): TransportResult => TransportResult::delivered());
}

it('posts accented and emoji text unescaped, byte for byte as signed', function () {
    Http::fake(['*' => Http::response('', 200)]);
    $envelope = ['endpoint' => '/hm', 's' => 'example.com', 'events' => [['type' => 'click', 'text' => 'café ü 🎉/x']]];

    (new ForwardRecording(Recording::Heatmap, $envelope, 'id-1'))->handle(app(HttpTransport::class));

    Http::assertSent(function (HttpRequest $request) use ($envelope): bool {
        $body = $request->body();

        return str_contains($body, 'café ü 🎉/x')
            && ! str_contains($body, '\u')
            && $body === HttpTransport::recordingBody($envelope)
            && strlen($body) === strlen('{"events":['.json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).']}');
    });
});

it('treats a payload that inflates past 4 MiB as unreadable', function () {
    $job = new ForwardRecording(Recording::Replay, ['events' => [['text' => str_repeat('a', 5 * 1024 * 1024)]]], 'id-2');

    expect($job->envelope())->toBe([]);
});

/**
 * An envelope with page content that must never reach a log line or sit in
 * plaintext in the queue.
 *
 * @return array<string, mixed>
 */
function recordingEnvelope(): array
{
    return [
        'endpoint' => '/sr',
        's' => 'example.com',
        'session_id' => 'sr_abc123_def456',
        'chunk_index' => 3,
        'events' => array_fill(0, 40, ['type' => 3, 'data' => ['text' => 'private-page-content']]),
        'consent_flags' => ['v' => 3, 'a' => 1, 'rec' => 1],
    ];
}

function recordingJobAtAttempt(int $attempt, ?int $expectRelease): ForwardRecording
{
    $handle = Mockery::mock(QueueJob::class);
    $handle->shouldReceive('attempts')->andReturn($attempt);

    if ($expectRelease === null) {
        $handle->shouldNotReceive('release');
    } else {
        $handle->shouldReceive('release')->once()->with($expectRelease);
    }

    $job = new ForwardRecording(Recording::Replay, recordingEnvelope(), 'rec-1');
    $job->setJob($handle);

    return $job;
}

it('carries config key, paths, file, limiter and body limit per feature', function (Recording $recording, string $key, string $webhook, string $file, int $limit) {
    expect($recording->configKey())->toBe($key)
        ->and($recording->routePath())->toBe($recording->value)
        ->and($recording->endpoint())->toBe('/'.$recording->value)
        ->and($recording->webhookPath())->toBe($webhook)
        ->and($recording->scriptFile())->toBe($file)
        ->and($recording->limiter())->toBe('fulmo-'.$key)
        ->and($recording->defaultMaxBodyBytes())->toBe($limit);
})->with([
    'heatmap' => [Recording::Heatmap, 'heatmap', '/webhook/heatmap', 'fulmo-heatmap.min.js', 65_536],
    'forms' => [Recording::Forms, 'forms', '/webhook/forms', 'fulmo-forms.min.js', 65_536],
    'replay' => [Recording::Replay, 'replay', '/webhook/sessions', 'fulmo-replay.min.js', 1_000_000],
]);

it('has the retry rules of ForwardEvent and is encrypted', function () {
    $job = new ForwardRecording(Recording::Heatmap, recordingEnvelope(), 'id');

    expect($job)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($job->tries)->toBe(4)
        ->and($job->backoff())->toBe([30, 120, 600])
        ->and(ForwardRecording::throttledDelay('30'))->toBe(120);
});

it('holds the envelope deflated and gives it back unchanged', function () {
    $job = new ForwardRecording(Recording::Replay, recordingEnvelope(), 'id');

    expect(gzinflate($job->payload))->toBe(json_encode(recordingEnvelope(), JSON_UNESCAPED_SLASHES))
        ->and(strlen($job->payload))->toBeLessThan(strlen((string) json_encode(recordingEnvelope())))
        ->and($job->envelope())->toBe(recordingEnvelope());
});

it('delivers the envelope with its recording and delivery id', function () {
    $log = deliveryRecordLog();
    $transport = recordingFakeTransport();

    recordingJobAtAttempt(1, null)->handle($transport);

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['recording'])->toBe(Recording::Replay)
        ->and($transport->calls[0]['envelope'])->toBe(recordingEnvelope())
        ->and($transport->calls[0]['id'])->toBe('rec-1')
        ->and($log->calls)->toBe([]);
});

it('releases with the backoff on a 5xx, an unreachable Fulmo or an open circuit', function (TransportResult $result, int $attempt, int $delay) {
    recordingJobAtAttempt($attempt, $delay)->handle(recordingFakeTransport(fn () => $result));
})->with([
    '503 first attempt' => [fn () => TransportResult::response(503), 1, 30],
    'unreachable second attempt' => [fn () => TransportResult::unreachable('timeout'), 2, 120],
    'circuit open third attempt' => [fn () => TransportResult::skipped(TransportResult::SKIPPED_CIRCUIT_OPEN), 3, 600],
]);

it('drops after the last try and logs only status and delivery id', function () {
    $log = deliveryRecordLog();

    recordingJobAtAttempt(4, null)->handle(recordingFakeTransport(fn () => TransportResult::response(503)));

    expect($log->level('warning'))->toHaveCount(1)
        ->and($log->level('warning')[0]['message'])->toBe('Fulmo recording dropped after retries.')
        ->and($log->level('warning')[0]['context'])->toBe(['status' => 503, 'webhook_id' => 'rec-1']);
});

it('logs a 401 once per day under its own key and refuses 413 with a warning', function () {
    $log = deliveryRecordLog();
    $refused = recordingFakeTransport(fn () => TransportResult::response(401));

    (new ForwardRecording(Recording::Forms, recordingEnvelope(), 'a'))->handle($refused);
    (new ForwardRecording(Recording::Forms, recordingEnvelope(), 'b'))->handle($refused);
    recordingJobAtAttempt(1, null)->handle(recordingFakeTransport(fn () => TransportResult::response(413)));

    expect($log->level('error'))->toHaveCount(1)
        ->and($log->level('error')[0]['context'])->toBe(['status' => 401, 'webhook_id' => 'a'])
        ->and(Cache::has(ForwardEvent::AUTH_REFUSED_KEY))->toBeFalse()
        ->and($log->level('warning'))->toHaveCount(1)
        ->and($log->level('warning')[0]['context'])->toBe(['status' => 413, 'webhook_id' => 'rec-1']);
});

it('never logs the envelope or the secret', function () {
    $log = deliveryRecordLog();

    foreach ([TransportResult::response(500), TransportResult::response(401), TransportResult::response(422), TransportResult::response(429), TransportResult::unreachable('connect failed')] as $result) {
        Cache::forget(ForwardRecording::AUTH_REFUSED_KEY);
        recordingJobAtAttempt(4, null)->handle(recordingFakeTransport(fn () => $result));
    }

    expect($log->calls)->not->toBeEmpty()
        ->and($log->dump())->not->toContain('private-page-content')
        ->not->toContain('sr_abc123_def456')
        ->not->toContain(DELIVERY_SECRET);
});

it('posts signed {"events":[E]} to the feature webhook with a stable delivery id', function (Recording $recording, string $path) {
    Http::fake(['*' => Http::sequence()->push('', 503)->push('', 200)]);
    $job = new ForwardRecording($recording, recordingEnvelope(), 'stable-rec');
    $job->withFakeQueueInteractions();

    $job->handle(new HttpTransport);
    $job->handle(new HttpTransport);

    $requests = [];
    Http::assertSent(function (HttpRequest $request) use (&$requests) {
        $requests[] = $request;

        return true;
    });

    expect($requests)->toHaveCount(2);

    foreach ($requests as $request) {
        expect($request->url())->toBe(DELIVERY_URL.$path)
            ->and($request->body())->toBe(HttpTransport::body(recordingEnvelope()))
            ->and($request->header('X-Webhook-Id')[0])->toBe('stable-rec')
            ->and($request->header('X-Consent-Source')[0])->toBe(DELIVERY_SOURCE)
            ->and($request->header('X-Webhook-Signature'))->toBe(
                [WebhookSigner::fromConfig()->headers($request->body(), 'stable-rec')['X-Webhook-Signature']]
            );
    }
})->with([
    'heatmap' => [Recording::Heatmap, '/webhook/heatmap'],
    'forms' => [Recording::Forms, '/webhook/forms'],
    'replay' => [Recording::Replay, '/webhook/sessions'],
]);

it('keeps the circuit breaker of recordings apart from tracker events and from each other', function () {
    $down = true;
    Http::fake(function () use (&$down) {
        if ($down) {
            throw new ConnectionException('down');
        }

        return Http::response('', 200);
    });

    expect((new HttpTransport)->sendRecording(Recording::Replay, recordingEnvelope(), 'r')->isUnreachable())->toBeTrue()
        ->and(Cache::has(HttpTransport::CIRCUIT_KEY))->toBeFalse()
        ->and(Cache::has(Recording::Replay->circuitKey()))->toBeTrue()
        ->and(Cache::has(Recording::Heatmap->circuitKey()))->toBeFalse();

    $down = false;

    expect((new HttpTransport)->send(deliveryEvent(), 'e')->isDelivered())->toBeTrue()
        ->and((new HttpTransport)->sendRecording(Recording::Heatmap, recordingEnvelope(), 'h')->isDelivered())->toBeTrue()
        ->and((new HttpTransport)->sendRecording(Recording::Replay, recordingEnvelope(), 'r2')->skipped)->toBe(TransportResult::SKIPPED_CIRCUIT_OPEN);

    Cache::forget(Recording::Replay->circuitKey());
});

it('keys the breaker per recording kind', function () {
    expect(Recording::Heatmap->circuitKey())->toBe('fulmo-forwarder:circuit-open:hm')
        ->and(Recording::Forms->circuitKey())->toBe('fulmo-forwarder:circuit-open:fa')
        ->and(Recording::Replay->circuitKey())->toBe('fulmo-forwarder:circuit-open:sr');
});

it('posts recordings with a 15 second timeout, events with the transport timeout', function () {
    $timeouts = [];
    Http::fake(function ($request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];

        return Http::response('', 200);
    });

    (new HttpTransport)->sendRecording(Recording::Replay, recordingEnvelope(), 'r');
    (new HttpTransport)->send(deliveryEvent(), 'e');

    expect($timeouts[0])->toEqual(15)
        ->and($timeouts[1])->toEqual(3);

    config(['fulmo-forwarder.transport.recording_timeout' => 20]);
    (new HttpTransport)->sendRecording(Recording::Replay, recordingEnvelope(), 'r');

    expect($timeouts[2])->toEqual(20);
});

it('defaults the timeout to 15 seconds when an older published config lacks the key', function () {
    config(['fulmo-forwarder.transport' => collect(config('fulmo-forwarder.transport'))->except('recording_timeout')->all()]);
    $timeout = null;
    Http::fake(function ($request, array $options) use (&$timeout) {
        $timeout = $options['timeout'];

        return Http::response('', 200);
    });

    (new HttpTransport)->sendRecording(Recording::Heatmap, recordingEnvelope(), 'r');

    expect($timeout)->toEqual(15);
});

it('does not release a sync job on a 503 and logs a throttled warning', function () {
    $log = deliveryRecordLog();
    Cache::forget('fulmo-forwarder:sync-retry-logged');
    $job = new ForwardRecording(Recording::Replay, recordingEnvelope(), 'sync-1');
    $job->setJob($sync = new SyncJob(app(), '{}', 'sync', 'default'));

    $job->handle(recordingFakeTransport(fn () => TransportResult::response(503)));
    $job->handle(recordingFakeTransport(fn () => TransportResult::response(503)));

    expect($sync->isReleased())->toBeFalse()
        ->and($log->level('warning'))->toHaveCount(1)
        ->and($log->level('warning')[0]['context'])->toBe(['status' => 503, 'webhook_id' => 'sync-1'])
        ->and($log->dump())->not->toContain('private-page-content');

    $this->travel(61)->seconds();
    $job->handle(recordingFakeTransport(fn () => TransportResult::response(503)));

    expect($log->level('warning'))->toHaveCount(2);
});

it('releases a 429 after at least two minutes, longer when Retry-After asks', function () {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => '300'])]);
    $job = new ForwardRecording(Recording::Heatmap, recordingEnvelope(), 'r');
    $job->withFakeQueueInteractions();

    $job->handle(new HttpTransport);

    $job->assertReleased(300);
});

it('honours dispatch.connection and dispatch.queue', function () {
    config(['fulmo-forwarder.dispatch.connection' => 'redis', 'fulmo-forwarder.dispatch.queue' => 'fulmo']);

    $job = new ForwardRecording(Recording::Forms, recordingEnvelope(), 'id');

    expect($job->connection)->toBe('redis')
        ->and($job->queue)->toBe('fulmo');

    Queue::fake();
    ForwardRecording::dispatch(Recording::Forms, recordingEnvelope(), 'id');

    Queue::assertPushedOn('fulmo', ForwardRecording::class);
});

it('resolves the HTTP transport by default and keeps it when only events are swapped', function () {
    expect(app(RecordingTransport::class))->toBe(app(HttpTransport::class));

    $events = deliveryFakeTransport();
    Fulmo::transportUsing(fn (): EventTransport => $events);

    expect(app(EventTransport::class))->toBe($events)
        ->and(app(RecordingTransport::class))->toBeInstanceOf(HttpTransport::class);

    $recordings = recordingFakeTransport();
    Fulmo::transportUsing(recordings: fn (): RecordingTransport => $recordings);

    expect(app(RecordingTransport::class))->toBe($recordings)
        ->and(app(EventTransport::class))->toBe($events);
});

it('runs through dispatchSync with a transport bound in the container', function () {
    $transport = recordingFakeTransport();
    $this->app->instance(RecordingTransport::class, $transport);

    ForwardRecording::dispatchSync(Recording::Heatmap, recordingEnvelope(), 'sync-rec');

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['id'])->toBe('sync-rec')
        ->and($transport->calls[0]['envelope'])->toBe(recordingEnvelope());
});

it('sits encrypted in the queue and runs from the queue worker', function () {
    Schema::create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    config([
        'queue.connections.database' => ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
        'fulmo-forwarder.dispatch.connection' => 'database',
        'fulmo-forwarder.dispatch.queue' => 'default',
    ]);

    $transport = recordingFakeTransport();
    app()->instance(RecordingTransport::class, $transport);

    ForwardRecording::dispatch(Recording::Replay, recordingEnvelope(), 'rec-worker');

    $payload = (string) DB::table('jobs')->value('payload');

    expect($payload)->not->toBe('')
        ->not->toContain('private-page-content')
        ->not->toContain('sr_abc123_def456');

    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['recording'])->toBe(Recording::Replay)
        ->and($transport->calls[0]['envelope'])->toBe(recordingEnvelope())
        ->and($transport->calls[0]['id'])->toBe('rec-worker')
        ->and(DB::table('jobs')->count())->toBe(0);
});
