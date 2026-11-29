<?php

declare(strict_types=1);

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Http\Controllers\TrackerScriptController;

require_once __DIR__.'/helpers.php';

function trackScriptFile(): string
{
    return dirname(__DIR__, 3).'/public/fulmo-track.min.js';
}

/** The vendored tracker's expected content version. */
function trackScriptVersion(): string
{
    return substr((string) hash_file('sha256', trackScriptFile()), 0, 12);
}

/** @param  array<string, mixed>  $config */
function trackScriptRender(array $config = []): string
{
    config(array_merge([
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => TRACKER_SITE,
    ], $config));

    return Blade::render('<x-fulmo::tracker />');
}

it('serves the vendored track.js while the tracker is on', function () {
    trackerBoot();

    $response = $this->get('/fulmo/track.js')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/javascript')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')->not->toContain('immutable')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->getCookies())->toBeEmpty()
        ->and(hash_file('sha256', $response->baseResponse->getFile()->getPathname()))
        ->toBe(hash_file('sha256', trackScriptFile()))
        ->and(realpath(TrackerScriptController::FILE))->toBe(realpath(trackScriptFile()));
});

it('caches track.js for a year as immutable only under its own content version', function () {
    trackerBoot();

    $response = $this->get('/fulmo/track.js?v='.trackScriptVersion())->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=31536000')->toContain('immutable');
});

it('serves track.js with a short cache under another or a malformed version', function (string $query) {
    trackerBoot();

    $response = $this->get('/fulmo/track.js?'.$query)->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('max-age=300')->not->toContain('immutable');
})->with([
    'stale version' => ['v=000000000000'],
    'empty version' => ['v='],
    'array version' => ['v[]=x'],
]);

it('answers 404 for track.js while the tracker is off', function () {
    trackerBoot(['fulmo-forwarder.enabled' => false]);

    $this->get('/fulmo/track.js')->assertNotFound();
});

it('follows the configured tracker prefix', function () {
    trackerBoot(['fulmo-forwarder.routes.prefix' => 'analytics/t']);

    $this->get('/analytics/t/track.js')->assertOk();

    expect(Fulmo::trackerScriptUrl())->toBe('/analytics/t/track.js?v='.trackScriptVersion());
});

it('injects the bundled track.js first-party by default', function () {
    expect(config('fulmo-forwarder.script_url'))->toBeNull();

    $html = trackScriptRender();

    expect(Fulmo::usesBundledTracker())->toBeTrue()
        ->and(Fulmo::scriptUrl())->toBe('/fulmo/track.js')
        ->and($html)->toMatch('#var scriptUrl = [\'"]\\\\?/fulmo\\\\?/track\.js\?v='.trackScriptVersion().'[\'"];#')
        ->and($html)->not->toContain('fulmo.io');
});

it('treats an empty script_url as the bundled track.js', function () {
    trackScriptRender(['fulmo-forwarder.script_url' => '  ']);

    expect(Fulmo::usesBundledTracker())->toBeTrue()
        ->and(Fulmo::trackerEnabled())->toBeTrue()
        ->and(Fulmo::trackerScriptUrl())->toBe('/fulmo/track.js?v='.trackScriptVersion());
});

it('versions the bundled track.js by the content hash of the vendored file', function () {
    config(['fulmo-forwarder.enabled' => true, 'fulmo-forwarder.site' => TRACKER_SITE]);

    expect(Fulmo::trackerScriptUrl())->toBe('/fulmo/track.js?v='.trackScriptVersion())
        ->and(Fulmo::assetVersion(TrackerScriptController::FILE))->toBe(trackScriptVersion())
        ->and(trackScriptVersion())->toMatch('/^[0-9a-f]{12}$/');
});

it('never asks Fulmo for a version of the bundled track.js, whatever script_version says', function () {
    Http::fake();
    config(['fulmo-forwarder.script_version.enabled' => true]);

    trackScriptRender();
    Fulmo::trackerScriptUrl();
    defer()->invoke();

    Http::assertNothingSent();
});

it('needs no CSP source for the bundled track.js', function () {
    config(['fulmo-forwarder.enabled' => true, 'fulmo-forwarder.site' => TRACKER_SITE]);

    expect(Fulmo::cspSources('script-src'))->toBe([]);
});

it('keeps injecting an external script_url when one is configured', function () {
    $html = trackScriptRender([
        'fulmo-forwarder.script_url' => 'https://fulmo.example.com/js/track.js',
        'fulmo-forwarder.script_version.enabled' => false,
    ]);

    expect(Fulmo::usesBundledTracker())->toBeFalse()
        ->and(Fulmo::trackerScriptUrl())->toBe('https://fulmo.example.com/js/track.js')
        ->and(Fulmo::cspSources())->toBe(['https://fulmo.example.com/js/track.js'])
        ->and($html)->not->toContain('track.js?v='.trackScriptVersion());
});
