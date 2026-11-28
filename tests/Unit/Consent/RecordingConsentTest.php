<?php

declare(strict_types=1);

use ThreeOhEight\Fulmo\Consent\ConsentCategories;
use ThreeOhEight\Fulmo\Consent\ConsentCookie;
use ThreeOhEight\Fulmo\Consent\ConsentFlags;
use ThreeOhEight\Fulmo\Consent\ConsentGeo;

beforeEach(fn () => config(['fulmo-forwarder.enabled' => true, 'fulmo-forwarder.heatmap.enabled' => true]));

it('offers a listed rec only while at least one recording is switched on', function (array $switches, bool $offered) {
    config([
        'fulmo-forwarder.consent.categories' => ['a', 'rec'],
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.heatmap.enabled' => false,
        'fulmo-forwarder.forms.enabled' => false,
        'fulmo-forwarder.replay.enabled' => false,
        ...$switches,
    ]);

    expect(ConsentCategories::isOffered('rec'))->toBe($offered)
        ->and(ConsentCategories::offered())->toBe($offered ? ['a', 'rec'] : ['a'])
        ->and(ConsentFlags::flags(new ConsentGeo('NL', null), false, 'v=3&a=1&rec=1')['rec'])->toBe($offered ? 1 : 0)
        ->and(ConsentFlags::recordingsGranted(new ConsentGeo('NL', null), false, 'v=3&a=1&rec=1'))->toBe($offered);
})->with([
    'heatmap on' => [['fulmo-forwarder.heatmap.enabled' => true], true],
    'forms on' => [['fulmo-forwarder.forms.enabled' => true], true],
    'replay on' => [['fulmo-forwarder.replay.enabled' => true], true],
    'all off' => [[], false],
    'tracker off' => [['fulmo-forwarder.enabled' => false, 'fulmo-forwarder.heatmap.enabled' => true, 'fulmo-forwarder.forms.enabled' => true, 'fulmo-forwarder.replay.enabled' => true], false],
]);

it('knows rec as a category that is offered only when the site lists it', function () {
    expect(ConsentCategories::ALL)->toContain('rec')
        ->and(ConsentCategories::DEFAULT)->not->toContain('rec')
        ->and(ConsentCategories::isOffered('rec'))->toBeFalse();

    config(['fulmo-forwarder.consent.categories' => ['rec', 'a', 'mk']]);
    expect(ConsentCategories::offered())->toBe(['a', 'mk', 'rec']);

    config(['fulmo-forwarder.consent.never_offered' => ['rec']]);
    expect(ConsentCategories::isOffered('rec'))->toBeFalse();
});

it('reads rec from the cookie only when stated as 1', function (?string $cookie, ?bool $rec) {
    expect(ConsentCookie::flags($cookie)['rec'] ?? null)->toBe($rec);
})->with([
    'no cookie' => [null, null],
    'granted' => ['v=3&a=1&rec=1', true],
    'refused' => ['v=3&a=1&rec=0', false],
    'absent' => ['v=3&a=1&utm=1&mk=1', false],
    'word full' => ['full', false],
    'legacy integer' => ['2', false],
    'url encoded' => ['v%3D3%26a%3D1%26rec%3D1', true],
]);

it('grants recordings only for offered rec, a=1, rec=1, no GPC and a policy that permits tier 2', function (bool $offered, int $a, int $rec, bool $gpc, int $maxTier) {
    config([
        'fulmo-forwarder.consent.categories' => $offered ? ['a', 'rec'] : ['a'],
        'fulmo-forwarder.consent.max_tier' => $maxTier,
    ]);

    $cookie = "v=3&a={$a}&rec={$rec}";
    $expected = $offered && $a === 1 && $rec === 1 && ! $gpc && $maxTier === 2;

    expect(ConsentFlags::recordingsGranted(new ConsentGeo('NL', null), $gpc, $cookie))->toBe($expected);
})->with([
    'offered' => true,
    'not offered' => false,
])->with([
    'a=1' => 1,
    'a=0' => 0,
])->with([
    'rec=1' => 1,
    'rec=0' => 0,
])->with([
    'no gpc' => false,
    'gpc' => true,
])->with([
    'max tier 2' => 2,
    'max tier 1' => 1,
    'max tier 0' => 0,
]);

it('grants recordings independent of utm', function () {
    config(['fulmo-forwarder.consent.categories' => ['a', 'rec']]);

    expect(ConsentFlags::recordingsGranted(new ConsentGeo('NL', null), false, 'v=3&a=1&utm=0&rec=1'))->toBeTrue()
        ->and(ConsentFlags::tier(new ConsentGeo('NL', null), false, 'v=3&a=1&utm=0&rec=1'))->toBe(1);
});

it('never grants recordings without Analytics offered or from a non-granular cookie', function () {
    config(['fulmo-forwarder.consent.categories' => ['rec']]);
    expect(ConsentFlags::recordingsGranted(new ConsentGeo('NL', null), false, 'v=3&a=1&rec=1'))->toBeFalse();

    config(['fulmo-forwarder.consent.categories' => ['a', 'utm', 'rec']]);
    expect(ConsentFlags::recordingsGranted(new ConsentGeo('NL', null), false, 'full'))->toBeFalse()
        ->and(ConsentFlags::recordingsGranted(new ConsentGeo('NL', null), false, '2'))->toBeFalse();
});

it('never yields rec=1 or a grant from a strategy default', function (?string $country, ?string $region) {
    config(['fulmo-forwarder.consent.categories' => ['a', 'sd', 'om', 'dl', 'utm', 'mk', 'rec']]);
    $geo = new ConsentGeo($country, $region);

    expect(ConsentFlags::flags($geo, false, null)['rec'])->toBe(0)
        ->and(ConsentFlags::recordingsGranted($geo, false, null))->toBeFalse()
        ->and(ConsentFlags::flags($geo, false, 'v=3&a=1')['rec'])->toBe(0)
        ->and(ConsentFlags::recordingsGranted($geo, false, 'v=3&a=1'))->toBeFalse();
})->with([
    'us opt-out' => ['US', 'CA'],
    'us without state' => ['US', null],
    'notice only' => ['JP', null],
    'default' => ['MA', null],
    'eu' => ['NL', null],
    'strict' => ['DE', null],
    'unknown geo' => [null, null],
]);

it('emits rec in the flags, forced 0 without a=1, under GPC or while not offered', function (array $categories, string $cookie, bool $gpc, int $rec) {
    config(['fulmo-forwarder.consent.categories' => $categories]);

    $flags = ConsentFlags::flags(new ConsentGeo('NL', null), $gpc, $cookie);

    expect($flags)->toHaveKey('rec')
        ->and($flags['rec'])->toBe($rec)
        ->and(array_keys($flags))->toBe(['v', 'a', 'sd', 'om', 'dl', 'utm', 'mk', 'rec']);
})->with([
    'granted' => [['a', 'rec'], 'v=3&a=1&rec=1', false, 1],
    'refused' => [['a', 'rec'], 'v=3&a=1&rec=0', false, 0],
    'absent' => [['a', 'rec'], 'v=3&a=1', false, 0],
    'without analytics' => [['a', 'rec'], 'v=3&a=0&rec=1', false, 0],
    'under gpc' => [['a', 'rec'], 'v=3&a=1&rec=1', true, 0],
    'not offered' => [['a'], 'v=3&a=1&rec=1', false, 0],
    'analytics not offered' => [['rec'], 'v=3&a=1&rec=1', false, 0],
]);
