<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use ThreeOhEight\Fulmo\Consent\ConsentCategories;
use ThreeOhEight\Fulmo\Consent\ConsentCookie;
use ThreeOhEight\Fulmo\Consent\ConsentFlags;
use ThreeOhEight\Fulmo\Consent\ConsentGeo;
use ThreeOhEight\Fulmo\Consent\ConsentStrategy;

afterEach(fn () => Request::setTrustedProxies([], -1));

it('reads the tier from every cookie form', function (?string $cookie, ?int $tier) {
    expect(ConsentCookie::tier($cookie))->toBe($tier);
})->with([
    'none given' => [null, null],
    'empty' => ['', null],
    'full' => ['full', 2],
    'basic' => ['basic', 1],
    'none' => ['none', 0],
    'granular analytics' => ['v=3&a=1', 1],
    'granular utm' => ['v=3&a=1&utm=1', 2],
    'granular rejected' => ['v=3&a=0&utm=1', 0],
    'url encoded' => ['v%3D3%26a%3D1', 1],
    'legacy integer' => ['2', 2],
    'lenient parseInt' => ['1x', 1],
    'garbage' => ['abc', null],
]);

it('keeps mk unset for a pre-mk cookie that grants analytics, never after a rejection', function () {
    expect(ConsentCookie::flags('v=3&a=1')['mk'])->toBeNull()
        ->and(ConsentCookie::flags('v=3&a=0')['mk'])->toBeFalse()
        ->and(ConsentCookie::flags('full')['mk'])->toBeFalse()
        ->and(ConsentCookie::flags('v=3&a=1&mk=1')['mk'])->toBeTrue()
        ->and(ConsentCookie::flags(null))->toBeNull();
});

it('lists categories in canonical order, honouring never_offered', function () {
    config([
        'fulmo-forwarder.consent.categories' => ['mk', 'dl', 'a', 'a', 'nope'],
        'fulmo-forwarder.consent.never_offered' => ['mk'],
    ]);

    expect(ConsentCategories::offered())->toBe(['a', 'dl'])
        ->and(ConsentCategories::isOffered('mk'))->toBeFalse()
        ->and(ConsentCategories::isOffered('dl'))->toBeTrue();
});

it('caps the tier at consent.max_tier, clamped to 0..2', function (mixed $max, int $tier) {
    config([
        'fulmo-forwarder.consent.categories' => ['a', 'utm'],
        'fulmo-forwarder.consent.max_tier' => $max,
    ]);

    expect(ConsentFlags::tier(new ConsentGeo(null, null), false, 'full'))->toBe($tier);
})->with([
    'uncapped' => [2, 2],
    'one' => [1, 1],
    'zero' => [0, 0],
    'above range' => [9, 2],
    'below range' => [-3, 0],
    'not numeric' => ['x', 2],
]);

it('caps the tier by what the site offers, before max_tier', function () {
    config(['fulmo-forwarder.consent.categories' => ['om']]);
    expect(ConsentFlags::tier(new ConsentGeo(null, null), false, 'full'))->toBe(0);

    config(['fulmo-forwarder.consent.categories' => ['a']]);
    expect(ConsentFlags::tier(new ConsentGeo(null, null), false, 'full'))->toBe(1);
});

it('lets GPC cap a US visitor at tier 1 and nobody else', function () {
    expect(ConsentStrategy::tier('US', 'CA', true, 'full'))->toBe(1)
        ->and(ConsentStrategy::tier('NL', null, true, 'full'))->toBe(2)
        ->and(ConsentStrategy::tier('NL', null, false, null))->toBe(0)
        ->and(ConsentStrategy::tier('US', 'CA', false, null))->toBe(1);
});

it('believes geo headers only from a trusted proxy and only by the configured names', function () {
    Request::setTrustedProxies(['172.70.0.0/13'], Request::HEADER_X_FORWARDED_FOR);

    $make = fn (string $peer, array $headers): Request => Request::create('/', 'GET', server: [
        'REMOTE_ADDR' => $peer,
        ...collect($headers)->mapWithKeys(fn (string $v, string $k): array => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all(),
    ]);

    $trusted = ConsentGeo::fromRequest($make('172.70.1.1', ['CF-IPCountry' => 'us', 'CF-Region-Code' => 'ca']));
    $direct = ConsentGeo::fromRequest($make('198.51.100.7', ['CF-IPCountry' => 'us', 'CF-Region-Code' => 'ca']));

    expect([$trusted->country, $trusted->region])->toBe(['US', 'CA'])
        ->and([$direct->country, $direct->region])->toBe([null, null]);

    config(['fulmo-forwarder.consent.trusted_geo_headers' => ['country' => 'X-Geo', 'region' => '']]);
    $renamed = ConsentGeo::fromRequest($make('172.70.1.1', ['CF-IPCountry' => 'US', 'X-Geo' => 'NL', 'CF-Region-Code' => 'NH']));

    expect([$renamed->country, $renamed->region])->toBe(['NL', null]);
});

it('recomputes the memoised geo when a header value, the peer or proxy trust changes on the same request', function () {
    Request::setTrustedProxies(['172.70.0.0/13'], Request::HEADER_X_FORWARDED_FOR);

    $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => '172.70.1.1', 'HTTP_CF_IPCOUNTRY' => 'NL', 'HTTP_CF_REGION_CODE' => 'NH']);

    expect(ConsentGeo::fromRequest($request)->country)->toBe('NL');

    $request->headers->set('CF-IPCountry', 'DE');
    expect(ConsentGeo::fromRequest($request)->country)->toBe('DE');

    $request->headers->set('CF-Region-Code', 'BY');
    expect(ConsentGeo::fromRequest($request)->region)->toBe('BY');

    $request->server->set('REMOTE_ADDR', '198.51.100.7');
    expect(ConsentGeo::fromRequest($request)->country)->toBeNull();

    $request->server->set('REMOTE_ADDR', '172.70.1.1');
    expect(ConsentGeo::fromRequest($request)->country)->toBe('DE');

    Request::setTrustedProxies([], -1);
    expect(ConsentGeo::fromRequest($request)->country)->toBeNull();
});
