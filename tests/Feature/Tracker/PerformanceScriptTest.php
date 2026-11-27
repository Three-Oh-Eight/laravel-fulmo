<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use ThreeOhEight\Fulmo\Facades\Fulmo;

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

it('serves the vendored performance module while performance monitoring is on', function () {
    trackerBoot(['fulmo-forwarder.performance.enabled' => true]);

    $response = $this->get('/fulmo/perf.js')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/javascript')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=3600')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->getCookies())->toBeEmpty()
        ->and(hash_file('sha256', $response->baseResponse->getFile()->getPathname()))
        ->toBe(hash_file('sha256', dirname(__DIR__, 3).'/public/fulmo-perf.min.js'));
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

    expect($html)->toContain("s.setAttribute('data-perf', perf);")
        ->toMatch('#var perf = [\'"]\\\\?/fulmo\\\\?/perf\.js[\'"];#')
        ->and(Fulmo::performanceScriptUrl())->toBe('/fulmo/perf.js');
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
    $unset = perfScriptRender(['fulmo-forwarder.performance' => []]);

    expect($off)->toBe($unset);
});
