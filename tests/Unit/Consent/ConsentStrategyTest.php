<?php

declare(strict_types=1);

use ThreeOhEight\Fulmo\Consent\ConsentStrategy;

/*
| ConsentStrategy::resolve(): the regional rules, then the
| fulmo-forwarder.consent.minimum_strategy floor on top.
*/

const STRATEGY_RESOLVE_CASES = [
    'eu (NL)' => ['NL', null, ConsentStrategy::EuStandard],
    'eu with a region (NL, NH)' => ['NL', 'NH', ConsentStrategy::EuStandard],
    'eea (NO)' => ['NO', null, ConsentStrategy::EuStandard],
    'strict (DE)' => ['DE', null, ConsentStrategy::StrictOptin],
    'strict (KR)' => ['KR', null, ConsentStrategy::StrictOptin],
    'us opt-out state (CA)' => ['US', 'CA', ConsentStrategy::UsOptout],
    'us opt-out state, lower case (tx)' => ['US', 'tx', ConsentStrategy::UsOptout],
    'us without a state' => ['US', null, ConsentStrategy::UsOptout],
    'us other state (NY)' => ['US', 'NY', ConsentStrategy::Default],
    'notice only (JP)' => ['JP', null, ConsentStrategy::NoticeOnly],
    'notice only (AU)' => ['AU', null, ConsentStrategy::NoticeOnly],
    'default (MA)' => ['MA', null, ConsentStrategy::Default],
    'unknown (XX)' => ['XX', null, ConsentStrategy::StrictOptin],
    'tor (T1)' => ['T1', null, ConsentStrategy::StrictOptin],
    'no country' => [null, null, ConsentStrategy::StrictOptin],
    'guadeloupe (GP)' => ['GP', null, ConsentStrategy::EuStandard],
    'martinique (MQ)' => ['MQ', null, ConsentStrategy::EuStandard],
    'french guiana (GF)' => ['GF', null, ConsentStrategy::EuStandard],
    'reunion (RE)' => ['RE', null, ConsentStrategy::EuStandard],
    'mayotte (YT)' => ['YT', null, ConsentStrategy::EuStandard],
    'saint martin (MF)' => ['MF', null, ConsentStrategy::EuStandard],
    'aland (AX)' => ['AX', null, ConsentStrategy::EuStandard],
    'saint barthelemy (BL), not EU territory' => ['BL', null, ConsentStrategy::Default],
    'saint pierre and miquelon (PM), not EU territory' => ['PM', null, ConsentStrategy::Default],
];

/**
 * The resolve cases crossed with every floor and the strategy expected under it.
 *
 * @return array<string, array{?string, ?string, string, ConsentStrategy}>
 */
function strategyFloorCases(): array
{
    $cases = [];

    foreach (STRATEGY_RESOLVE_CASES as $name => [$country, $region, $regional]) {
        foreach (ConsentStrategy::cases() as $floor) {
            $expected = $floor->strictness() > $regional->strictness() ? $floor : $regional;
            $cases[$name.', floor '.$floor->value] = [$country, $region, $floor->value, $expected];
        }
    }

    return $cases;
}

it('resolves the regional strategy without a floor', function (?string $country, ?string $region, ConsentStrategy $expected) {
    config(['fulmo-forwarder.consent.minimum_strategy' => null]);

    expect(ConsentStrategy::resolve($country, $region))->toBe($expected)
        ->and(ConsentStrategy::regional($country, $region))->toBe($expected);
})->with(STRATEGY_RESOLVE_CASES);

it('resolves the stricter of the regional strategy and the floor', function (?string $country, ?string $region, string $floor, ConsentStrategy $expected) {
    config(['fulmo-forwarder.consent.minimum_strategy' => $floor]);

    expect(ConsentStrategy::resolve($country, $region))->toBe($expected);
})->with(strategyFloorCases());

