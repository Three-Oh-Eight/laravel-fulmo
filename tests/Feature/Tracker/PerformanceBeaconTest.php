<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use ThreeOhEight\Fulmo\Events\EventBuilder;
use ThreeOhEight\Fulmo\Events\PerformanceFields;

require_once __DIR__.'/helpers.php';

/*
| `type: "perf"` beacons: page speed, only with Analytics consent (tier 1 and
| up) and performance.enabled on, never turned into a tier 0 `load`, and never
| with a session id, tracker id, address or user agent.
*/

const PERFORMANCE_ON = ['fulmo-forwarder.performance.enabled' => true];

afterEach(function () {
    TrustProxies::flushState();
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

/**
 * A perf beacon with the identifiers track.js holds smuggled in.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function performanceBeacon(array $overrides = []): array
{
    return array_merge([
        'type' => 'perf',
        'v' => 1,
        'ts' => now()->getTimestampMs(),
        'path' => '/blog/post',
        'tpl' => 'blog/show',
        'nav' => 'navigate',
        'lcp' => 1800,
        'lcp_load' => 600,
        'cls' => 0.05,
        'sid' => 's_abc123',
        'tid' => 'ab12cd34',
        'ip' => '203.0.113.77',
        'ua' => 'Smuggled/1.0',
        'vh' => 'smuggled-visitor-hash',
    ], $overrides);
}

/** @return list<array{string, array<string, mixed>, array<string, mixed>|null}> */
function performanceFixtureCases(): array
{
    $cases = json_decode((string) file_get_contents(__DIR__.'/../../fixtures/perf_payload_cases.json'), true, flags: JSON_THROW_ON_ERROR);

    return array_map(fn (array $case): array => [$case['name'], $case['input'], $case['expected']], $cases);
}

it('validates each shared fixture case', function (string $name, array $input, ?array $expected) {
    expect(PerformanceFields::validate($input))->toBe($expected);
})->with(performanceFixtureCases());

it('knows the perf type', function () {
    expect(EventBuilder::TYPES)->toContain('perf');
});

it('forwards a tier one perf event without any identifier', function (array $config) {
    trackerBoot([...PERFORMANCE_ON, ...$config]);
    Queue::fake();
    $this->freezeTime();

    trackerPost(performanceBeacon(), 'v=3&a=1', ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Known) Agent/1.0'])->assertNoContent();

    $event = trackerQueuedEvent();

    expect($event)->toBe([
        'endpoint' => '/e',
        's' => TRACKER_SITE,
        'tier' => 1,
        'type' => 'perf',
        'ts' => now()->getTimestampMs(),
        'path' => '/blog/post',
        'received_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
        'country' => null,
        'region' => null,
        'consent_flags' => ['v' => 3, 'a' => 1, 'sd' => 0, 'om' => 0, 'dl' => 0, 'utm' => 0, 'mk' => 0, 'rec' => 0],
        'v' => 1,
        'tpl' => 'blog/show',
        'nav' => 'navigate',
        'lcp' => 1800,
        'cls' => 0.05,
        'lcp_load' => 600,
    ])
        ->and(json_encode($event))->not->toContain(TRACKER_VISITOR_IP)
        ->not->toContain('203.0.113.77')
        ->not->toContain('Known')
        ->not->toContain('Smuggled')
        ->not->toContain('s_abc123')
        ->not->toContain('ab12cd34')
        ->not->toContain('smuggled-visitor-hash');
})->with([
    'hash off' => [[]],
    'hash on' => [TRACKER_HASH_ON],
]);

it('forwards the region and gpc of a tier one perf event', function () {
    trackerBoot(PERFORMANCE_ON);
    Queue::fake();
    trackerTrustProxy();

    trackerPost(performanceBeacon(), 'v=3&a=1', [
        'REMOTE_ADDR' => TRACKER_PROXY_IP,
        'HTTP_X_FORWARDED_FOR' => TRACKER_VISITOR_IP,
        'HTTP_CF_IPCOUNTRY' => 'NL',
        'HTTP_CF_REGION_CODE' => 'ZH',
        'HTTP_SEC_GPC' => '1',
    ])->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray(['type' => 'perf', 'tier' => 1, 'country' => 'NL', 'region' => 'ZH', 'gpc' => true]);
});

it('forwards nothing at tier zero and never turns a perf beacon into a load', function (string $cookie, array $config) {
    trackerBoot([...PERFORMANCE_ON, ...$config]);
    Queue::fake();

    trackerPost(performanceBeacon(), $cookie)->assertNoContent();

    Queue::assertNothingPushed();
})->with([
    'no cookie' => ['', []],
    'rejected' => ['v=3&a=0', []],
    'no cookie, hash on' => ['', TRACKER_HASH_ON],
    'capped by max_tier' => ['v=3&a=1', ['fulmo-forwarder.consent.max_tier' => 0]],
    'analytics not offered' => ['v=3&a=1', ['fulmo-forwarder.consent.categories' => []]],
]);

it('forwards nothing while performance is switched off', function (array $config) {
    trackerBoot($config);
    Queue::fake();

    trackerPost(performanceBeacon(), 'v=3&a=1')->assertNoContent();

    Queue::assertNothingPushed();
})->with([
    'default' => [[]],
    'explicitly off' => [['fulmo-forwarder.performance.enabled' => false]],
]);

it('forwards nothing for a tier one perf beacon without any metric', function () {
    trackerBoot(PERFORMANCE_ON);
    Queue::fake();

    trackerPost(performanceBeacon(['lcp' => 60001, 'cls' => null]), 'v=3&a=1')->assertNoContent();

    Queue::assertNothingPushed();
});

it('drops a perf beacon with a stale timestamp', function () {
    trackerBoot(PERFORMANCE_ON);
    Queue::fake();

    trackerPost(performanceBeacon(['ts' => 1_000]), 'v=3&a=1')->assertNoContent();

    Queue::assertNothingPushed();
});

it('serves collect.perf only with the switch on and analytics granted', function (bool $enabled, string $cookie, bool $perf) {
    trackerBoot(['fulmo-forwarder.performance.enabled' => $enabled]);

    $this->call('GET', '/fulmo/config', [], $cookie === '' ? [] : ['fulmo_consent' => $cookie], [], ['REMOTE_ADDR' => TRACKER_VISITOR_IP, 'HTTP_ACCEPT' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('collect.perf', $perf);
})->with([
    'on, granted' => [true, 'v=3&a=1', true],
    'on, no choice' => [true, '', false],
    'on, rejected' => [true, 'v=3&a=0', false],
    'off, granted' => [false, 'v=3&a=1', false],
]);
