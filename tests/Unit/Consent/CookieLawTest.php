<?php

declare(strict_types=1);

use ThreeOhEight\Fulmo\Consent\CookieLaw;

const COOKIE_LAW_EEA = [
    'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'FI', 'FR', 'DE', 'GR', 'HU', 'IS', 'IE',
    'IT', 'LV', 'LI', 'LT', 'LU', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
];

it('names a law for exactly the 29 EEA countries (Estonia excluded)', function () {
    expect(COOKIE_LAW_EEA)->toHaveCount(29)
        ->and(array_keys(CookieLaw::NAMES))->toEqualCanonicalizing(COOKIE_LAW_EEA);
});

it('has no label for Estonia', function () {
    expect(CookieLaw::label('EE', 'en'))->toBeNull();
});

it('builds the Dutch label for NL', function () {
    expect(CookieLaw::label('NL', 'nl'))->toBe('Van toepassing: Telecommunicatiewet en de AVG');
});

it('gives a label in every locale to every EEA country', function (string $locale) {
    foreach (COOKIE_LAW_EEA as $code) {
        $label = CookieLaw::label($code, $locale);

        expect($label)->toBeString()->not->toBeEmpty()
            ->and($label)->toContain(CookieLaw::NAMES[$code])
            ->and($label)->not->toContain(':law');
    }
})->with(['en', 'nl', 'de', 'fr']);

it('names the GDPR in the locale of the request', function (string $locale, string $gdpr) {
    expect(CookieLaw::label('DE', $locale))->toContain($gdpr)->toContain(CookieLaw::NAMES['DE']);
})->with([
    'en' => ['en', 'GDPR'],
    'nl' => ['nl', 'AVG'],
    'de' => ['de', 'DSGVO'],
    'fr' => ['fr', 'RGPD'],
]);

it('accepts lower case and padded input', function () {
    expect(CookieLaw::label('nl', 'nl'))->toBe(CookieLaw::label('NL', 'nl'))
        ->and(CookieLaw::label(' de ', 'en'))->toBe(CookieLaw::label('DE', 'en'));
});

it('returns null for a null, empty, unknown or non-EEA country', function (?string $country) {
    expect(CookieLaw::label($country, 'en'))->toBeNull();
})->with([
    'null' => [null],
    'empty' => [''],
    'unknown' => ['XX'],
    'tor' => ['T1'],
    'us' => ['US'],
    'gb' => ['GB'],
    'ch' => ['CH'],
    'too long' => ['NLD'],
]);
