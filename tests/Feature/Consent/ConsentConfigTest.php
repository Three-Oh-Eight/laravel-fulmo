<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

require_once __DIR__.'/helpers.php';

/*
| GET {consent_prefix}/config (fulmo.consent.config) and GET {prefix}/config
| (fulmo.config): the configuration the consent banner and track.js boot from.
*/

beforeEach(fn () => consentBoot());

afterEach(fn () => consentReset());

it('ignores forged geo headers sent straight to the origin', function () {
    consentConfigGet(['CF-IPCountry' => 'MA', 'CF-Region-Code' => 'CA'], CONSENT_DIRECT_IP)
        ->assertOk()
        ->assertJson([
            'strategy' => 'strict_optin',
            'region' => 'EU',
            'country' => null,
            'state' => null,
            'showBanner' => true,
            'bannerType' => 'optin_strict',
        ]);
});

it('ignores forged geo headers even with a forwarded edge address', function () {
    consentConfigGet(['CF-IPCountry' => 'MA', 'X-Forwarded-For' => CONSENT_EDGE_IP], CONSENT_DIRECT_IP)
        ->assertOk()
        ->assertJson(['strategy' => 'strict_optin', 'country' => null]);
});

it('is named and answers the edge shape field for field', function () {
    expect(route('fulmo.consent.config', absolute: false))->toBe('/consent/config');

    $json = consentConfigGet(['CF-IPCountry' => 'NL'])->assertOk()->json();

    expect(array_keys($json))->toBe([
        'site', 'endpoint', 'ttlSec', 'version', 'cacheKey', 'sessionTtlSec', 'fields', 'collect',
        'region', 'country', 'lawLabel', 'state', 'requireConsent', 'strategy', 'showBanner', 'bannerType',
        'tier0Allowed', 'requiresExplicitConsent', 'supportsGpc', 'gpcDetected', 'accentColor', 'categories', 'translations',
    ])
        ->and($json['site'])->toBe(CONSENT_SITE)
        ->and($json['categories'])->toBe(['a', 'om', 'dl'])
        ->and($json['accentColor'])->toBe('')
        ->and($json['endpoint'])->toBe('/e')
        ->and($json['ttlSec'])->toBe(600)
        ->and($json['sessionTtlSec'])->toBe(1800)
        ->and($json['fields'])->toBe(['url' => 'path', 'ref' => 'path', 'pathMax' => 1024])
        ->and($json['collect'])->toBe(['pageView' => true, 'events' => false, 'exit' => true, 'scrollDepth' => false, 'utm' => false, 'hashAsPage' => false, 'perf' => false, 'heatmap' => false, 'forms' => false, 'replay' => false]);
});

it('resolves each strategy from the trusted geo headers', function (array $headers, string $strategy, string $region, ?string $country, ?string $state, bool $showBanner, string $bannerType, bool $tier0, bool $explicit, bool $gpcSupport) {
    consentConfigGet($headers)->assertOk()->assertJson([
        'strategy' => $strategy,
        'region' => $region,
        'country' => $country,
        'state' => $state,
        'requireConsent' => $region === 'EU',
        'showBanner' => $showBanner,
        'bannerType' => $bannerType,
        'tier0Allowed' => $tier0,
        'requiresExplicitConsent' => $explicit,
        'supportsGpc' => $gpcSupport,
        'gpcDetected' => false,
    ]);
})->with([
    'eu (NL)' => [['CF-IPCountry' => 'NL', 'CF-Region-Code' => 'NH'], 'eu_standard', 'EU', 'NL', 'NH', true, 'optin', true, false, false],
    'eu without a region (NL)' => [['CF-IPCountry' => 'NL'], 'eu_standard', 'EU', 'NL', null, true, 'optin', true, false, false],
    'strict (DE)' => [['CF-IPCountry' => 'DE'], 'strict_optin', 'EU', 'DE', null, true, 'optin_strict', false, true, false],
    'us opt-out state (CA)' => [['CF-IPCountry' => 'US', 'CF-Region-Code' => 'CA'], 'us_optout', 'US', 'US', 'CA', true, 'optout', true, false, true],
    'us without a state' => [['CF-IPCountry' => 'US'], 'us_optout', 'US', 'US', null, true, 'optout', true, false, true],
    'us other state (NY)' => [['CF-IPCountry' => 'US', 'CF-Region-Code' => 'NY'], 'notice_only', 'US', 'US', 'NY', false, 'none', true, false, false],
    'notice only (JP)' => [['CF-IPCountry' => 'JP'], 'notice_only', 'OTHER', 'JP', null, false, 'none', true, false, false],
    'rest of the world (MA)' => [['CF-IPCountry' => 'MA'], 'notice_only', 'OTHER', 'MA', null, false, 'none', true, false, false],
    'tor (T1)' => [['CF-IPCountry' => 'T1'], 'strict_optin', 'EU', null, null, true, 'optin_strict', false, true, false],
    'unknown (XX)' => [['CF-IPCountry' => 'XX'], 'strict_optin', 'EU', null, null, true, 'optin_strict', false, true, false],
    'no geo header' => [[], 'strict_optin', 'EU', null, null, true, 'optin_strict', false, true, false],
    'lower case' => [['CF-IPCountry' => 'us', 'CF-Region-Code' => 'tx'], 'us_optout', 'US', 'US', 'TX', true, 'optout', true, false, true],
    'region name instead of a code' => [['CF-IPCountry' => 'US', 'CF-Region-Code' => 'Texas'], 'us_optout', 'US', 'US', null, true, 'optout', true, false, true],
]);

