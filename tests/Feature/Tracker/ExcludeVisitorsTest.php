<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Queue;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;
use ThreeOhEight\Fulmo\Jobs\ForwardRecording;

require_once __DIR__.'/recording-helpers.php';
require_once __DIR__.'/../App/helpers.php';
require_once __DIR__.'/../Consent/helpers.php';

/*
| Excluded visitors (Fulmo::excludeUsing(), exclude.resolver): no loader, so
| no track.js, perf or recording scripts, while the consent bundle stays; the
| beacon, app and recording POSTs answer 204 and forward nothing.
*/

/** Every tracker feature on, the bundled track.js, the consent side on. */
const EXCLUDE_ALL_ON = [
    'fulmo-forwarder.enabled' => true,
    'fulmo-forwarder.site' => TRACKER_SITE,
    'fulmo-forwarder.script_url' => null,
    'fulmo-forwarder.consent.enabled' => true,
    'fulmo-forwarder.performance.enabled' => true,
    'fulmo-forwarder.heatmap.enabled' => true,
    'fulmo-forwarder.forms.enabled' => true,
    'fulmo-forwarder.replay.enabled' => true,
];

/** The header that marks a request as staff in these tests. */
const EXCLUDE_STAFF_HEADER = 'X-Staff';

/** @param  array<string, mixed>  $config */
function excludeRender(array $config = []): string
{
    config([...EXCLUDE_ALL_ON, ...$config]);

    return Blade::render('<x-fulmo::scripts />');
}

/** Exclude every request that carries X-Staff: 1. */
function excludeStaff(): void
{
    Fulmo::excludeUsing(fn (Request $request): bool => $request->headers->get(EXCLUDE_STAFF_HEADER) === '1');
}

/** An invokable resolver as an app would name it in exclude.resolver. */
final class ExcludeVisitorsEveryone
{
    public function __invoke(Request $request): bool
    {
        return true;
    }
}

