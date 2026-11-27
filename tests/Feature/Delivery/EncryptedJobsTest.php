<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Jobs\ForwardConsentProof;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    deliveryConfigure();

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
        'queue.connections.database' => [
            'driver' => 'database',
            'connection' => 'testing',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ],
        'fulmo-forwarder.dispatch.connection' => 'database',
        'fulmo-forwarder.dispatch.queue' => 'default',
    ]);
});

/** @return array<string, mixed> */
function encryptedProofRecord(): array
{
    return ['tracker_id' => 'tracker-id-7f3a9c', 'country' => 'Ruritania', 'region' => 'Strelsau-Region'];
}

it('marks both delivery jobs as encrypted', function () {
    expect(new ForwardEvent(deliveryEvent(), 'id'))->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and(new ForwardConsentProof(encryptedProofRecord(), 'id'))->toBeInstanceOf(ShouldBeEncrypted::class);
});

it('stores a tier 0 event in the queue without the plain ip and ua', function () {
    ForwardEvent::dispatch(deliveryEvent(), 'delivery-enc');

    $payload = (string) DB::table('jobs')->value('payload');

    expect($payload)->not->toBe('')
        ->not->toContain('203.0.113.9')
        ->not->toContain('SecretBrowser')
        ->not->toContain('visitor-hash');

    $command = decrypt(json_decode($payload, true)['data']['command']);

    expect(unserialize($command)->event)->toBe(deliveryEvent());
});

it('stores a consent proof in the queue without the plain record', function () {
    ForwardConsentProof::dispatch(encryptedProofRecord(), 'proof-enc');

    $payload = (string) DB::table('jobs')->value('payload');

    expect($payload)->not->toBe('')
        ->not->toContain('tracker-id-7f3a9c')
        ->not->toContain('Ruritania')
        ->not->toContain('Strelsau-Region');
});

it('runs an encrypted event job from the queue worker', function () {
    $transport = deliveryFakeTransport();
    app()->instance(EventTransport::class, $transport);

    ForwardEvent::dispatch(deliveryEvent(), 'delivery-worker');
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['payload'])->toBe(deliveryEvent())
        ->and($transport->calls[0]['id'])->toBe('delivery-worker')
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('still runs on the sync connection, through handle() and after the response', function () {
    config(['fulmo-forwarder.dispatch.connection' => 'sync']);
    $transport = deliveryFakeTransport();
    app()->instance(EventTransport::class, $transport);
    app()->instance(ConsentProofTransport::class, $transport);

    ForwardEvent::dispatch(deliveryEvent(), 'via-sync');
    app()->call([new ForwardEvent(deliveryEvent(), 'via-handle'), 'handle']);
    ForwardConsentProof::dispatchAfterResponse(encryptedProofRecord(), 'via-after-response');

    expect(array_column($transport->calls, 'id'))->toBe(['via-sync', 'via-handle']);

    app()->terminate();

    expect(array_column($transport->calls, 'id'))->toBe(['via-sync', 'via-handle', 'via-after-response']);
});
