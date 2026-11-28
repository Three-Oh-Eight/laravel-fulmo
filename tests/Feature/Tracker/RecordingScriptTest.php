<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Recording\Recording;

require_once __DIR__.'/helpers.php';

/** @param  array<string, mixed>  $config */
function recordingScriptRender(array $config = []): string
{
    config(array_merge([
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => TRACKER_SITE,
        'fulmo-forwarder.script_url' => 'https://fulmo.example.com/js/track.js',
    ], $config));

    return Blade::render('<x-fulmo::tracker />');
}

function recordingScriptFile(Recording $recording): string
{
    return dirname(__DIR__, 3).'/public/'.$recording->scriptFile();
}

function recordingScriptVersion(Recording $recording): string
{
    return substr((string) hash_file('sha256', recordingScriptFile($recording)), 0, 12);
}

/** The recording script tag of one feature, or null. */
function recordingScriptTag(string $html, Recording $recording): ?string
{
    return preg_match('#<script[^>]*src="/fulmo/'.$recording->configKey().'\.js[^"]*"[^>]*></script>#', $html, $m) === 1 ? $m[0] : null;
}

dataset('recordings', [
    'heatmap' => [Recording::Heatmap],
    'forms' => [Recording::Forms],
    'replay' => [Recording::Replay],
]);

it('serves each vendored recording script while its feature is on', function (Recording $recording) {
    trackerBoot(['fulmo-forwarder.'.$recording->configKey().'.enabled' => true]);

    $response = $this->get('/fulmo/'.$recording->configKey().'.js')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/javascript')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')->not->toContain('immutable')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->getCookies())->toBeEmpty()
        ->and(hash_file('sha256', $response->baseResponse->getFile()->getPathname()))
        ->toBe(hash_file('sha256', recordingScriptFile($recording)));
})->with('recordings');

it('caches a recording script for a year as immutable only under its own content version', function (Recording $recording) {
    trackerBoot(['fulmo-forwarder.'.$recording->configKey().'.enabled' => true]);

    $response = $this->get('/fulmo/'.$recording->configKey().'.js?v='.recordingScriptVersion($recording))->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('max-age=31536000')->toContain('immutable');

    $stale = $this->get('/fulmo/'.$recording->configKey().'.js?v=000000000000')->assertOk();

    expect($stale->headers->get('Cache-Control'))->toContain('max-age=300')->not->toContain('immutable');
})->with('recordings');

it('names the script routes', function () {
    trackerBoot();

    expect(route('fulmo.heatmap-script', [], false))->toBe('/fulmo/heatmap.js')
        ->and(route('fulmo.forms-script', [], false))->toBe('/fulmo/forms.js')
        ->and(route('fulmo.replay-script', [], false))->toBe('/fulmo/replay.js');
});

it('follows the configured tracker prefix', function () {
    trackerBoot(['fulmo-forwarder.replay.enabled' => true, 'fulmo-forwarder.routes.prefix' => 'analytics/t']);

    $this->get('/analytics/t/replay.js')->assertOk();
});

it('answers 404 while the feature or the tracker is off', function (Recording $recording, array $config) {
    trackerBoot($config);

    $this->get('/fulmo/'.$recording->configKey().'.js')->assertNotFound();
})->with([
    'heatmap off' => [Recording::Heatmap, ['fulmo-forwarder.heatmap.enabled' => false]],
    'forms off' => [Recording::Forms, ['fulmo-forwarder.forms.enabled' => false]],
    'replay off' => [Recording::Replay, ['fulmo-forwarder.replay.enabled' => false]],
    'replay on, tracker off' => [Recording::Replay, ['fulmo-forwarder.replay.enabled' => true, 'fulmo-forwarder.enabled' => false]],
    'forms on, heatmap off' => [Recording::Heatmap, ['fulmo-forwarder.forms.enabled' => true]],
]);

it('versions the recording script URL with the content hash of the vendored file', function (Recording $recording) {
    config(['fulmo-forwarder.enabled' => true]);

    expect(Fulmo::recordingScriptUrl($recording))->toBe('/fulmo/'.$recording->configKey().'.js?v='.recordingScriptVersion($recording))
        ->and(recordingScriptVersion($recording))->toMatch('/^[0-9a-f]{12}$/');
})->with('recordings');

it('renders an inert consent-gated tag for each enabled feature only', function (Recording $recording) {
    $html = recordingScriptRender(['fulmo-forwarder.'.$recording->configKey().'.enabled' => true]);
    $tag = recordingScriptTag($html, $recording);

    expect($tag)->not->toBeNull()
        ->toContain('type="text/plain"')
        ->toContain('data-consent="a rec"')
        ->toContain('src="'.Fulmo::recordingScriptUrl($recording).'"')
        ->toContain('data-base="/fulmo"')
        ->toContain('data-site="'.TRACKER_SITE.'"')
        ->not->toContain('nonce=')
        ->and(substr_count($html, 'data-consent="a rec"'))->toBe(1);

    foreach (Recording::cases() as $other) {
        if ($other !== $recording) {
            expect(recordingScriptTag($html, $other))->toBeNull();
        }
    }
})->with('recordings');

it('renders all three tags when all three features are on', function () {
    $html = recordingScriptRender([
        'fulmo-forwarder.heatmap.enabled' => true,
        'fulmo-forwarder.forms.enabled' => true,
        'fulmo-forwarder.replay.enabled' => true,
    ]);

    expect(substr_count($html, 'data-consent="a rec"'))->toBe(3)
        ->and(substr_count($html, 'type="text/plain"'))->toBe(3);
});

it('renders no recording tag while every feature is off or the tracker is off', function (array $config) {
    $html = recordingScriptRender($config);

    expect($html)->not->toContain('data-consent="a rec"')
        ->not->toContain('text/plain')
        ->not->toContain('heatmap.js')
        ->not->toContain('forms.js')
        ->not->toContain('replay.js');
})->with([
    'all off' => [[]],
    'features on, tracker off' => [[
        'fulmo-forwarder.enabled' => false,
        'fulmo-forwarder.heatmap.enabled' => true,
        'fulmo-forwarder.forms.enabled' => true,
        'fulmo-forwarder.replay.enabled' => true,
    ]],
]);

it('puts the nonce on the recording tags and follows the prefix', function () {
    $html = recordingScriptRender([
        'fulmo-forwarder.replay.enabled' => true,
        'fulmo-forwarder.csp_nonce' => fn (): string => 'abc123',
        'fulmo-forwarder.routes.prefix' => 'analytics/t',
    ]);

    expect($html)->toContain('src="/analytics/t/replay.js?v='.recordingScriptVersion(Recording::Replay).'"')
        ->toContain('data-base="/analytics/t"')
        ->and(preg_match('#<script type="text/plain"[^>]*nonce="abc123"[^>]*></script>#', $html))->toBe(1);
});
