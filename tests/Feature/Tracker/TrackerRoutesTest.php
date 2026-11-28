<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;

require_once __DIR__.'/helpers.php';

/** Middleware a test applies to every route, to see what routes.without_middleware strips. */
final class TrackerMarkerMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);
        $response->headers->set('X-Tracker-Marker', '1');

        return $response;
    }
}

it('names the tracker routes', function () {
    trackerBoot();
    app('router')->getRoutes()->refreshNameLookups();

    expect(route('fulmo.event', absolute: false))->toBe('/fulmo/e')
        ->and(route('fulmo.config', absolute: false))->toBe('/fulmo/config');
});

it('refuses beacons but keeps serving the config while the tracker is disabled', function () {
    trackerBoot(['fulmo-forwarder.enabled' => false]);
    Queue::fake();

    trackerPost(trackerBeacon())->assertNotFound();
    $this->get('/fulmo/config')->assertOk();

    Queue::assertNothingPushed();
});

it('refuses a declared oversized body with 413 before reading it', function () {
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => 64]);
    Queue::fake();

    $response = trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '65'])->assertStatus(413);

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->has('X-RateLimit-Limit'))->toBeFalse();
    Queue::assertNothingPushed();
});

it('lets a declared body at the limit through', function () {
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => 4096]);
    Queue::fake();

    trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '4096'])->assertNoContent();

    Queue::assertPushed(ForwardEvent::class, 1);
});

it('is disabled before the route-level body limit is checked', function () {
    // The global guard answers 413 first (GlobalBodyGuardTest); this pins the route middleware order.
    trackerBoot([
        'fulmo-forwarder.enabled' => false,
        'fulmo-forwarder.routes.max_body_bytes' => 64,
        'fulmo-forwarder.routes.global_body_guard' => false,
    ]);

    trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '65'])->assertNotFound();
});

it('limits beacons per address from config', function () {
    trackerBoot(['fulmo-forwarder.limits.tracker_per_ip' => 2]);
    Queue::fake();

    trackerPost(trackerBeacon())->assertNoContent();
    trackerPost(trackerBeacon())->assertNoContent();
    trackerPost(trackerBeacon())->assertTooManyRequests();

    // Another visitor has its own budget.
    trackerPost(trackerBeacon(), server: ['REMOTE_ADDR' => '198.51.100.10'])->assertNoContent();

    Queue::assertPushed(ForwardEvent::class, 3);
});

it('caps all beacons together per minute from config', function () {
    trackerBoot(['fulmo-forwarder.limits.tracker_global' => 3]);
    Queue::fake();

    foreach (['198.51.100.21', '198.51.100.22', '198.51.100.23'] as $ip) {
        trackerPost(trackerBeacon(), server: ['REMOTE_ADDR' => $ip])->assertNoContent();
    }

    trackerPost(trackerBeacon(), server: ['REMOTE_ADDR' => '198.51.100.24'])->assertTooManyRequests();
});

it('serves the endpoints under a custom routes.prefix only', function () {
    trackerBoot(['fulmo-forwarder.routes.prefix' => 'analytics/t']);
    Queue::fake();

    trackerPost(trackerBeacon(), uri: '/analytics/t/e')->assertNoContent();
    $this->get('/analytics/t/config')->assertOk()->assertJsonPath('site', TRACKER_SITE);
    trackerPost(trackerBeacon(), uri: '/fulmo/e')->assertNotFound();

    Queue::assertPushed(ForwardEvent::class, 1);
    expect(Fulmo::trackerBase())->toBe('/analytics/t');
});

it('applies group middleware to the routes when nothing is stripped', function () {
    config(['logging.default' => 'null', 'fulmo-forwarder.enabled' => true, 'fulmo-forwarder.site' => TRACKER_SITE]);
    Route::middleware(TrackerMarkerMiddleware::class)->group(fn () => Fulmo::routes());
    Queue::fake();

    expect(trackerPost(trackerBeacon())->headers->get('X-Tracker-Marker'))->toBe('1')
        ->and($this->get('/fulmo/config')->headers->get('X-Tracker-Marker'))->toBe('1');
});

it('removes the configured middleware from the beacon POST but not from the config GET', function () {
    config([
        'logging.default' => 'null',
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => TRACKER_SITE,
        'fulmo-forwarder.routes.without_middleware' => [TrackerMarkerMiddleware::class],
    ]);
    Route::middleware(TrackerMarkerMiddleware::class)->group(fn () => Fulmo::routes());
    Queue::fake();

    expect(trackerPost(trackerBeacon())->headers->has('X-Tracker-Marker'))->toBeFalse()
        ->and($this->get('/fulmo/config')->headers->get('X-Tracker-Marker'))->toBe('1');
});