it('orders the strategies strict_optin, eu_standard, us_optout, notice_only, default', function () {
    $ordered = [
        ConsentStrategy::StrictOptin,
        ConsentStrategy::EuStandard,
        ConsentStrategy::UsOptout,
        ConsentStrategy::NoticeOnly,
        ConsentStrategy::Default,
    ];

    $sorted = ConsentStrategy::cases();
    usort($sorted, fn (ConsentStrategy $a, ConsentStrategy $b): int => $b->strictness() <=> $a->strictness());

    expect($sorted)->toBe($ordered)
        ->and(ConsentStrategy::Default->atLeast(ConsentStrategy::EuStandard))->toBe(ConsentStrategy::EuStandard)
        ->and(ConsentStrategy::StrictOptin->atLeast(ConsentStrategy::EuStandard))->toBe(ConsentStrategy::StrictOptin);
});

it('reads the floor from the option, trimmed and case folded', function (mixed $configured, ?ConsentStrategy $expected) {
    config(['fulmo-forwarder.consent.minimum_strategy' => $configured]);

    expect(ConsentStrategy::minimum())->toBe($expected);
})->with([
    'unset' => [null, null],
    'empty' => ['', null],
    'blank' => ['  ', null],
    'eu_standard' => ['eu_standard', ConsentStrategy::EuStandard],
    'upper case, padded' => [' EU_STANDARD ', ConsentStrategy::EuStandard],
    'default' => ['default', ConsentStrategy::Default],
]);

it('fails closed to strict_optin for an invalid floor', function (mixed $configured) {
    config(['fulmo-forwarder.consent.minimum_strategy' => $configured]);

    expect(ConsentStrategy::minimum())->toBe(ConsentStrategy::StrictOptin)
        ->and(ConsentStrategy::resolve('US', 'NY'))->toBe(ConsentStrategy::StrictOptin)
        ->and(ConsentStrategy::resolve('NL', null))->toBe(ConsentStrategy::StrictOptin);
})->with([
    'typo' => ['eu-standard'],
    'unknown name' => ['gdpr'],
    'wire alias' => ['optin'],
    'true' => [true],
    'false' => [false],
    'number' => [3],
    'array' => [['eu_standard']],
]);

it('takes the default tier from the floored strategy, GPC still capping a US visitor', function () {
    config(['fulmo-forwarder.consent.minimum_strategy' => null]);

    expect(ConsentStrategy::tier('US', 'NY', false, null))->toBe(1)
        ->and(ConsentStrategy::tier('JP', null, false, null))->toBe(1);

    config(['fulmo-forwarder.consent.minimum_strategy' => 'eu_standard']);

    expect(ConsentStrategy::tier('US', 'NY', false, null))->toBe(0)
        ->and(ConsentStrategy::tier('JP', null, false, null))->toBe(0)
        ->and(ConsentStrategy::tier('MA', null, false, null))->toBe(0)
        // A stored choice still counts, and GPC still caps a US visitor.
        ->and(ConsentStrategy::tier('US', 'CA', false, 'full'))->toBe(2)
        ->and(ConsentStrategy::tier('US', 'CA', true, 'full'))->toBe(1);
});

it('requires consent for the opt-in strategies only', function () {
    expect(ConsentStrategy::StrictOptin->requiresConsent())->toBeTrue()
        ->and(ConsentStrategy::EuStandard->requiresConsent())->toBeTrue()
        ->and(ConsentStrategy::UsOptout->requiresConsent())->toBeFalse()
        ->and(ConsentStrategy::NoticeOnly->requiresConsent())->toBeFalse()
        ->and(ConsentStrategy::Default->requiresConsent())->toBeFalse();
});

it('reports the new EU regions as the EU region, BL and PM not', function () {
    foreach (['GP', 'MQ', 'GF', 'RE', 'YT', 'MF', 'AX'] as $code) {
        expect(ConsentStrategy::region($code))->toBe('EU');
    }

    expect(ConsentStrategy::region('BL'))->toBe('OTHER')
        ->and(ConsentStrategy::region('PM'))->toBe('OTHER');
});