it('resolves the EU outermost regions and Aland as eu_standard with their law', function (string $country, string $law) {
    $json = consentConfigGet(['CF-IPCountry' => $country])->assertOk()->assertJson([
        'strategy' => 'eu_standard',
        'region' => 'EU',
        'country' => $country,
        'requireConsent' => true,
        'bannerType' => 'optin',
    ])->json();

    expect($json['lawLabel'])->toContain($law)
        ->and($json['collect']['events'])->toBeFalse();
})->with([
    'guadeloupe' => ['GP', 'Loi Informatique et Libertés'],
    'martinique' => ['MQ', 'Loi Informatique et Libertés'],
    'french guiana' => ['GF', 'Loi Informatique et Libertés'],
    'reunion' => ['RE', 'Loi Informatique et Libertés'],
    'mayotte' => ['YT', 'Loi Informatique et Libertés'],
    'saint martin' => ['MF', 'Loi Informatique et Libertés'],
    'aland' => ['AX', 'Laki sähköisen viestinnän palveluista'],
]);

it('leaves BL and PM on the default strategy, they are not EU territory', function (string $country) {
    $json = consentConfigGet(['CF-IPCountry' => $country])->assertOk()
        ->assertJson(['strategy' => 'notice_only', 'region' => 'OTHER', 'requireConsent' => false, 'showBanner' => false])
        ->json();

    expect($json)->not->toHaveKey('lawLabel');
})->with(['BL', 'PM']);

it('applies an eu_standard floor to a US visitor while keeping the visitor geo', function () {
    config(['fulmo-forwarder.consent.minimum_strategy' => 'eu_standard']);

    $json = consentConfigGet(['CF-IPCountry' => 'US', 'CF-Region-Code' => 'NY'])->assertOk()->assertJson([
        'strategy' => 'eu_standard',
        'country' => 'US',
        'state' => 'NY',
        'region' => 'US',
        'requireConsent' => true,
        'showBanner' => true,
        'bannerType' => 'optin',
        'tier0Allowed' => true,
        'requiresExplicitConsent' => false,
        'supportsGpc' => false,
    ])->json();

    expect($json)->not->toHaveKey('lawLabel')
        ->and($json['collect']['events'])->toBeFalse()
        ->and($json['collect']['perf'])->toBeFalse();
});

it('keeps the a flag off for a floored visitor until they choose', function () {
    config(['fulmo-forwarder.performance.enabled' => true]);

    // Without the floor a US visitor gets analytics (and perf) by default.
    consentConfigGet(['CF-IPCountry' => 'US'])->assertJsonPath('collect.perf', true)->assertJsonPath('collect.events', true);

    config(['fulmo-forwarder.consent.minimum_strategy' => 'eu_standard']);

    consentConfigGet(['CF-IPCountry' => 'US'])->assertJsonPath('collect.perf', false)->assertJsonPath('collect.events', false);
    consentConfigGet(['CF-IPCountry' => 'JP'])->assertJsonPath('collect.perf', false)->assertJsonPath('strategy', 'eu_standard');

    test()->withUnencryptedCookie('fulmo_consent', 'v=3&a=1&om=1');
    consentConfigGet(['CF-IPCountry' => 'US'])->assertJsonPath('collect.perf', true)->assertJsonPath('collect.events', true);
});

