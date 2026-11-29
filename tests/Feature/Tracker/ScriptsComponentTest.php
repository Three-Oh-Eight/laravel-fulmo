<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Http\Controllers\ConsentScriptController;
use ThreeOhEight\Fulmo\Http\Controllers\PerformanceScriptController;
use ThreeOhEight\Fulmo\Http\Controllers\TrackerScriptController;
use ThreeOhEight\Fulmo\Recording\Recording;

require_once __DIR__.'/helpers.php';

/** Every feature switched on, with the bundled track.js. */
const SCRIPTS_ALL_ON = [
    'fulmo-forwarder.enabled' => true,
    'fulmo-forwarder.site' => TRACKER_SITE,
    'fulmo-forwarder.script_url' => null,
    'fulmo-forwarder.performance.enabled' => true,
    'fulmo-forwarder.heatmap.enabled' => true,
    'fulmo-forwarder.forms.enabled' => true,
    'fulmo-forwarder.replay.enabled' => true,
];

/** @param  array<string, mixed>  $config */
function scriptsRender(string $template = '<x-fulmo::scripts />', array $config = SCRIPTS_ALL_ON): string
{
    config($config);

    return Blade::render($template);
}

function scriptsVersion(string $file): string
{
    return substr((string) hash_file('sha256', $file), 0, 12);
}

/** @return array<string, string> Every shipped script's route path and the vendored file it serves. */
function scriptsFiles(): array
{
    $files = [
        '/consent/consent.js' => ConsentScriptController::FILE,
        '/fulmo/track.js' => TrackerScriptController::FILE,
        '/fulmo/perf.js' => PerformanceScriptController::FILE,
    ];

    foreach (Recording::cases() as $recording) {
        $files['/fulmo/'.$recording->configKey().'.js'] = dirname(__DIR__, 3).'/public/'.$recording->scriptFile();
    }

    return $files;
}

/** How often the page names the script with its content version, in any JSON escaping. */
function scriptsCount(string $html, string $path, string $file): int
{
    return substr_count($html, basename($path).'?v='.scriptsVersion($file));
}

/** Forget that this request rendered the scripts, as a new request would. */
function scriptsReset(): void
{
    app('request')->attributes->remove(ThreeOhEight\Fulmo\Fulmo::SCRIPTS_RENDERED_ATTRIBUTE);
}

it('renders every enabled script once, each with its content hash, from one call', function () {
    $html = scriptsRender();

    foreach (scriptsFiles() as $path => $file) {
        expect(scriptsCount($html, $path, $file))->toBe(1, $path);
    }

    expect(substr_count($html, 'data-fulmo-tracker'))->toBe(1)
        ->and(substr_count($html, '<script src='))->toBe(1);
});

it('renders a disabled feature nowhere', function (string $key, string $path) {
    $html = scriptsRender(config: [...SCRIPTS_ALL_ON, 'fulmo-forwarder.'.$key.'.enabled' => false]);

    expect($html)->not->toContain(basename($path))
        ->and(substr_count($html, 'data-fulmo-tracker'))->toBe(1);
})->with([
    'perf' => ['performance', '/fulmo/perf.js'],
    'heatmap' => ['heatmap', '/fulmo/heatmap.js'],
    'forms' => ['forms', '/fulmo/forms.js'],
    'replay' => ['replay', '/fulmo/replay.js'],
]);

it('renders only the consent bundle while the tracker is off', function () {
    $html = scriptsRender(config: [...SCRIPTS_ALL_ON, 'fulmo-forwarder.enabled' => false]);

    expect(scriptsCount($html, '/consent/consent.js', ConsentScriptController::FILE))->toBe(1)
        ->and($html)->not->toContain('data-fulmo-tracker')
        ->not->toContain('/fulmo/');
});

