<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Fulmo as FulmoService;

require_once __DIR__.'/helpers.php';

/** @param  array<string, mixed>  $config */
function perfScriptRender(array $config = []): string
{
    config(array_merge([
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => TRACKER_SITE,
        'fulmo-forwarder.script_url' => 'https://fulmo.example.com/js/track.js',
    ], $config));

    return Blade::render('<x-fulmo::tracker />');
}

/** The vendored module's expected content version. */
function perfScriptVersion(): string
{
    return substr((string) hash_file('sha256', dirname(__DIR__, 3).'/public/fulmo-perf.min.js'), 0, 12);
}

it('serves the vendored performance module while performance monitoring is on', function () {
    trackerBoot(['fulmo-forwarder.performance.enabled' => true]);

    $response = $this->get('/fulmo/perf.js')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/javascript')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')->not->toContain('immutable')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->getCookies())->toBeEmpty()
        ->and(hash_file('sha256', $response->baseResponse->getFile()->getPathname()))
        ->toBe(hash_file('sha256', dirname(__DIR__, 3).'/public/fulmo-perf.min.js'));
});

it('caches the module for a year as immutable only under its own content version', function () {
    trackerBoot(['fulmo-forwarder.performance.enabled' => true]);

    $response = $this->get('/fulmo/perf.js?v='.perfScriptVersion())->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=31536000')->toContain('immutable')
        ->and(hash_file('sha256', $response->baseResponse->getFile()->getPathname()))
        ->toBe(hash_file('sha256', dirname(__DIR__, 3).'/public/fulmo-perf.min.js'));
});

it('serves the module with a short cache under another or a malformed version', function (string $query) {
    trackerBoot(['fulmo-forwarder.performance.enabled' => true]);

    $response = $this->get('/fulmo/perf.js?'.$query)->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('max-age=300')->not->toContain('immutable');
})->with([
    'stale version' => ['v=000000000000'],
    'empty version' => ['v='],
    'array version' => ['v[]=x'],
]);

it('versions the performance module URL with its content hash', function () {
    config(['fulmo-forwarder.enabled' => true, 'fulmo-forwarder.performance.enabled' => true]);

    expect(Fulmo::performanceScriptUrl())->toBe('/fulmo/perf.js?v='.perfScriptVersion())
        ->and(perfScriptVersion())->toMatch('/^[0-9a-f]{12}$/');
});

it('follows the configured tracker prefix', function () {
    trackerBoot(['fulmo-forwarder.performance.enabled' => true, 'fulmo-forwarder.routes.prefix' => 'analytics/t']);

    $this->get('/analytics/t/perf.js')->assertOk();
});

it('answers 404 while performance monitoring or the tracker is off', function (array $config) {
    trackerBoot($config);

    $this->get('/fulmo/perf.js')->assertNotFound();
})->with([
    'performance off' => [['fulmo-forwarder.performance.enabled' => false]],
    'tracker off' => [['fulmo-forwarder.performance.enabled' => true, 'fulmo-forwarder.enabled' => false]],
]);

it('carries data-perf onto the injected track.js tag only while performance monitoring is on', function () {
    $html = perfScriptRender(['fulmo-forwarder.performance.enabled' => true]);

    expect($html)->toContain("attributes['data-perf'] = perf;")
        ->toMatch('#var perf = [\'"]\\\\?/fulmo\\\\?/perf\.js\?v='.perfScriptVersion().'[\'"];#')
        ->and(Fulmo::performanceScriptUrl())->toBe('/fulmo/perf.js?v='.perfScriptVersion());
});

it('leaves the loader without data-perf while performance monitoring is off', function () {
    $html = perfScriptRender(['fulmo-forwarder.performance.enabled' => false]);

    expect($html)->toContain('data-fulmo-tracker')
        ->not->toContain('data-perf')
        ->not->toContain('perf.js')
        ->not->toContain('var perf')
        ->and(Fulmo::performanceScriptUrl())->toBeNull();
});

it('renders the same loader with performance off as without the setting', function () {
    $off = perfScriptRender(['fulmo-forwarder.performance.enabled' => false]);
    // Both renders share this test's request; forget the once-per-request claim as a new request would.
    app('request')->attributes->remove(FulmoService::SCRIPTS_RENDERED_ATTRIBUTE);
    $unset = perfScriptRender(['fulmo-forwarder.performance' => []]);

    expect($off)->toBe($unset);
});