it('never lowers a stricter regional strategy to the floor', function () {
    config(['fulmo-forwarder.consent.minimum_strategy' => 'eu_standard']);

    consentConfigGet(['CF-IPCountry' => 'DE'])->assertJson(['strategy' => 'strict_optin', 'bannerType' => 'optin_strict']);
    // Headers set by withHeaders() persist across requests in one test, so name the unknown geo explicitly.
    consentConfigGet(['CF-IPCountry' => 'XX'])->assertJson(['strategy' => 'strict_optin', 'country' => null]);
    expect(consentConfigGet(['CF-IPCountry' => 'NL'])->assertJsonPath('strategy', 'eu_standard')->json('lawLabel'))
        ->toContain('Telecommunicatiewet');
});

it('fails closed to strict_optin for an invalid floor', function () {
    config(['fulmo-forwarder.consent.minimum_strategy' => 'eu-standard']);

    consentConfigGet(['CF-IPCountry' => 'US', 'CF-Region-Code' => 'CA'])->assertJson([
        'strategy' => 'strict_optin',
        'bannerType' => 'optin_strict',
        'requireConsent' => true,
        'tier0Allowed' => false,
        'country' => 'US',
        'state' => 'CA',
    ]);
});

it('still reports GPC under a floor and keeps max_tier capping', function () {
    config(['fulmo-forwarder.consent.minimum_strategy' => 'eu_standard', 'fulmo-forwarder.performance.enabled' => true]);
    test()->withUnencryptedCookie('fulmo_consent', 'v=3&a=1&om=1');

    consentConfigGet(['CF-IPCountry' => 'US', 'Sec-GPC' => '1'])
        ->assertJson(['gpcDetected' => true, 'strategy' => 'eu_standard'])
        ->assertJsonPath('collect.perf', true);

    config(['fulmo-forwarder.consent.max_tier' => 0]);

    consentConfigGet(['CF-IPCountry' => 'US', 'Sec-GPC' => '1'])
        ->assertJson(['gpcDetected' => true, 'strategy' => 'eu_standard'])
        ->assertJsonPath('collect.perf', false);
});

it('names the national cookie law in lawLabel, in the banner locale', function () {
    config(['fulmo-forwarder.banner.locale' => 'nl']);

    consentConfigGet(['CF-IPCountry' => 'NL'])
        ->assertOk()
        ->assertJsonPath('lawLabel', 'Van toepassing: Telecommunicatiewet en de AVG');

    config(['fulmo-forwarder.banner.locale' => 'en']);

    consentConfigGet(['CF-IPCountry' => 'NL'])
        ->assertOk()
        ->assertJsonPath('lawLabel', 'Applicable law: Telecommunicatiewet and the GDPR');
});

it('also labels a strict_optin country such as DE', function () {
    config(['fulmo-forwarder.banner.locale' => 'de']);

    $json = consentConfigGet(['CF-IPCountry' => 'DE'])->assertOk()->assertJsonPath('strategy', 'strict_optin')->json();

    expect($json['lawLabel'])->toBeString()->not->toBeEmpty()->toContain('DSGVO');
});

it('omits lawLabel outside the EEA and for unknown geo', function (array $headers) {
    $json = consentConfigGet($headers)->assertOk()->json();

    expect($json)->not->toHaveKey('lawLabel');
})->with([
    'us' => [['CF-IPCountry' => 'US', 'CF-Region-Code' => 'CA']],
    'japan' => [['CF-IPCountry' => 'JP']],
    'unknown' => [['CF-IPCountry' => 'XX']],
    'no geo header' => [[]],
]);

it('reads geo only from the configured header names', function () {
    config(['fulmo-forwarder.consent.trusted_geo_headers' => ['country' => 'X-Geo-Country', 'region' => 'X-Geo-Region']]);

    // The default Cloudflare names are no longer believed.
    consentConfigGet(['CF-IPCountry' => 'US', 'CF-Region-Code' => 'CA'])
        ->assertOk()
        ->assertJson(['country' => null, 'state' => null, 'strategy' => 'strict_optin']);

    consentConfigGet(['X-Geo-Country' => 'US', 'X-Geo-Region' => 'tx', 'CF-IPCountry' => 'NL'])
        ->assertOk()
        ->assertJson(['country' => 'US', 'state' => 'TX', 'strategy' => 'us_optout']);
});