it('renders the tags once however often the layout asks for them', function (string $template) {
    $once = scriptsRender();
    scriptsReset();
    $html = scriptsRender($template);

    expect(trim($html))->toBe(trim($once));

    foreach (scriptsFiles() as $path => $file) {
        expect(scriptsCount($html, $path, $file))->toBe(1, $path);
    }
})->with([
    'component twice' => ['<x-fulmo::scripts /><x-fulmo::scripts />'],
    'component and directive' => ['<x-fulmo::scripts />@fulmoScripts'],
    'deprecated tracker and component' => ['<x-fulmo::tracker /><x-fulmo::scripts />'],
    'directive twice' => ['@fulmoScripts @fulmoScripts'],
]);

it('renders the same tags through the directive and the facade', function () {
    $component = scriptsRender();
    scriptsReset();
    $directive = scriptsRender('@fulmoScripts');
    scriptsReset();

    expect(trim($directive))->toBe(trim($component))
        ->and(trim((string) Fulmo::scripts()))->toBe(trim($component));
});

it('renders again on the next request', function () {
    config(SCRIPTS_ALL_ON);
    app('router')->get('/scripts-page', fn () => Blade::render('<x-fulmo::scripts /><x-fulmo::scripts />'));

    $first = $this->get('/scripts-page')->assertOk()->getContent();
    $second = $this->get('/scripts-page')->assertOk()->getContent();

    expect(substr_count((string) $first, 'data-fulmo-tracker'))->toBe(1)
        ->and($second)->toBe($first);
});

it('keeps the deprecated tracker component working on its own', function () {
    $html = scriptsRender('<x-fulmo::tracker />');

    foreach (scriptsFiles() as $path => $file) {
        expect(scriptsCount($html, $path, $file))->toBe(1, $path);
    }
});

it('puts the nonce on both tags and nowhere else', function () {
    $html = scriptsRender(config: [...SCRIPTS_ALL_ON, 'fulmo-forwarder.csp_nonce' => fn (): string => 'abc123']);

    expect(substr_count($html, 'nonce="abc123"'))->toBe(2)
        ->and($html)->toContain('s.nonce = nonce');
});

it('serves the consent bundle from the package with the content type and long immutable caching under its hash', function () {
    trackerBoot();
    $version = scriptsVersion(ConsentScriptController::FILE);

    expect(Fulmo::consentScriptUrl())->toBe('/consent/consent.js?v='.$version)
        ->and(route('fulmo.consent.script', [], false))->toBe('/consent/consent.js');

    $response = $this->get(Fulmo::consentScriptUrl())->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/javascript')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=31536000')->toContain('immutable')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->getCookies())->toBeEmpty()
        ->and(hash_file('sha256', $response->baseResponse->getFile()->getPathname()))->toBe(hash_file('sha256', ConsentScriptController::FILE));

    $stale = $this->get('/consent/consent.js?v=000000000000')->assertOk();

    expect($stale->headers->get('Cache-Control'))->toContain('max-age=300')->not->toContain('immutable');
});

it('serves the consent bundle while the tracker is off and follows the consent prefix', function () {
    trackerBoot(['fulmo-forwarder.enabled' => false, 'fulmo-forwarder.routes.consent_prefix' => 'cmp']);

    $this->get('/cmp/consent.js')->assertOk();

    expect(Fulmo::consentScriptUrl())->toStartWith('/cmp/consent.js?v=');
});

it('answers 404 for the consent bundle while the consent side is off', function () {
    trackerBoot(['fulmo-forwarder.consent.enabled' => false]);

    $this->get('/consent/consent.js')->assertNotFound();
});

it('serves every script the page names, with immutable caching under the named version', function () {
    trackerBoot(SCRIPTS_ALL_ON);

    foreach (scriptsFiles() as $path => $file) {
        $this->get($path.'?v='.scriptsVersion($file))->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        expect($this->get($path.'?v='.scriptsVersion($file))->headers->get('Cache-Control'))->toContain('immutable');
    }
});
