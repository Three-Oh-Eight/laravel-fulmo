<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ThreeOhEight\Fulmo\Console\ForwardConsentProofs;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;
use ThreeOhEight\Fulmo\Models\ConsentOutbox;
use ThreeOhEight\Fulmo\Transport\HttpTransport;
use ThreeOhEight\Fulmo\Transport\TransportResult;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations');
    deliveryConfigure();
    Cache::forget(HttpTransport::CIRCUIT_KEY);
    Cache::forget(ForwardConsentProofs::AUTH_REFUSED_KEY);
    Cache::forget(ForwardConsentProofs::INSECURE_KEY);

    // Registered here so the tests do not depend on the provider's wiring.
    Artisan::registerCommand($this->app->make(ForwardConsentProofs::class));
});

/** The name the class declares, so the tests follow the rename. */
function forwardCommandName(): string
{
    return (new ForwardConsentProofs)->getName();
}

/**
 * @param  array<string, mixed>  $payload
 */
function outboxRow(array $payload = []): ConsentOutbox
{
    return ConsentOutbox::enqueue($payload + ['consent_source' => 'accept_all', 'user_agent' => null]);
}

function bindProofTransport(?Closure $responder = null): DeliveryFakeTransport
{
    $transport = deliveryFakeTransport($responder);
    app()->instance(ConsentProofTransport::class, $transport);

    return $transport;
}

it('is named fulmo:forward-consent', function () {
    expect(forwardCommandName())->toBe('fulmo:forward-consent');
});

it('drains pending rows through the transport with the row uuid as delivery id', function () {
    $rows = collect([outboxRow(), outboxRow(), outboxRow()]);
    $transport = bindProofTransport();

    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($transport->calls)->toHaveCount(3)
        ->and(array_column($transport->calls, 'id'))->toBe($rows->pluck('webhook_id')->all());

    foreach ($rows as $row) {
        $fresh = $row->fresh();
        expect($fresh->forwarded_at)->not->toBeNull()
            ->and($fresh->attempts)->toBe(1)
            ->and($fresh->last_status)->toBe(200)
            ->and($fresh->next_attempt_at)->toBeNull();
    }
});

it('sends the stored payload unchanged', function () {
    outboxRow(['tracker_id' => 'ab12cd34']);
    $transport = bindProofTransport();

    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($transport->calls[0]['payload'])->toMatchArray(['tracker_id' => 'ab12cd34', 'consent_source' => 'accept_all']);
});

it('skips rows that are forwarded, rejected or not yet due', function () {
    outboxRow()->forceFill(['forwarded_at' => now()])->save();
    outboxRow()->forceFill(['rejected_at' => now()])->save();
    outboxRow()->forceFill(['next_attempt_at' => now()->addMinutes(10)])->save();
    $transport = bindProofTransport();

    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($transport->calls)->toBe([]);
});

it('stops after one batch when the time budget is spent', function () {
    config(['fulmo-forwarder.consent.batch' => 2, 'fulmo-forwarder.consent.run_seconds' => 0]);
    foreach (range(1, 5) as $i) {
        outboxRow();
    }
    $transport = bindProofTransport();

    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($transport->calls)->toHaveCount(2)
        ->and(ConsentOutbox::query()->pending()->count())->toBe(3);
});

it('keeps taking batches until nothing is due', function () {
    config(['fulmo-forwarder.consent.batch' => 2, 'fulmo-forwarder.consent.run_seconds' => 45]);
    foreach (range(1, 5) as $i) {
        outboxRow();
    }
    $transport = bindProofTransport();

    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($transport->calls)->toHaveCount(5)
        ->and(ConsentOutbox::query()->pending()->count())->toBe(0);
});

it('stops and leaves rows untouched when the transport skips', function (string $reason) {
    $rows = [outboxRow(), outboxRow()];
    $transport = bindProofTransport(fn () => TransportResult::skipped($reason));
    deliveryRecordLog();

    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($transport->calls)->toHaveCount(1);

    foreach ($rows as $row) {
        $fresh = $row->fresh();
        expect($fresh->attempts)->toBe(0)
            ->and($fresh->next_attempt_at)->toBeNull()
            ->and($fresh->forwarded_at)->toBeNull()
            ->and($fresh->last_status)->toBeNull();
    }
})->with([
    TransportResult::SKIPPED_NOT_CONFIGURED,
    TransportResult::SKIPPED_INSECURE,
    TransportResult::SKIPPED_CIRCUIT_OPEN,
]);

it('warns about an insecure url once a day', function () {
    outboxRow();
    bindProofTransport(fn () => TransportResult::skipped(TransportResult::SKIPPED_INSECURE));
    $log = deliveryRecordLog();

    $this->artisan(forwardCommandName())->assertSuccessful();
    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($log->level('warning'))->toHaveCount(1);
});