it('ignores a region header when the region name is configured as null', function () {
    config(['fulmo-forwarder.consent.trusted_geo_headers' => ['country' => 'CF-IPCountry', 'region' => null]]);

    consentConfigGet(['CF-IPCountry' => 'US', 'CF-Region-Code' => 'NY'])
        ->assertOk()
        ->assertJson(['country' => 'US', 'state' => null, 'strategy' => 'us_optout']);
});

it('reports a GPC signal and keeps the US opt-out banner for it', function () {
    consentConfigGet(['CF-IPCountry' => 'US', 'CF-Region-Code' => 'CA', 'Sec-GPC' => '1'])
        ->assertOk()
        ->assertJson(['gpcDetected' => true, 'supportsGpc' => true, 'strategy' => 'us_optout']);

    consentConfigGet(['CF-IPCountry' => 'US', 'Sec-GPC' => '0'])->assertJson(['gpcDetected' => false]);
});

it('offers the configured categories in canonical order, ignoring unknown ids', function (mixed $configured, array $offered) {
    config(['fulmo-forwarder.consent.categories' => $configured]);

    consentConfigGet()->assertOk()->assertJsonPath('categories', $offered);
})->with([
    'default' => [['a', 'om', 'dl'], ['a', 'om', 'dl']],
    'mixed up with junk' => [['dl', 'a', 'bogus', 7, 'a', 'OM'], ['a', 'dl']],
    'nothing valid' => [['nope'], []],
    'not a list' => ['a', ['a', 'sd', 'om', 'dl', 'utm']],
    'unset' => [null, ['a', 'sd', 'om', 'dl', 'utm']],
]);

it('leaves out every never_offered category, whatever categories says', function () {
    config([
        'fulmo-forwarder.consent.categories' => ['a', 'sd', 'om', 'dl', 'utm'],
        'fulmo-forwarder.consent.never_offered' => ['om', 'utm'],
    ]);

    consentConfigGet()->assertOk()->assertJsonPath('categories', ['a', 'sd', 'dl']);
});

it('never opens a category that never_offered closes, also in the collect gates', function () {
    config(['fulmo-forwarder.consent.never_offered' => ['om']]);

    test()->withUnencryptedCookie('fulmo_consent', 'v=3&a=1&om=1&dl=0');

    consentConfigGet(['CF-IPCountry' => 'NL'])
        ->assertOk()
        ->assertJsonPath('categories', ['a', 'dl'])
        ->assertJsonPath('collect.events', false);
});

it('caps the tier with consent.max_tier, which closes the utm gate', function () {
    config(['fulmo-forwarder.consent.categories' => ['a', 'om', 'dl', 'utm']]);
    $cookie = 'v=3&a=1&utm=1';

    test()->withUnencryptedCookie('fulmo_consent', $cookie);
    consentConfigGet(['CF-IPCountry' => 'NL'])->assertJsonPath('collect.utm', true);

    config(['fulmo-forwarder.consent.max_tier' => 1]);
    consentConfigGet(['CF-IPCountry' => 'NL'])->assertJsonPath('collect.utm', false);
});