afterEach(function () {
    TrustProxies::flushState();
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

it('renders no loader, track.js, perf or recording script for an excluded visitor, but keeps the consent bundle', function () {
    Fulmo::excludeUsing(fn (): bool => true);

    $html = excludeRender();

    expect($html)->toContain('/consent/consent.js?v=')
        ->not->toContain('data-fulmo-tracker')
        ->not->toContain('track.js')
        ->not->toContain('perf.js')
        ->not->toContain('data-perf')
        ->not->toContain('heatmap.js')
        ->not->toContain('forms.js')
        ->not->toContain('replay.js')
        ->and(substr_count($html, '<script src='))->toBe(1);
});

it('renders nothing for an excluded visitor while only the tracker is on', function () {
    Fulmo::excludeUsing(fn (): bool => true);

    expect(trim(excludeRender(['fulmo-forwarder.consent.enabled' => false])))->toBe('');
});

it('renders the loader as before for a visitor who is not excluded', function () {
    Fulmo::excludeUsing(fn (): bool => false);

    $html = excludeRender();

    expect(substr_count($html, 'data-fulmo-tracker'))->toBe(1)
        ->and($html)->toContain('track.js?v=')->toContain('perf.js?v=')->toContain('heatmap.js?v=')
        ->and(Fulmo::shouldTrack())->toBeTrue();
});

it('excludes nobody without a callback or resolver', function () {
    config(EXCLUDE_ALL_ON);

    expect(Fulmo::excluded())->toBeFalse()
        ->and(Fulmo::shouldTrack())->toBeTrue();

    config(['fulmo-forwarder.enabled' => false]);

    expect(Fulmo::shouldTrack())->toBeFalse()
        ->and(Fulmo::trackerEnabled())->toBeFalse();
});

it('keeps trackerEnabled purely config based', function () {
    config(EXCLUDE_ALL_ON);
    Fulmo::excludeUsing(fn (): bool => true);

    expect(Fulmo::trackerEnabled())->toBeTrue()
        ->and(Fulmo::excluded())->toBeTrue()
        ->and(Fulmo::shouldTrack())->toBeFalse();
});

it('uses the invokable class in exclude.resolver', function () {
    config(['fulmo-forwarder.exclude.resolver' => ExcludeVisitorsEveryone::class]);

    expect(Fulmo::excluded())->toBeTrue()
        ->and(excludeRender())->not->toContain('data-fulmo-tracker');
});

it('lets the closure win over exclude.resolver', function () {
    config(['fulmo-forwarder.exclude.resolver' => ExcludeVisitorsEveryone::class]);
    Fulmo::excludeUsing(fn (): bool => false);

    expect(Fulmo::excluded())->toBeFalse()
        ->and(excludeRender())->toContain('data-fulmo-tracker');
});

it('clears the callback with excludeUsing(null)', function () {
    Fulmo::excludeUsing(fn (): bool => true);

    expect(Fulmo::excluded())->toBeTrue();

    Fulmo::excludeUsing(null);

    expect(Fulmo::excluded())->toBeFalse();
});

it('passes the request it is asked about to the callback', function () {
    excludeStaff();

    $staff = Request::create('/', 'GET', server: ['HTTP_X_STAFF' => '1']);
    $visitor = Request::create('/');

    expect(Fulmo::excluded($staff))->toBeTrue()
        ->and(Fulmo::excluded($visitor))->toBeFalse();
});

it('asks the callback once per request', function () {
    $calls = 0;
    Fulmo::excludeUsing(function () use (&$calls): bool {
        $calls++;

        return true;
    });

    Fulmo::excluded();
    Fulmo::shouldTrack();
    excludeRender();

    expect($calls)->toBe(1)
        ->and(app('request')->attributes->get(ThreeOhEight\Fulmo\Fulmo::EXCLUDED_ATTRIBUTE))->toBeTrue();

    $other = Request::create('/');
    Fulmo::excluded($other);

    expect($calls)->toBe(2);
});

it('does not ask the callback while the tracker is off', function () {
    Fulmo::excludeUsing(fn (): bool => throw new RuntimeException('asked'));

    expect(excludeRender(['fulmo-forwarder.enabled' => false]))->toContain('/consent/consent.js?v=');
});

it('lets a throwing callback fail loud', function () {
    config(EXCLUDE_ALL_ON);
    Fulmo::excludeUsing(fn (): bool => throw new RuntimeException('resolver broke'));

    expect(fn () => Fulmo::excluded())->toThrow(RuntimeException::class, 'resolver broke');
});

it('refuses an exclude.resolver that is not callable', function () {
    config(['fulmo-forwarder.exclude.resolver' => 'App\\Missing\\Resolver']);

    expect(fn () => Fulmo::excluded())->toThrow(InvalidArgumentException::class);
});

it('drops the beacon of an excluded visitor with 204 and calls no transport', function () {
    $transport = new TrackerFakeTransport;
    app()->instance(EventTransport::class, $transport);
    trackerBoot(['fulmo-forwarder.dispatch.mode' => 'sync']);
    Queue::fake();
    excludeStaff();

    trackerPost(trackerBeacon(), 'v=3&a=1', ['HTTP_X_STAFF' => '1'])->assertNoContent();

    expect($transport->calls)->toBeEmpty();
    Queue::assertNothingPushed();

    trackerPost(trackerBeacon(), 'v=3&a=1')->assertNoContent();

    expect($transport->calls)->toHaveCount(1);
});

it('queues nothing for the beacon of an excluded visitor in queue mode', function () {
    trackerBoot();
    Queue::fake();
    excludeStaff();

    trackerPost(trackerBeacon(), 'v=3&a=1', ['HTTP_X_STAFF' => '1'])->assertNoContent();

    Queue::assertNotPushed(ForwardEvent::class);
});

it('drops a recording beacon of an excluded visitor with 204', function (string $path) {
    recordingBoot();
    Queue::fake();
    excludeStaff();

    recordingPost($path, recordingBody($path), server: ['HTTP_X_STAFF' => '1'])->assertNoContent();

    Queue::assertNotPushed(ForwardRecording::class);

    recordingPost($path, recordingBody($path));

    Queue::assertPushed(ForwardRecording::class, 1);
})->with(['hm', 'fa', 'sr']);

it('drops an app batch of an excluded visitor with 204', function () {
    appBoot();
    Queue::fake();
    excludeStaff();

    appPost(appBatch([appScreen()]), [...appViaProxy(), 'HTTP_X_STAFF' => '1'])->assertNoContent();

    Queue::assertNotPushed(ForwardEvent::class);

    appPost(appBatch([appScreen()]), appViaProxy())->assertStatus(202);

    Queue::assertPushed(ForwardEvent::class, 1);
});

it('still accepts the consent proof of an excluded visitor', function () {
    $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations');
    consentBoot();
    Fulmo::excludeUsing(fn (): bool => true);

    consentLogPostJson(consentLogBody())->assertStatus(202);

    consentReset();
});
