<?php

declare(strict_types=1);
use Illuminate\Support\ServiceProvider;
use ThreeOhEight\Fulmo\FulmoServiceProvider;

require_once __DIR__.'/helpers.php';

/**
 * Parse the `key: value` lines of public/VERSION.
 *
 * @return array<string, string>
 */
function vendoredBundleNote(): array
{
    $note = [];

    foreach (file(dirname(__DIR__, 3).'/public/VERSION', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^(version|source|sha256|bytes|vendored|perf-sha256|perf-bytes|track-sha256|track-bytes|heatmap-sha256|heatmap-bytes|forms-sha256|forms-bytes|replay-sha256|replay-bytes):\s*(.+)$/', $line, $m) === 1) {
            $note[$m[1]] = trim($m[2]);
        }
    }

    return $note;
}

it('records the sha256 of the vendored bundle', function () {
    $bundle = dirname(__DIR__, 3).'/public/fulmo-consent.min.js';

    expect(vendoredBundleNote())->toHaveKey('sha256')
        ->and(hash_file('sha256', $bundle))->toBe(vendoredBundleNote()['sha256']);
});

it('records the byte size of the vendored bundle', function () {
    $bundle = dirname(__DIR__, 3).'/public/fulmo-consent.min.js';

    expect(vendoredBundleNote())->toHaveKey('bytes')
        ->and(filesize($bundle))->toBe((int) vendoredBundleNote()['bytes']);
});

it('records the sha256 and byte size of the vendored performance module', function () {
    $module = dirname(__DIR__, 3).'/public/fulmo-perf.min.js';

    expect(vendoredBundleNote())->toHaveKeys(['perf-sha256', 'perf-bytes'])
        ->and(hash_file('sha256', $module))->toBe(vendoredBundleNote()['perf-sha256'])
        ->and(filesize($module))->toBe((int) vendoredBundleNote()['perf-bytes']);
});

it('records the sha256 and byte size of the vendored tracker and each recording script', function (string $key, string $file) {
    $script = dirname(__DIR__, 3).'/public/'.$file;

    expect(vendoredBundleNote())->toHaveKeys([$key.'-sha256', $key.'-bytes'])
        ->and(hash_file('sha256', $script))->toBe(vendoredBundleNote()[$key.'-sha256'])
        ->and(filesize($script))->toBe((int) vendoredBundleNote()[$key.'-bytes']);
})->with([
    'track' => ['track', 'fulmo-track.min.js'],
    'heatmap' => ['heatmap', 'fulmo-heatmap.min.js'],
    'forms' => ['forms', 'fulmo-forms.min.js'],
    'replay' => ['replay', 'fulmo-replay.min.js'],
]);

it('ships every vendored script without a third-party request host', function () {
    $hosts = [];

    foreach (glob(dirname(__DIR__, 3).'/public/*.js') ?: [] as $file) {
        preg_match_all('#https?://([A-Za-z0-9._-]+)#', (string) file_get_contents($file), $matches);
        $hosts = array_merge($hosts, $matches[1]);
    }

    // www.w3.org is an XML namespace string, never requested.
    expect(array_values(array_diff(array_unique($hosts), ['www.w3.org'])))->toBe([]);
});

it('ships the licence texts of the code bundled into the replay script', function () {
    $licenses = (string) file_get_contents(dirname(__DIR__, 3).'/public/THIRD_PARTY_LICENSES.md');

    expect($licenses)->toContain('rrweb 2.2.2')->toContain('MIT License');
});

it('ships a performance module that touches no device storage', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 3).'/public/fulmo-perf.min.js');

    expect($source)->not->toBeEmpty()
        ->not->toContain('localStorage')
        ->not->toContain('sessionStorage')
        ->not->toContain('document.cookie');
});

it('ships a consent bundle that exposes grantedAtLoad for the performance gate', function () {
    expect((string) file_get_contents(dirname(__DIR__, 3).'/public/fulmo-consent.min.js'))
        ->toContain('grantedAtLoad')
        ->toContain('__fulmoChoiceOnPage');
});

it('publishes the consent bundle and VERSION but never the route-served performance module or tracker', function () {
    $sources = array_map(
        fn (string $path): string => basename($path),
        array_keys(ServiceProvider::pathsToPublish(FulmoServiceProvider::class, 'fulmo-assets')),
    );

    expect($sources)->toEqualCanonicalizing(['fulmo-consent.min.js', 'VERSION'])
        ->not->toContain('fulmo-perf.min.js')
        ->not->toContain('fulmo-track.min.js');

    trackerBoot(['fulmo-forwarder.performance.enabled' => true]);

    $this->get('/fulmo/perf.js')->assertOk();
    $this->get('/fulmo/track.js')->assertOk();
});

it('starts the version line with a semver', function () {
    expect(vendoredBundleNote())->toHaveKey('version')
        ->and(vendoredBundleNote()['version'])->toMatch('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?(?:\s|$)/');
});