it('leaves rows waiting with the real transport while the circuit is open', function () {
    $row = outboxRow();
    Http::fake();
    Cache::put(HttpTransport::CIRCUIT_KEY, true, 60);
    $this->app->bind(ConsentProofTransport::class, HttpTransport::class);

    $this->artisan(forwardCommandName())->assertSuccessful();

    Http::assertNothingSent();
    expect($row->fresh()->attempts)->toBe(0);
});

it('leaves rows waiting with the real transport when not configured', function () {
    config(['fulmo-forwarder.transport.secret' => '']);
    $row = outboxRow();
    Http::fake();
    $this->app->bind(ConsentProofTransport::class, HttpTransport::class);

    $this->artisan(forwardCommandName())->assertSuccessful();

    Http::assertNothingSent();
    expect($row->fresh()->forwarded_at)->toBeNull();
});

it('delivers through the real transport as a signed consent webhook', function () {
    $row = outboxRow();
    Http::fake(['*' => Http::response('', 200)]);
    $this->app->bind(ConsentProofTransport::class, HttpTransport::class);

    $this->artisan(forwardCommandName())->assertSuccessful();

    Http::assertSent(fn ($request) => $request->url() === DELIVERY_URL.'/webhook/consent'
        && $request->header('X-Webhook-Id') === [$row->webhook_id]);
    expect($row->fresh()->forwarded_at)->not->toBeNull();
});

it('backs off and halts the run when Fulmo is unreachable', function () {
    $first = outboxRow();
    $second = outboxRow();
    $transport = bindProofTransport(fn () => TransportResult::unreachable('timeout'));

    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($transport->calls)->toHaveCount(1)
        ->and($first->fresh()->attempts)->toBe(1)
        ->and($first->fresh()->next_attempt_at)->not->toBeNull()
        ->and($first->fresh()->last_error)->toBe('timeout')
        ->and($second->fresh()->attempts)->toBe(0);
});

it('halts on 429 and 5xx and retries the row later', function (int $status) {
    $first = outboxRow();
    outboxRow();
    $transport = bindProofTransport(fn () => TransportResult::response($status));

    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($transport->calls)->toHaveCount(1)
        ->and($first->fresh()->last_status)->toBe($status)
        ->and($first->fresh()->rejected_at)->toBeNull()
        ->and($first->fresh()->next_attempt_at)->not->toBeNull();
})->with([429, 500, 503]);

it('refuses 400, 413 and 422 for good', function (int $status) {
    $row = outboxRow();
    $log = deliveryRecordLog();
    bindProofTransport(fn () => TransportResult::response($status, '', 'bad body'));

    $this->artisan(forwardCommandName())->assertSuccessful();

    $fresh = $row->fresh();
    expect($fresh->rejected_at)->not->toBeNull()
        ->and($fresh->forwarded_at)->toBeNull()
        ->and($fresh->last_status)->toBe($status)
        ->and($log->level('error'))->toHaveCount(1)
        ->and($log->level('error')[0]['context'])->toBe(['status' => $status, 'webhook_id' => $row->webhook_id]);
})->with([400, 413, 422]);

it('retries a 401 or 403 and logs it once a day', function (int $status) {
    $rows = [outboxRow(), outboxRow()];
    $log = deliveryRecordLog();
    $transport = bindProofTransport(fn () => TransportResult::response($status));

    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($transport->calls)->toHaveCount(2)
        ->and($log->level('error'))->toHaveCount(1)
        ->and($rows[0]->fresh()->next_attempt_at)->not->toBeNull()
        ->and($rows[0]->fresh()->rejected_at)->toBeNull();

    ConsentOutbox::query()->update(['next_attempt_at' => null]);
    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($log->level('error'))->toHaveCount(1);
})->with([401, 403]);

it('backs off exponentially from one minute up to six hours', function () {
    expect(ForwardConsentProofs::backoffMinutes(1))->toBe(1)
        ->and(ForwardConsentProofs::backoffMinutes(2))->toBe(2)
        ->and(ForwardConsentProofs::backoffMinutes(3))->toBe(4)
        ->and(ForwardConsentProofs::backoffMinutes(9))->toBe(256)
        ->and(ForwardConsentProofs::backoffMinutes(10))->toBe(360)
        ->and(ForwardConsentProofs::backoffMinutes(50))->toBe(360);
});

it('retries a row whose transport throws', function () {
    $row = outboxRow();
    bindProofTransport(fn () => throw new RuntimeException('transport blew up'));

    // report() goes to the log channel; swap it so nothing leaks to disk.
    deliveryRecordLog();

    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($row->fresh()->attempts)->toBe(1)
        ->and($row->fresh()->last_error)->toBe('transport blew up');
});

it('never logs the payload, ip, ua or the secret', function () {
    outboxRow(deliveryEvent());
    $log = deliveryRecordLog();
    bindProofTransport(fn () => TransportResult::response(422, '', 'bad'));

    $this->artisan(forwardCommandName())->assertSuccessful();

    expect($log->calls)->not->toBeEmpty();

    foreach (deliveryForbiddenInLogs() as $forbidden) {
        expect($log->dump())->not->toContain($forbidden);
    }
});
