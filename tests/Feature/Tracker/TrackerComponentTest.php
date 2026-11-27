<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use ThreeOhEight\Fulmo\Facades\Fulmo;

require_once __DIR__.'/helpers.php';

/** Invokable CSP nonce provider, resolved from the container by class name. */
final class TrackerNonceProvider
{
    public function __invoke(): string
    {
        return 'classnonce42';
    }
}

/** @param  array<string, mixed>  $config */
function trackerRender(array $config = []): string
{
    config(array_merge([
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => TRACKER_SITE,
        'fulmo-forwarder.script_url' => 'https://fulmo.example.com/js/track.js',
    ], $config));

    return Blade::render('<x-fulmo::tracker />');
}

/** The consent bundle's script tag, or null. */
function trackerConsentTag(string $html): ?string
{
    return preg_match('#<script[^>]*src="/vendor/fulmo/fulmo-consent\.min\.js"[^>]*></script>#', $html, $matches) === 1 ? $matches[0] : null;
}

/** The inline loader tag with its body, or null. */
function trackerLoader(string $html): ?string
{
    return preg_match('#<script data-fulmo-tracker[^>]*>.*?</script>#s', $html, $matches) === 1 ? $matches[0] : null;
}

it('renders the consent bundle tag with the site, the base and auto boot', function () {
    $tag = trackerConsentTag(trackerRender());

    expect($tag)->not->toBeNull()
        ->toContain('data-site="'.TRACKER_SITE.'"')
        ->toContain('data-base="/consent"')
        ->toContain('data-auto')
        ->toContain('defer')
        ->not->toContain('nonce=');
});

it('renders the inline loader that injects track.js only after the Analytics grant', function () {
    $html = trackerRender();
    $loader = trackerLoader($html);

    expect($loader)->not->toBeNull()
        ->toContain('FulmoConsent.onConsent(apply)')
        ->toContain('detail.choices.a === true')
        ->toContain('fulmoTrackerConsent.set()')
        ->toContain("localStorage.removeItem('fulmo_sid')")
        ->toMatch('#var scriptUrl = [\'"]https:\\\\?/\\\\?/fulmo\.example\.com\\\\?/js\\\\?/track\.js[\'"];#')
        ->toMatch('#var site = [\'"]example\.com[\'"];#')
        ->toMatch('#var base = [\'"]\\\\?/fulmo[\'"];#')
        ->and(substr_count($html, 'data-fulmo-tracker'))->toBe(1)
        ->and($html)->not->toMatch('#<script[^>]*src="https://fulmo\.example\.com#');
});

it('follows the configured prefixes in data-base', function () {
    $html = trackerRender(['fulmo-forwarder.routes.prefix' => '/analytics/t/', 'fulmo-forwarder.routes.consent_prefix' => 'cmp']);

    expect(trackerConsentTag($html))->toContain('data-base="/cmp"')
        ->and(trackerLoader($html))->toMatch('#var base = [\'"]\\\\?/analytics\\\\?/t[\'"];#');
});

it('renders the bundle but no loader while the tracker is disabled', function () {
    $html = trackerRender(['fulmo-forwarder.enabled' => false]);

    expect(trackerConsentTag($html))->not->toBeNull()
        ->and($html)->not->toContain('data-fulmo-tracker')
        ->and($html)->not->toContain('track.js');
});

it('renders nothing with the tracker and the consent side disabled', function () {
    expect(trim(trackerRender(['fulmo-forwarder.enabled' => false, 'fulmo-forwarder.consent.enabled' => false])))->toBe('');
});

it('renders the loader but no bundle while only the consent side is disabled', function () {
    $html = trackerRender(['fulmo-forwarder.consent.enabled' => false]);

    expect(trackerConsentTag($html))->toBeNull()
        ->and(trackerLoader($html))->not->toBeNull();
});

it('renders the bundle but no loader without a site or a script url', function (array $config) {
    $html = trackerRender($config);

    expect(trackerConsentTag($html))->not->toBeNull()
        ->and($html)->not->toContain('data-fulmo-tracker');
})->with([
    'no site' => [['fulmo-forwarder.site' => '']],
    'no script url' => [['fulmo-forwarder.script_url' => '']],
]);

it('puts a callable nonce on both script tags', function () {
    $html = trackerRender(['fulmo-forwarder.csp_nonce' => fn (): string => 'abc123']);

    expect(trackerConsentTag($html))->toContain('nonce="abc123"')
        ->and(trackerLoader($html))->toContain('nonce="abc123"')
        ->and(substr_count($html, 'nonce="abc123"'))->toBe(2);
});

