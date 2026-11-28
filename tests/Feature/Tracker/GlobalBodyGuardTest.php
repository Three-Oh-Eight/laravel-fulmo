<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use ThreeOhEight\Fulmo\FulmoServiceProvider;
use ThreeOhEight\Fulmo\Http\Middleware\GuardFulmoBodySize;

require_once __DIR__.'/helpers.php';

/*
| GuardFulmoBodySize: the global Content-Length guard the provider prepends,
| so an oversized Fulmo POST body is refused before TrimStrings parses it.
*/

/** Counts the requests TrimStrings has seen, through its skip hook. */
function guardTrimProbe(): ArrayObject
{
    $seen = new ArrayObject;
    TrimStrings::skipWhen(static function () use ($seen): bool {
        $seen->append(true);

        return false;
    });

    return $seen;
}

function guardAssert413(TestResponse $response): void
{
    $response->assertStatus(413);

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->has('X-RateLimit-Limit'))->toBeFalse();
}

afterEach(function () {
    TrimStrings::flushState();
});

it('guards on the real method despite an X-HTTP-Method-Override header', function () {
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => 64]);
    Queue::fake();

    guardAssert413(trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '65', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'PUT']));
    Queue::assertNothingPushed();
});

it('guards on the real method despite a _method field', function () {
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => 64]);
    Queue::fake();

    guardAssert413(test()->call('POST', '/fulmo/e', ['_method' => 'PUT', 'pad' => str_repeat('x', 100)], [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => '120',
    ]));
    Queue::assertNothingPushed();
});

it('measures the body when no Content-Length is declared', function () {
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => 64]);
    Queue::fake();
    $trim = guardTrimProbe();

    guardAssert413(trackerPost(['pad' => str_repeat('x', 200)]));

    expect($trim->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('is prepended to the global stack once, ahead of TrimStrings', function () {
    (new FulmoServiceProvider(app()))->boot();

    $global = app(HttpKernel::class)->getGlobalMiddleware();

    expect($global[0] ?? null)->toBe(GuardFulmoBodySize::class)
        ->and(array_count_values($global)[GuardFulmoBodySize::class])->toBe(1)
        ->and($global)->toContain(TrimStrings::class);
});

it('refuses an oversized beacon before TrimStrings sees it', function () {
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => 64]);
    Queue::fake();
    $trim = guardTrimProbe();

    guardAssert413(trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '65']));

    expect($trim)->toHaveCount(0);
    Queue::assertNothingPushed();
});

it('lets a beacon at the limit through to TrimStrings and the route', function () {
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => 4096]);
    Queue::fake();
    $trim = guardTrimProbe();

    trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '4096'])->assertNoContent();

    expect($trim)->toHaveCount(1);
});

it('matches the decoded path with slashes collapsed', function (string $uri) {
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => 64]);
    Queue::fake();

    guardAssert413(trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '65'], uri: $uri));

    Queue::assertNothingPushed();
})->with([
    'encoded e' => '/fulmo/%65',
    'encoded slash' => '/fulmo%2Fe',
    'repeated slashes' => 'http://localhost//fulmo//e/',
]);

it('guards the beacon under an empty prefix', function () {
    trackerBoot(['fulmo-forwarder.routes.prefix' => '', 'fulmo-forwarder.routes.max_body_bytes' => 64]);

    guardAssert413(trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '65'], uri: '/e'));
});

it('follows a custom prefix and leaves the default path alone', function () {
    trackerBoot(['fulmo-forwarder.routes.prefix' => 'analytics/t', 'fulmo-forwarder.routes.max_body_bytes' => 64]);
    $trim = guardTrimProbe();

    guardAssert413(trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '65'], uri: '/analytics/t/e'));
    trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '65'], uri: '/fulmo/e')->assertNotFound();

    expect($trim)->toHaveCount(1);
});

it('guards the consent log with its own limit and prefix', function () {
    trackerBoot(['fulmo-forwarder.routes.consent_prefix' => 'privacy/banner']);
    $trim = guardTrimProbe();

    guardAssert413(trackerPost('{}', server: ['CONTENT_LENGTH' => (string) (8 * 1024 + 1)], uri: '/privacy/banner/consent-log'));

    expect($trim)->toHaveCount(0);
});

it('answers 413 while the feature is disabled', function () {
    trackerBoot([
        'fulmo-forwarder.enabled' => false,
        'fulmo-forwarder.consent.enabled' => false,
        'fulmo-forwarder.routes.max_body_bytes' => 64,
    ]);

    guardAssert413(trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '65']));
    guardAssert413(trackerPost('{}', server: ['CONTENT_LENGTH' => (string) (8 * 1024 + 1)], uri: '/consent/consent-log'));
});

it('guards the recording paths with their own limits', function (string $path, string $key, int $limit) {
    trackerBoot(["fulmo-forwarder.{$key}.enabled" => true]);
    Queue::fake();
    $trim = guardTrimProbe();

    guardAssert413(trackerPost('{}', server: ['CONTENT_LENGTH' => (string) ($limit + 1)], uri: '/fulmo/'.$path));
    trackerPost('{}', server: ['CONTENT_LENGTH' => (string) $limit], uri: '/fulmo/'.$path)->assertNoContent();

    expect($trim)->toHaveCount(1);
    Queue::assertNothingPushed();
})->with([
    'heatmap' => ['hm', 'heatmap', 65536],
    'forms' => ['fa', 'forms', 65536],
    'replay' => ['sr', 'replay', 1000000],
]);

it('guards the recording paths while their feature is off', function (string $uri, int $limit) {
    trackerBoot();

    guardAssert413(trackerPost('{}', server: ['CONTENT_LENGTH' => (string) ($limit + 1)], uri: $uri));
})->with([
    'hm' => ['/fulmo/hm', 65536],
    'fa' => ['/fulmo/fa', 65536],
    'sr' => ['/fulmo/sr', 1000000],
    'encoded sr' => ['/fulmo/%73%72', 1000000],
    'encoded hm, custom limit' => ['/fulmo/%68%6D', 65536],
]);

it('follows a custom recording body limit', function () {
    trackerBoot(['fulmo-forwarder.replay.max_body_bytes' => 128]);

    guardAssert413(trackerPost('{}', server: ['CONTENT_LENGTH' => '129'], uri: '/fulmo/sr'));
    trackerPost('{}', server: ['CONTENT_LENGTH' => '128'], uri: '/fulmo/sr')->assertNotFound();
});

it('passes a GET on a guarded path', function () {
    config(['fulmo-forwarder.routes.max_body_bytes' => 64]);
    Route::get('fulmo/e', fn () => 'ok');

    $this->call('GET', '/fulmo/e', server: ['CONTENT_LENGTH' => '999999'])->assertOk()->assertSee('ok');
});

it('steps aside when global_body_guard is switched off', function () {
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => 64, 'fulmo-forwarder.routes.global_body_guard' => false]);
    $trim = guardTrimProbe();

    // The route-level RejectOversizedBody still refuses it, but only after TrimStrings ran.
    trackerPost(trackerBeacon(), server: ['CONTENT_LENGTH' => '65'])->assertStatus(413);

    expect($trim)->toHaveCount(1);
});
