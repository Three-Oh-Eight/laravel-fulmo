<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use ThreeOhEight\Fulmo\Models\ConsentOutbox;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations');
});

it('enqueues a row with a UUID delivery id and the payload as given', function () {
    $row = ConsentOutbox::enqueue(['consent_source' => 'accept_all', 'a' => 1]);

    expect(Str::isUuid($row->webhook_id))->toBeTrue()
        ->and($row->fresh()->payload)->toBe(['consent_source' => 'accept_all', 'a' => 1])
        ->and($row->fresh()->attempts)->toBe(0)
        ->and($row->fresh()->forwarded_at)->toBeNull()
        ->and($row->fresh()->rejected_at)->toBeNull();
});

it('gives each record its own delivery id', function () {
    $a = ConsentOutbox::enqueue(['a' => 1]);
    $b = ConsentOutbox::enqueue(['a' => 1]);

    expect($a->webhook_id)->not->toBe($b->webhook_id);
});

it('flips full() when pending rows reach consent.outbox_cap', function () {
    config(['fulmo-forwarder.consent.outbox_cap' => 2]);

    expect(ConsentOutbox::full())->toBeFalse();

    ConsentOutbox::enqueue(['a' => 1]);
    expect(ConsentOutbox::full())->toBeFalse();

    ConsentOutbox::enqueue(['a' => 2]);
    expect(ConsentOutbox::full())->toBeTrue();

    ConsentOutbox::enqueue(['a' => 3]);
    expect(ConsentOutbox::full())->toBeTrue();
});

it('does not count forwarded or rejected rows against the cap', function () {
    config(['fulmo-forwarder.consent.outbox_cap' => 2]);

    ConsentOutbox::enqueue(['a' => 1])->forceFill(['forwarded_at' => now()])->save();
    ConsentOutbox::enqueue(['a' => 2])->forceFill(['rejected_at' => now()])->save();
    ConsentOutbox::enqueue(['a' => 3]);

    expect(ConsentOutbox::full())->toBeFalse();
});

it('defaults the cap to 50000', function () {
    expect(config('fulmo-forwarder.consent.outbox_cap'))->toBe(50000);
});

it('selects pending and due rows', function () {
    $due = ConsentOutbox::enqueue(['a' => 1]);
    $later = ConsentOutbox::enqueue(['a' => 2]);
    $later->forceFill(['next_attempt_at' => now()->addMinutes(5)])->save();
    $past = ConsentOutbox::enqueue(['a' => 3]);
    $past->forceFill(['next_attempt_at' => now()->subMinute()])->save();
    ConsentOutbox::enqueue(['a' => 4])->forceFill(['forwarded_at' => now()])->save();

    expect(ConsentOutbox::query()->pending()->count())->toBe(3)
        ->and(ConsentOutbox::query()->due()->orderBy('id')->pluck('id')->all())->toBe([$due->id, $past->id]);
});