it('puts a class-name nonce on both script tags', function () {
    $html = trackerRender(['fulmo-forwarder.csp_nonce' => TrackerNonceProvider::class]);

    expect(substr_count($html, 'nonce="classnonce42"'))->toBe(2)
        ->and(trackerConsentTag($html))->toContain('nonce="classnonce42"')
        ->and(trackerLoader($html))->toContain('nonce="classnonce42"');
});

it('escapes the nonce', function () {
    $html = trackerRender(['fulmo-forwarder.csp_nonce' => fn (): string => 'a"b']);

    expect($html)->toContain('nonce="a&quot;b"')->not->toContain('nonce="a"b"');
});

it('renders no nonce attribute without a usable nonce', function (mixed $nonce) {
    $html = trackerRender(['fulmo-forwarder.csp_nonce' => $nonce]);

    expect($html)->not->toContain('nonce="')
        ->and(trackerConsentTag($html))->not->toBeNull()
        ->and(trackerLoader($html))->not->toBeNull();
})->with([
    'null' => [null],
    'empty string' => [''],
    'callable returning empty' => [fn (): string => ''],
    'callable returning null' => [fn () => null],
    'neither class nor callable' => ['not-a-class'],
]);

it('resolves the nonce through Fulmo::cspNonce', function () {
    config(['fulmo-forwarder.csp_nonce' => null]);
    expect(Fulmo::cspNonce())->toBeNull();

    config(['fulmo-forwarder.csp_nonce' => TrackerNonceProvider::class]);
    expect(Fulmo::cspNonce())->toBe('classnonce42');

    config(['fulmo-forwarder.csp_nonce' => fn (): string => 'closure-nonce']);
    expect(Fulmo::cspNonce())->toBe('closure-nonce');
});

it('allows the exact track.js url in script-src while the tracker is enabled', function () {
    config([
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => TRACKER_SITE,
        'fulmo-forwarder.script_url' => 'https://fulmo.example.com/js/track.js',
    ]);

    expect(Fulmo::cspSources('script-src'))->toBe(['https://fulmo.example.com/js/track.js'])
        ->and(Fulmo::cspSources())->toBe(['https://fulmo.example.com/js/track.js'])
        ->and(Fulmo::cspSources('connect-src'))->toBe([]);

    config(['fulmo-forwarder.enabled' => false]);
    expect(Fulmo::cspSources('script-src'))->toBe([]);
});

it('uses the application locale for the banner copy when banner.locale is unset', function () {
    trackerBoot();
    app()->setLocale('nl');

    $this->get('/fulmo/config')->assertOk()->assertJsonPath('translations.locale', 'nl');
});

it('prefers banner.locale over the application locale', function () {
    trackerBoot(['fulmo-forwarder.banner.locale' => 'de']);
    app()->setLocale('nl');

    $this->get('/fulmo/config')->assertOk()->assertJsonPath('translations.locale', 'de');
});

it('falls back to en for a locale without banner copy', function (?string $banner, string $app) {
    trackerBoot(['fulmo-forwarder.banner.locale' => $banner]);
    app()->setLocale($app);

    $this->get('/fulmo/config')->assertOk()->assertJsonPath('translations.locale', 'en');
})->with([
    'unknown banner locale' => ['xx', 'nl'],
    'unknown application locale' => [null, 'zz'],
    'empty banner locale, unknown application locale' => ['', 'zz'],
]);

it('keeps a valid banner accent and empties an invalid one', function (mixed $accent, string $expected) {
    trackerBoot(['fulmo-forwarder.banner.accent' => $accent]);

    $this->get('/fulmo/config')->assertOk()->assertJsonPath('accentColor', $expected);
})->with([
    'valid' => ['#A1b2C3', '#A1b2C3'],
    'null' => [null, ''],
    'colour name' => ['red', ''],
    'short hex' => ['#abc', ''],
    'no hash' => ['aabbcc', ''],
    'injection' => ['#aabbcc;}</style>', ''],
]);

it('loads consent_banner in every shipped locale with the same keys', function (string $locale) {
    $strings = trans('fulmo::consent_banner', [], $locale);
    $english = trans('fulmo::consent_banner', [], 'en');

    expect($strings)->toBeArray()->not->toBeEmpty()
        ->and(array_keys($strings))->toEqualCanonicalizing(array_keys($english));
})->with(['en', 'nl', 'de', 'fr']);

it('serves the banner copy of every shipped locale from the config route', function (string $locale) {
    trackerBoot(['fulmo-forwarder.banner.locale' => $locale]);

    $this->get('/fulmo/config')->assertOk()
        ->assertJsonPath('translations.locale', $locale)
        ->assertJsonStructure(['translations' => ['strings']]);
})->with(['en', 'nl', 'de', 'fr']);