it('is never kept by a shared cache', function () {
    $response = consentConfigGet()->assertOk();

    expect((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')->not->toContain('public')->not->toContain('no-cache')
        ->and($response->headers->get('Cloudflare-CDN-Cache-Control'))->toBe('no-store')
        ->and($response->headers->get('CDN-Cache-Control'))->toBe('no-store')
        ->and((string) $response->headers->get('Vary'))->toContain('Accept-Language')->toContain('Sec-GPC')->toContain('Cookie')
        ->and($response->headers->get('Content-Type'))->toContain('application/json');
});

it('derives the collect gates from the resolved consent, scroll depth and utm off while not offered', function (string $country, string $cookie, bool $events) {
    if ($cookie !== '') {
        test()->withUnencryptedCookie('fulmo_consent', $cookie);
    }

    consentConfigGet(['CF-IPCountry' => $country])->assertJsonPath('collect', [
        'pageView' => true, 'events' => $events, 'exit' => true, 'scrollDepth' => false, 'utm' => false, 'hashAsPage' => false, 'perf' => false,
        'heatmap' => false, 'forms' => false, 'replay' => false,
    ]);
})->with([
    'eu, no choice' => ['NL', '', false],
    'eu, analytics only' => ['NL', 'v=3&a=1', false],
    'eu, outbound clicks' => ['NL', 'v=3&a=1&om=1', true],
    'eu, downloads' => ['NL', 'v=3&a=1&dl=1', true],
    'eu, everything incl. sd and utm' => ['NL', 'v=3&a=1&sd=1&om=1&dl=1&utm=1&mk=1', true],
    'eu, rejected' => ['NL', 'v=3&a=0&om=0&dl=0', false],
    'no banner (MA), no choice' => ['MA', '', true],
    'no banner (MA), rejected' => ['MA', 'v=3&a=0&om=0&dl=0', false],
    'us opt-out, no choice' => ['US', '', true],
    'strict (DE), no choice' => ['DE', '', false],
]);

it('opens scroll depth and utm when the site offers them and the visitor chose them', function () {
    config(['fulmo-forwarder.consent.categories' => ['a', 'sd', 'om', 'dl', 'utm']]);

    test()->withUnencryptedCookie('fulmo_consent', 'v=3&a=1&sd=1&utm=1');

    consentConfigGet(['CF-IPCountry' => 'NL'])->assertJsonPath('collect', [
        'pageView' => true, 'events' => false, 'exit' => true, 'scrollDepth' => true, 'utm' => true, 'hashAsPage' => false, 'perf' => false,
        'heatmap' => false, 'forms' => false, 'replay' => false,
    ]);
});

it('opens each recording gate only with its switch on and recordings granted', function () {
    config(['fulmo-forwarder.consent.categories' => ['a', 'rec']]);
    test()->withUnencryptedCookie('fulmo_consent', 'v=3&a=1&rec=1');

    consentConfigGet(['CF-IPCountry' => 'NL'])
        ->assertOk()
        ->assertJsonPath('categories', ['a'])
        ->assertJsonPath('collect.heatmap', false)
        ->assertJsonPath('collect.forms', false)
        ->assertJsonPath('collect.replay', false);

    config(['fulmo-forwarder.heatmap.enabled' => true, 'fulmo-forwarder.replay.enabled' => true]);

    consentConfigGet(['CF-IPCountry' => 'NL'])
        ->assertJsonPath('categories', ['a', 'rec'])
        ->assertJsonPath('collect.heatmap', true)
        ->assertJsonPath('collect.forms', false)
        ->assertJsonPath('collect.replay', true)
        ->assertJsonPath('collect.utm', false);

    consentConfigGet(['CF-IPCountry' => 'NL', 'Sec-GPC' => '1'])
        ->assertJsonPath('collect.heatmap', false)
        ->assertJsonPath('collect.replay', false);
});

it('offers a listed rec in the banner only while a recording can happen', function (array $switches, array $categories) {
    config(['fulmo-forwarder.consent.categories' => ['a', 'rec'], ...$switches]);

    consentConfigGet(['CF-IPCountry' => 'NL'])->assertOk()->assertJsonPath('categories', $categories);
})->with([
    'forms on' => [['fulmo-forwarder.forms.enabled' => true], ['a', 'rec']],
    'all recordings off' => [[], ['a']],
    'tracker off' => [['fulmo-forwarder.enabled' => false, 'fulmo-forwarder.heatmap.enabled' => true, 'fulmo-forwarder.forms.enabled' => true, 'fulmo-forwarder.replay.enabled' => true], ['a']],
]);

it('keeps the recording gates shut without an explicit rec choice, also where defaults are on', function (string $country, string $cookie) {
    config([
        'fulmo-forwarder.consent.categories' => ['a', 'rec'],
        'fulmo-forwarder.heatmap.enabled' => true,
        'fulmo-forwarder.forms.enabled' => true,
        'fulmo-forwarder.replay.enabled' => true,
    ]);

    if ($cookie !== '') {
        test()->withUnencryptedCookie('fulmo_consent', $cookie);
    }

    consentConfigGet(['CF-IPCountry' => $country])
        ->assertJsonPath('collect.heatmap', false)
        ->assertJsonPath('collect.forms', false)
        ->assertJsonPath('collect.replay', false);
})->with([
    'us opt-out, no choice' => ['US', ''],
    'no banner (MA), no choice' => ['MA', ''],
    'eu, full word' => ['NL', 'full'],
    'eu, analytics only' => ['NL', 'v=3&a=1'],
    'eu, rec without analytics' => ['NL', 'v=3&a=0&rec=1'],
]);

it('serves label and text for rec in every banner language', function (string $locale) {
    $categories = trans('fulmo::consent_banner.categories', [], $locale);

    expect($categories)->toBeArray()
        ->and($categories['rec']['label'] ?? '')->not->toBe('')
        ->and($categories['rec']['desc'] ?? '')->not->toBe('');
})->with(['en', 'nl', 'de', 'fr']);

it('serves the banner copy in banner.locale with the configured links', function () {
    config([
        'fulmo-forwarder.banner.locale' => 'nl',
        'fulmo-forwarder.banner.privacy_url' => 'https://example.com/privacy',
        'fulmo-forwarder.banner.imprint_url' => 'https://example.com/imprint',
    ]);

    $json = consentConfigGet()->assertOk()->json('translations');

    expect($json['locale'])->toBe('nl')
        ->and($json['strings'])->toMatchArray(trans('fulmo::consent_banner', [], 'nl'))
        ->and($json['strings']['privacy_url'])->toBe('https://example.com/privacy')
        ->and($json['strings']['imprint_url'])->toBe('https://example.com/imprint')
        ->and($json['strings']['forget_url'])->toBe('');
});

it('passes banner.forget_url on to the bundle unchanged', function () {
    config(['fulmo-forwarder.banner.forget_url' => ' https://fulmo.example.com/forget ']);

    consentConfigGet()->assertOk()
        ->assertJsonPath('translations.strings.forget_url', 'https://fulmo.example.com/forget');
});

it('falls back to the application locale, then to English', function () {
    app()->setLocale('de');
    expect(consentConfigGet()->json('translations.locale'))->toBe('de');

    config(['fulmo-forwarder.banner.locale' => 'xx']);
    expect(consentConfigGet()->json('translations.locale'))->toBe('en');
});

it('passes on the accent colour only when it is a #rrggbb value', function (mixed $accent, string $expected) {
    config(['fulmo-forwarder.banner.accent' => $accent]);

    consentConfigGet()->assertOk()->assertJsonPath('accentColor', $expected);
})->with([
    'valid' => ['#6a3fd4', '#6a3fd4'],
    'short form' => ['#fff', ''],
    'a name' => ['red', ''],
    'null' => [null, ''],
]);

it('answers the tracker config with the banner config', function () {
    expect(route('fulmo.config', absolute: false))->toBe('/fulmo/config');

    $this->getJson('/fulmo/config')
        ->assertOk()
        ->assertJsonPath('endpoint', '/e')
        ->assertJsonPath('site', CONSENT_SITE)
        ->assertJsonPath('categories', ['a', 'om', 'dl']);
});

it('limits the config fetches from one address to 120 a minute', function () {
    foreach (range(1, 120) as $ignored) {
        consentConfigGet()->assertOk();
    }

    consentConfigGet()->assertTooManyRequests();

    // Another address has its own budget.
    consentConfigGet(ip: '172.70.1.11')->assertOk();
});

it('serves both config routes while the tracker is disabled', function () {
    config(['fulmo-forwarder.enabled' => false]);

    consentConfigGet()->assertOk()->assertJsonPath('site', CONSENT_SITE);
    consentConfigGet(url: '/fulmo/config')->assertOk();
});

it('answers 404 on both config routes with the consent side and the tracker off', function () {
    config(['fulmo-forwarder.enabled' => false, 'fulmo-forwarder.consent.enabled' => false]);

    consentConfigGet()->assertNotFound();
    consentConfigGet(url: '/fulmo/config')->assertNotFound();
});

it('follows a custom consent prefix and leaves the default path unrouted', function () {
    consentReset();
    $this->refreshApplication();
    consentBoot(['routes.consent_prefix' => 'privacy/banner']);

    expect(route('fulmo.consent.config', absolute: false))->toBe('/privacy/banner/config');

    consentConfigGet(url: '/privacy/banner/config')->assertOk()->assertJsonPath('site', CONSENT_SITE);
    consentConfigGet(url: '/consent/config')->assertNotFound();
});

it('follows a custom tracker prefix for the shared config route', function () {
    consentReset();
    $this->refreshApplication();
    consentBoot(['routes.prefix' => 'stats']);

    consentConfigGet(url: '/stats/config')->assertOk();
    consentConfigGet(url: '/fulmo/config')->assertNotFound();
});

it('strips routes.without_middleware from the POST routes only', function () {
    consentReset();
    $this->refreshApplication();
    consentBoot(['routes.without_middleware' => ['App\\Http\\Middleware\\Probe', '', 7]]);

    expect(Route::getRoutes()->getByName('fulmo.consent.log')->excludedMiddleware())->toBe(['App\\Http\\Middleware\\Probe'])
        ->and(Route::getRoutes()->getByName('fulmo.consent.config')->excludedMiddleware())->toBe([]);
});
