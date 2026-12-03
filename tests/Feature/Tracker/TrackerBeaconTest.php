<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use ThreeOhEight\Fulmo\Events\EventBuilder;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;

require_once __DIR__.'/helpers.php';

/*
| The tracker beacon endpoint: each track.js beacon is slimmed field by field
| at the visitor's consent tier and handed to ForwardEvent. The visitor's
| address and user agent travel at tier zero only.
*/

afterEach(function () {
    TrustProxies::flushState();
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

/** Server variables of a request that came through the trusted proxy. */
function trackerViaProxy(array $extra = []): array
{
    trackerTrustProxy();

    return [
        'REMOTE_ADDR' => TRACKER_PROXY_IP,
        'HTTP_X_FORWARDED_FOR' => TRACKER_VISITOR_IP,
        'HTTP_CF_IPCOUNTRY' => 'NL',
        ...$extra,
    ];
}

it('queues a slimmed tier one event and answers 204', function () {
    trackerBoot();
    Queue::fake();
    $this->freezeTime();

    $response = trackerPost(trackerBeacon(), 'v=3&a=1', trackerViaProxy())->assertNoContent();

    expect(collect($response->headers->getCookies())->map->getName()->all())->not->toContain(config('session.cookie'))
        ->and(trackerQueuedEvent())->toBe([
            'endpoint' => '/e',
            's' => TRACKER_SITE,
            'tier' => 1,
            'type' => 'page_view',
            'ts' => now()->getTimestampMs(),
            'path' => '/blog/post',
            'received_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'country' => 'NL',
            'region' => null,
            'consent_flags' => ['v' => 3, 'a' => 1, 'sd' => 0, 'om' => 0, 'dl' => 0, 'utm' => 0, 'mk' => 0, 'rec' => 0],
            'tid' => 'ab12cd34',
            'url' => '/blog/post?q=term',
            'ref' => 'https://www.example.org',
            'sid' => 's_abc123',
            'browser' => 'Firefox',
            'browser_version' => '133',
            'os' => 'macOS',
            'device' => 'desktop',
            'qs' => ['q' => 'term'],
            'utm' => ['source' => 'news', 'medium' => 'mail'],
        ]);
});

it('uses the configured site as `s`, whatever the beacon query says', function () {
    trackerBoot(['fulmo-forwarder.site' => 'configured.example.com']);
    Queue::fake();

    trackerPost(trackerBeacon(['s' => 'other.example.net']), 'v=3&a=1', uri: '/fulmo/e?s=whatever.example.org')->assertNoContent();

    expect(trackerQueuedEvent()['s'])->toBe('configured.example.com');
});

it('forwards no country for forged proxy headers sent straight to the origin', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), 'v=3&a=1', ['REMOTE_ADDR' => '198.51.100.50', 'HTTP_CF_IPCOUNTRY' => 'NL', 'HTTP_CF_REGION_CODE' => 'ZH'])->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray(['country' => null, 'region' => null]);
});

it('forwards the proxy country only when it names a real country, at every tier', function (string $header, ?string $country, string $cookie) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), $cookie, trackerViaProxy(['HTTP_CF_IPCOUNTRY' => $header, 'HTTP_CF_REGION_CODE' => 'ZH']))->assertNoContent();

    $event = trackerQueuedEvent();

    // The subdivision only travels with a tier 1 or higher beacon.
    expect($event)->toMatchArray(['country' => $country, 'region' => $event['tier'] >= 1 ? 'ZH' : null]);
})->with([
    'dutch' => ['NL', 'NL'],
    'lower case, padded' => [' de ', 'DE'],
    'empty' => ['', null],
    'unknown' => ['XX', null],
    'tor' => ['T1', null],
    'garbage' => ['<script>', null],
    'reserved code' => ['EU', null],
])->with([
    'with analytics consent' => ['v=3&a=1'],
    'without consent' => [''],
]);

it('trims each event to the tier of the visitor strategy', function (?string $country, ?string $region, string $cookie, bool $gpc, int $tier) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), $cookie, trackerViaProxy(array_filter([
        'HTTP_CF_IPCOUNTRY' => $country ?? '',
        'HTTP_CF_REGION_CODE' => $region ?? '',
        'HTTP_SEC_GPC' => $gpc ? '1' : '',
    ])))->assertNoContent();

    $event = trackerQueuedEvent();

    expect($event['tier'])->toBe($tier)
        ->and($event['type'])->toBe($tier === 0 ? 'load' : 'page_view')
        ->and(array_key_exists('sid', $event))->toBe($tier >= 1)
        ->and($event['consent_flags']['a'])->toBe($tier >= 1 ? 1 : 0);
})->with([
    'eu (NL), no choice' => ['NL', null, '', false, 0],
    'eu (NL), accepted' => ['NL', null, 'v=3&a=1&om=1&dl=1', false, 1],
    'eu (NL), rejected' => ['NL', null, 'v=3&a=0', false, 0],
    'strict (DE), no choice' => ['DE', null, '', false, 0],
    'strict (DE), accepted' => ['DE', null, 'v=3&a=1', false, 1],
    'us opt-out state, no choice' => ['US', 'CA', '', false, 1],
    'us without a state, no choice' => ['US', null, '', false, 1],
    'us without a state, rejected' => ['US', null, 'v=3&a=0', false, 0],
    'us, everything granted and GPC' => ['US', 'CA', 'full', true, 1],
    'us other state (NY), no choice' => ['US', 'NY', '', false, 1],
    'no banner (MA), no choice' => ['MA', null, '', false, 1],
    'no banner (MA), rejected' => ['MA', null, 'v=3&a=0', false, 0],
    'notice only (JP), no choice' => ['JP', null, '', false, 1],
    'tor (T1), no choice' => ['T1', null, '', false, 0],
    'unknown (XX), no choice' => ['XX', null, '', false, 0],
    'no geo header, no choice' => [null, null, '', false, 0],
    'no geo header, accepted' => [null, null, 'v=3&a=1', false, 1],
]);

it('sends the strategy defaults for the offered categories without a choice', function (string $country, int $on) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), '', trackerViaProxy(['HTTP_CF_IPCOUNTRY' => $country]))->assertNoContent();

    expect(trackerQueuedEvent()['consent_flags'])
        ->toBe(['v' => 3, 'a' => $on, 'sd' => 0, 'om' => $on, 'dl' => $on, 'utm' => 0, 'mk' => 0, 'rec' => 0]);
})->with([
    'opt-in (NL)' => ['NL', 0],
    'strict opt-in (DE)' => ['DE', 0],
    'opt-out (US)' => ['US', 1],
    'no banner (MA)' => ['MA', 1],
]);

/**
 * The tier Fulmo derives from a sent event: `a` and `utm` decide, GPC caps a US
 * visitor at 1.
 *
 * @param  array<string, mixed>  $event
 */
function trackerDerivedTier(array $event): int
{
    $flags = $event['consent_flags'];
    $tier = $flags['a'] !== 1 ? 0 : ($flags['utm'] === 1 ? 2 : 1);

    return ($event['gpc'] ?? false) === true && $event['country'] === 'US' ? min($tier, 1) : $tier;
}

it('sends flags from which Fulmo derives the tier the event was trimmed to', function (string $country, string $cookie, bool $gpc) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), $cookie, trackerViaProxy(['HTTP_CF_IPCOUNTRY' => $country, ...($gpc ? ['HTTP_SEC_GPC' => '1'] : [])]))->assertNoContent();

    $event = trackerQueuedEvent();

    expect(trackerDerivedTier($event))->toBe($event['tier']);
})->with(['US', 'JP', 'NL', 'DE'])->with([
    'no cookie' => [''],
    'everything granted' => ['v=3&a=1&sd=1&om=1&dl=1&utm=1&mk=1'],
    'analytics only' => ['v=3&a=1'],
    'rejected' => ['v=3&a=0'],
    'word full' => ['full'],
])->with([
    'without GPC' => [false],
    'with GPC' => [true],
]);

it('never puts a cookie, the address, a region or the user agent in a tier one payload', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), 'v=3&a=1', trackerViaProxy(['HTTP_COOKIE' => 'app_session=s3cr3t']))->assertNoContent();

    $body = json_encode(trackerQueuedEvent());

    expect($body)->not->toContain('TestAgent')
        ->not->toContain('Smuggled')
        ->not->toContain(TRACKER_PROXY_IP)
        ->not->toContain('198.51.100')
        ->not->toContain('203.0.113')
        ->not->toContain('fulmo_consent')
        ->not->toContain('s3cr3t')
        ->not->toContain('1440x900')
        ->not->toContain('Europe/Amsterdam')
        ->not->toContain('en-GB')
        ->not->toContain('"token"')
        ->not->toContain('"state"')
        ->not->toContain('"gpc"')
        ->not->toContain('"lang"')
        ->not->toContain('"scr"')
        ->not->toContain('smuggled-visitor-hash');
});

it('drops identifying data at tier zero, without a cookie or after a rejection', function (string $cookie) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), $cookie)->assertNoContent();

    $event = trackerQueuedEvent();

    expect($event['tier'])->toBe(0)
        ->and($event['type'])->toBe('load')
        ->and(array_keys($event))->toBe(['endpoint', 's', 'tier', 'type', 'ts', 'path', 'received_at', 'country', 'region', 'consent_flags', 'utm'])
        ->and($event['utm'])->toBe(['source' => 'news', 'medium' => 'mail'])
        ->and($event['consent_flags'])->toBe(['v' => 3, 'a' => 0, 'sd' => 0, 'om' => 0, 'dl' => 0, 'utm' => 0, 'mk' => 0, 'rec' => 0]);
})->with([
    'no cookie' => [''],
    'rejected' => ['v=3&a=0'],
    'word none' => ['none'],
    'unreadable' => ['garbage'],
]);

it('adds the address and the user agent to the tier zero keys when the hash is on', function () {
    trackerBoot(TRACKER_HASH_ON);
    Queue::fake();

    trackerPost(trackerBeacon())->assertNoContent();

    expect(array_keys(trackerQueuedEvent()))->toBe(['endpoint', 's', 'tier', 'type', 'ts', 'path', 'received_at', 'country', 'region', 'consent_flags', 'ip', 'ua', 'utm']);
});

it('sends the address and the user agent at tier zero when the hash is on', function () {
    trackerBoot(TRACKER_HASH_ON);
    Queue::fake();

    trackerPost(trackerBeacon(), '', ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Known) Agent/1.0'])->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray([
        'tier' => 0,
        'ip' => TRACKER_VISITOR_IP,
        'ua' => 'Mozilla/5.0 (Known) Agent/1.0',
    ]);
});

it('sends the visitor address behind a trusted proxy, not the proxy', function () {
    trackerBoot(TRACKER_HASH_ON);
    Queue::fake();

    trackerPost(trackerBeacon(), '', trackerViaProxy())->assertNoContent();

    expect(trackerQueuedEvent()['ip'])->toBe(TRACKER_VISITOR_IP);
});

it('sends the connecting address when the forwarded header comes from an untrusted peer', function () {
    trackerBoot(TRACKER_HASH_ON);
    Queue::fake();

    trackerPost(trackerBeacon(), '', ['HTTP_X_FORWARDED_FOR' => '203.0.113.200'])->assertNoContent();

    expect(trackerQueuedEvent()['ip'])->toBe(TRACKER_VISITOR_IP);
});

it('sends an IPv6 address unchanged', function () {
    trackerBoot(TRACKER_HASH_ON);
    Queue::fake();

    trackerPost(trackerBeacon(), '', ['REMOTE_ADDR' => '2001:db8::1'])->assertNoContent();

    expect(trackerQueuedEvent()['ip'])->toBe('2001:db8::1');
});

it('drops an address that fails FILTER_VALIDATE_IP but keeps the event', function (string $address) {
    trackerBoot(TRACKER_HASH_ON);
    Queue::fake();

    trackerPost(trackerBeacon(), '', ['REMOTE_ADDR' => $address])->assertNoContent();

    $event = trackerQueuedEvent();

    expect($event)->not->toHaveKey('ip')
        ->and($event)->toHaveKey('ua')
        ->and($event['tier'])->toBe(0);
})->with([
    'text' => ['not-an-ip'],
    'out of range' => ['999.1.1.1'],
    'empty' => [''],
]);

it('leaves out a missing user agent', function () {
    trackerBoot(TRACKER_HASH_ON);
    Queue::fake();

    trackerPost(trackerBeacon(), '', ['HTTP_USER_AGENT' => ''])->assertNoContent();

    expect(trackerQueuedEvent())->not->toHaveKey('ua')->toHaveKey('ip');
});

it('cuts a tier zero user agent at 512 characters', function () {
    trackerBoot(TRACKER_HASH_ON);
    Queue::fake();

    trackerPost(trackerBeacon(), '', ['HTTP_USER_AGENT' => str_repeat('a', 600)])->assertNoContent();

    expect(trackerQueuedEvent()['ua'])->toBe(str_repeat('a', EventBuilder::MAX_USER_AGENT_LENGTH))
        ->and(EventBuilder::MAX_USER_AGENT_LENGTH)->toBe(512);
});

it('sends neither the address nor the user agent at tier one or two, even with the hash on', function (string $cookie, array $config, int $tier) {
    trackerBoot([...TRACKER_HASH_ON, ...$config]);
    Queue::fake();

    trackerPost(trackerBeacon(), $cookie)->assertNoContent();

    $event = trackerQueuedEvent();

    expect($event['tier'])->toBe($tier)
        ->and($event)->not->toHaveKey('ip')
        ->and($event)->not->toHaveKey('ua');
})->with([
    'tier one' => ['v=3&a=1', [], 1],
    'tier two' => ['v=3&a=1&utm=1', ['fulmo-forwarder.consent.categories' => ['a', 'utm']], 2],
]);

it('sends the address at tier zero when consent.max_tier caps a consenting visitor', function () {
    trackerBoot([...TRACKER_HASH_ON, 'fulmo-forwarder.consent.max_tier' => 0]);
    Queue::fake();

    trackerPost(trackerBeacon(), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray(['tier' => 0, 'type' => 'load', 'ip' => TRACKER_VISITOR_IP]);
});

it('sends no ip, ua or vh at any tier by default, whatever the beacon body supplies', function (string $cookie, array $config, int $tier) {
    trackerBoot($config);
    Queue::fake();

    trackerPost(trackerBeacon(['ua' => 'Body/9.9', 'user_agent' => 'Body/9.9']), $cookie, ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Known) Agent/1.0'])->assertNoContent();

    $event = trackerQueuedEvent();

    expect(config('fulmo-forwarder.consent.cookieless_visitor_hash'))->toBeFalse()
        ->and($event['tier'])->toBe($tier)
        ->and($event)->not->toHaveKey('ip')
        ->and($event)->not->toHaveKey('ua')
        ->and($event)->not->toHaveKey('vh')
        ->and(json_encode($event))->not->toContain(TRACKER_VISITOR_IP)
        ->not->toContain('203.0.113.77')
        ->not->toContain('Known')
        ->not->toContain('Body/9.9')
        ->not->toContain('smuggled-visitor-hash');
})->with([
    'tier zero' => ['', [], 0],
    'tier one' => ['v=3&a=1', [], 1],
    'tier two' => ['v=3&a=1&utm=1', ['fulmo-forwarder.consent.categories' => ['a', 'utm']], 2],
]);

it('ignores an ip, ua or vh the beacon body supplies', function (string $cookie, bool $tierZero) {
    trackerBoot(TRACKER_HASH_ON);
    Queue::fake();

    trackerPost(trackerBeacon(['ua' => 'Body/9.9', 'user_agent' => 'Body/9.9']), $cookie)->assertNoContent();

    $event = trackerQueuedEvent();

    expect($event)->not->toHaveKey('vh')
        ->and(json_encode($event))->not->toContain('203.0.113.77')
        ->not->toContain('Body/9.9')
        ->not->toContain('smuggled-visitor-hash')
        ->and($event['ip'] ?? null)->toBe($tierZero ? TRACKER_VISITOR_IP : null)
        ->and($event['ua'] ?? null)->toBe($tierZero ? 'TestAgent/1.0' : null);
})->with([
    'tier zero' => ['', true],
    'tier one' => ['v=3&a=1', false],
]);

it('keeps only the page number of the query string at tier zero', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['qs' => ['page' => '2', 'q' => 'term', 'utm_source' => 'news']]))->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray(['qs' => ['page' => '2'], 'utm' => ['source' => 'news']])->not->toHaveKey('tid');
});

it('forwards the tracker id and search term only with analytics consent', function (string $cookie, bool $identified) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), $cookie)->assertNoContent();

    $event = trackerQueuedEvent();

    expect(array_key_exists('tid', $event))->toBe($identified)
        ->and(isset($event['qs']['q']))->toBe($identified);
})->with([
    'granted' => ['v=3&a=1', true],
    'no cookie' => ['', false],
    'rejected' => ['v=3&a=0', false],
]);

it('caps the tier at one while utm is not offered, and keeps flags in step', function (string $cookie) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), $cookie)->assertNoContent();

    $event = trackerQueuedEvent();

    expect($event['tier'])->toBe(1)
        ->and($event['utm'])->toBe(['source' => 'news', 'medium' => 'mail'])
        ->and($event['qs'])->toBe(['q' => 'term'])
        ->and($event['consent_flags'])->toMatchArray(['a' => 1, 'utm' => 0, 'sd' => 0, 'mk' => 0]);
})->with([
    'granular everything' => ['v=3&a=1&sd=1&om=1&dl=1&utm=1&mk=1'],
    'word full' => ['full'],
    'url encoded' => [rawurlencode('v=3&a=1&utm=1')],
    'leading zero' => ['v=3&a=01'],
]);

it('keeps utm at tier two once the site offers it', function () {
    trackerBoot(['fulmo-forwarder.consent.categories' => ['a', 'utm']]);
    Queue::fake();

    trackerPost(trackerBeacon(), 'v=3&a=1&utm=1')->assertNoContent();

    $event = trackerQueuedEvent();

    expect($event['tier'])->toBe(2)
        ->and($event['qs'])->toBe(['q' => 'term', 'utm_source' => 'news', 'utm_medium' => 'mail'])
        ->and($event['utm'])->toBe(['source' => 'news', 'medium' => 'mail'])
        ->and($event['consent_flags'])->toMatchArray(['a' => 1, 'utm' => 1]);
});

const TRACKER_CAMPAIGN_QS = [
    'utm_source' => ' news<script> ',
    'utm_medium' => 'e-mail/weekly:1+2',
    'utm_campaign' => 'spring_sale',
    'utm_term' => 'analytics tool',
    'utm_content' => 'header_cta',
];

it('sends campaign source, medium and name at every tier, term and content only at tier two', function (string $cookie, array $categories, array $expected) {
    trackerBoot(['fulmo-forwarder.consent.categories' => $categories]);
    Queue::fake();

    trackerPost(trackerBeacon(['qs' => TRACKER_CAMPAIGN_QS]), $cookie)->assertNoContent();

    expect(trackerQueuedEvent()['utm'])->toBe($expected);
})->with([
    'tier zero' => ['', ['a', 'utm'], ['source' => 'newsscript', 'medium' => 'e-mail/weekly:1+2', 'campaign' => 'spring_sale']],
    'tier one' => ['v=3&a=1', ['a', 'utm'], ['source' => 'newsscript', 'medium' => 'e-mail/weekly:1+2', 'campaign' => 'spring_sale']],
    'tier two' => ['v=3&a=1&utm=1', ['a', 'utm'], [
        'source' => 'newsscript', 'medium' => 'e-mail/weekly:1+2', 'campaign' => 'spring_sale', 'term' => 'analytics tool', 'content' => 'header_cta',
    ]],
]);

it('cuts a campaign value at 100 characters and leaves out one with nothing left', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['qs' => ['utm_source' => str_repeat('a', 150), 'utm_medium' => '<<>>', 'utm_campaign' => ['x']]]))->assertNoContent();

    expect(trackerQueuedEvent()['utm'])->toBe(['source' => str_repeat('a', 100)]);
});

it('drops the fragment and campaign keys from the url without utm, keeping other query keys', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['url' => '/blog/post?page=2&utm_source=news&UTM_Medium=mail&utm_id=7&q=term#section']), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray(['tier' => 1, 'url' => '/blog/post?page=2&q=term']);
});

/** @return array<string, array{string, string|null}> */
function trackerReferrerFixtureCases(): array
{
    $cases = json_decode((string) file_get_contents(__DIR__.'/../../fixtures/referrer_normalisation.json'), true, flags: JSON_THROW_ON_ERROR);

    return collect($cases)->mapWithKeys(fn (array $case): array => [$case['name'] => [$case['input'], $case['expected']]])->all();
}

it('reduces the referrer to scheme, host, port and path as Fulmo does', function (string $input, ?string $expected) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['ref' => $input]), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent()['ref'])->toBe($expected ?? '');
})->with(trackerReferrerFixtureCases());

it('reduces a 404 referrer origin by the same rule', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['type' => '404', 'ref' => null, 'referrer_origin' => 'HTTPS://user:pw@WWW.Bing.com:0443/search?q=secret#top']), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray(['type' => '404', 'ref' => 'https://www.bing.com:443/search']);
});

it('cuts a referrer at 2048 bytes after dropping its query', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['ref' => 'https://x.example/'.str_repeat('a', 3000).'?token=abc']), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent()['ref'])->toBe(substr('https://x.example/'.str_repeat('a', 3000), 0, 2048));
});

it('cuts the path at its first query mark or fragment', function (string $path, string $expected) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['path' => $path]), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent()['path'])->toBe($expected);
})->with([
    'query' => ['/reset?token=abc', '/reset'],
    'fragment' => ['/blog/post#section', '/blog/post'],
    'fragment before query' => ['/a#b?token=abc', '/a'],
    'query before fragment' => ['/a?token=abc#b', '/a'],
    'encoded marks kept' => ['/a%3Fb%23c', '/a%3Fb%23c'],
    'plain' => ['/blog/post', '/blog/post'],
    'only a query' => ['?x', '/'],
    'only a fragment' => ['#y', '/'],
]);

it('cuts the path at the query mark before the 1024 cut', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['path' => '/'.str_repeat('a', 2000).'?token=abc']), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent()['path'])->toBe('/'.str_repeat('a', 1023));
});

it('cuts the path at its first query mark or fragment at tier zero', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['path' => '/reset?token=abc#frag']))->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray(['tier' => 0, 'type' => 'load', 'path' => '/reset']);
});

it('cuts the path of a perf beacon at its first query mark or fragment', function (string $path, string $expected) {
    trackerBoot(['fulmo-forwarder.performance.enabled' => true]);
    Queue::fake();

    trackerPost([
        'type' => 'perf',
        'v' => 1,
        'ts' => now()->getTimestampMs(),
        'path' => $path,
        'nav' => 'navigate',
        'lcp' => 1800,
    ], 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray(['type' => 'perf', 'path' => $expected]);
})->with([
    'query' => ['/reset?token=abc', '/reset'],
    'fragment' => ['/blog/post#section', '/blog/post'],
    'only a query' => ['?x', '/'],
    'only a fragment' => ['#y', '/'],
]);

it('drops the query mark when only campaign keys were in the url', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['url' => '/blog/post?utm_source=news#top']), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent()['url'])->toBe('/blog/post');
});

it('drops campaign keys under any name PHP would normalise to utm_', function (string $url) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['url' => $url]), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent()['url'])->toBe('/blog/post?q=term');
})->with([
    'leading plus' => ['/blog/post?+utm_source=news&q=term'],
    'leading encoded space' => ['/blog/post?%20utm_source=news&q=term'],
    'dot for underscore' => ['/blog/post?utm.source=news&q=term'],
    'encoded underscore' => ['/blog/post?utm%5Fsource=news&q=term'],
]);

it('drops a fragment that comes before the query mark, with everything after it', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['url' => '/blog/post#top?utm_source=news&q=term']), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent()['url'])->toBe('/blog/post');
});

it('leaves a url without campaign keys exactly as sent, whatever the utm consent', function (array $categories, string $cookie) {
    trackerBoot(['fulmo-forwarder.consent.categories' => $categories]);
    Queue::fake();

    trackerPost(trackerBeacon(['url' => '/blog/post?page=2&&q=te%20rm&']), $cookie)->assertNoContent();

    expect(trackerQueuedEvent()['url'])->toBe('/blog/post?page=2&&q=te%20rm&');
})->with([
    'utm not granted' => [['a'], 'v=3&a=1'],
    'utm granted' => [['a', 'utm'], 'v=3&a=1&utm=1'],
]);

it('keeps a bare trailing query mark whatever the utm consent', function (array $categories, string $cookie) {
    trackerBoot(['fulmo-forwarder.consent.categories' => $categories]);
    Queue::fake();

    trackerPost(trackerBeacon(['url' => '/blog/post?']), $cookie)->assertNoContent();

    expect(trackerQueuedEvent()['url'])->toBe('/blog/post?');
})->with([
    'utm not granted' => [['a'], 'v=3&a=1'],
    'utm granted' => [['a', 'utm'], 'v=3&a=1&utm=1'],
]);

it('keeps campaign keys in the url once utm is granted, still dropping the fragment', function () {
    trackerBoot(['fulmo-forwarder.consent.categories' => ['a', 'utm']]);
    Queue::fake();

    trackerPost(trackerBeacon(['url' => '/blog/post?page=2&utm_source=news&q=term#section']), 'v=3&a=1&utm=1')->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray(['tier' => 2, 'url' => '/blog/post?page=2&utm_source=news&q=term']);
});

it('sends no url at tier zero, only the page number of the query string', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['url' => '/blog/post?page=2&utm_source=news#section', 'qs' => ['page' => '2', 'utm_source' => 'news']]))->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray(['tier' => 0, 'type' => 'load', 'qs' => ['page' => '2']])
        ->not->toHaveKey('url');
});

it('sends the exit url only with outbound consent', function (string $cookie, bool $kept) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['type' => 'exit', 'exit_reason' => 'pagehide', 'exit_url' => 'https://example.com/next']), $cookie)->assertNoContent();

    $event = trackerQueuedEvent();

    expect($event)->toMatchArray(['type' => 'exit', 'exit_reason' => 'pagehide'])
        ->and($event['exit_url'] ?? null)->toBe($kept ? 'https://example.com/next' : null);
})->with([
    'om granted' => ['v=3&a=1&om=1', true],
    'om refused' => ['v=3&a=1&om=0', false],
    'om not stated' => ['v=3&a=1', false],
]);

it('reduces the exit url by the referrer rule, leaving out one it cannot use', function (string $input, ?string $expected) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['type' => 'exit', 'exit_reason' => 'pagehide', 'exit_url' => $input]), 'v=3&a=1&om=1')->assertNoContent();

    $event = trackerQueuedEvent();

    expect($event['type'])->toBe('exit')
        ->and($event['exit_url'] ?? null)->toBe($expected);
})->with(trackerReferrerFixtureCases());

it('reduces the href of an outbound or download click by the referrer rule', function (string $name, string $input, ?string $expected) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['type' => 'event', 'evt' => ['name' => $name, 'props' => ['href' => $input]]]), 'v=3&a=1&om=1&dl=1')->assertNoContent();

    expect(trackerQueuedEvent()['evt'])->toBe(['name' => $name, 'props' => $expected === null ? [] : ['href' => $expected]]);
})->with(['outbound_click', 'download_click'])->with(trackerReferrerFixtureCases());

it('cuts a same-site href path at its first query mark or fragment', function (string $input, ?string $expected) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['type' => 'event', 'evt' => ['name' => 'download_click', 'props' => ['href' => $input]]]), 'v=3&a=1&dl=1')->assertNoContent();

    expect(trackerQueuedEvent()['evt']['props'])->toBe($expected === null ? [] : ['href' => $expected]);
})->with([
    'query' => ['/files/report.pdf?token=abc', '/files/report.pdf'],
    'fragment' => ['/files/report.pdf#page=2', '/files/report.pdf'],
    'plain' => ['/files/report.pdf', '/files/report.pdf'],
    'relative' => ['files/report.pdf?token=abc', null],
    'backslash' => ['/\\evil.example/x', null],
    'javascript' => ['javascript:alert(1)', null],
]);

it('reduces a url held by any custom event prop, keeping other props as sent', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['type' => 'event', 'evt' => ['name' => 'share', 'props' => [
        'target' => 'https://user:pw@Share.Example/post?ref=abc#top',
        'url' => '/page?secret=1',
        'link' => '//cdn.example/x?token=1',
        'via' => 'copy ?q=1',
        'count' => 3,
    ]]]), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent()['evt']['props'])->toBe([
        'target' => 'https://share.example/post',
        'url' => '/page',
        'via' => 'copy ?q=1',
        'count' => 3,
    ]);
});

it('treats a custom prop with a leading scheme as a url: http(s) reduced, other schemes dropped', function (string $input, ?string $expected) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['type' => 'event', 'evt' => ['name' => 'share', 'props' => ['target' => $input]]]), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent()['evt']['props'])->toBe($expected === null ? [] : ['target' => $expected]);
})->with([
    'mailto' => ['mailto:a@b.example?subject=x', null],
    'mailto uppercase' => ['MAILTO:a@b.example', null],
    'tel' => ['tel:+31201234567', null],
    'javascript' => ['javascript:alert(1)', null],
    'data' => ['data:text/html,<b>x</b>', null],
    'ftp bare' => ['ftp:files.example/x', null],
    'ftp slashes' => ['ftp://files.example/x?token=1', null],
    'https without slashes' => ['https:host.example/x?q=1', null],
    'http without slashes' => ['HTTP:host.example/x', null],
    'https reduced' => ['HTTPS://Share.Example/post?ref=abc#top', 'https://share.example/post'],
    'leading whitespace' => [" \tmailto:a@b.example", null],
    'other scheme with slashes' => ['custom-app://open?id=1', null],
    'protocol relative' => ['//cdn.example/x', null],
    'label with colon' => ['label: x', 'label: x'],
    'clock time' => ['10:30', '10:30'],
    'note token' => ['note:abc', 'note:abc'],
    'scheme later in text' => ['see https://example.com', 'see https://example.com'],
    'plain text' => ['hello', 'hello'],
]);

it('drops a tier zero exit instead of counting it as a load, still answering 204', function (string $cookie) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['type' => 'exit', 'exit_reason' => 'pagehide', 'exit_url' => 'https://example.com/next']), $cookie)->assertNoContent();

    Queue::assertNothingPushed();
})->with([
    'no cookie' => [''],
    'rejected' => ['v=3&a=0'],
]);

it('still forwards a tier zero load and 404', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon())->assertNoContent();
    trackerPost(trackerBeacon(['type' => 'load']))->assertNoContent();
    trackerPost(trackerBeacon(['type' => '404', 'ref' => null, 'referrer_origin' => 'https://www.bing.com']))->assertNoContent();

    expect(Queue::pushed(ForwardEvent::class)->map->event->map(fn (array $event): array => [$event['tier'], $event['type']])->all())
        ->toBe([[0, 'load'], [0, 'load'], [0, '404']]);
});

it('sends an exit reason only when it is one of the tracker triggers', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['type' => 'exit', 'exit_reason' => 'https://example.com/next?utm_source=x']), 'v=3&a=1&om=1')->assertNoContent();

    expect(trackerQueuedEvent()['exit_reason'])->toBe('');
});

it('tracks nothing identifying when analytics is not offered at all', function () {
    trackerBoot(['fulmo-forwarder.consent.categories' => []]);
    Queue::fake();

    trackerPost(trackerBeacon(), 'v=3&a=1')->assertNoContent();

    expect(trackerQueuedEvent())->toMatchArray(['tier' => 0, 'type' => 'load']);
});

it('keeps an outbound click, a download, a custom event, an exit and a 404 in their own shape', function () {
    trackerBoot();
    Queue::fake();
    $granted = 'v=3&a=1&om=1&dl=1';

    trackerPost(trackerBeacon(['type' => 'event', 'evt' => ['name' => 'outbound_click', 'props' => ['href' => 'https://example.com/', 'bad key' => 1, 'nested' => ['x' => 1]]]]), $granted);
    trackerPost(trackerBeacon(['type' => 'event', 'evt' => ['name' => 'download_click', 'props' => ['href' => '/files/report.pdf']]]), $granted);
    trackerPost(trackerBeacon(['type' => 'event', 'evt' => ['name' => 'share', 'props' => ['via' => 'copy']]]), $granted);
    trackerPost(trackerBeacon(['type' => 'exit', 'exit_reason' => 'pagehide', 'exit_url' => 'https://example.com/']), $granted);
    trackerPost(trackerBeacon(['type' => '404', 'referrer_origin' => 'https://www.bing.com', 'ref' => null, 'expected_url' => 'https://example.com/nope']), $granted);

    [$outbound, $download, $custom, $exit, $missing] = Queue::pushed(ForwardEvent::class)->map->event->all();

    expect($outbound['evt'])->toBe(['name' => 'outbound_click', 'props' => ['href' => 'https://example.com/']])
        ->and($download['evt'])->toBe(['name' => 'download_click', 'props' => ['href' => '/files/report.pdf']])
        ->and($custom['evt'])->toBe(['name' => 'share', 'props' => ['via' => 'copy']])
        ->and($exit)->toMatchArray(['type' => 'exit', 'exit_reason' => 'pagehide', 'exit_url' => 'https://example.com/'])
        ->and($exit)->not->toHaveKey('evt')
        ->and($missing)->toMatchArray(['type' => '404', 'ref' => 'https://www.bing.com'])
        ->and($missing)->not->toHaveKey('expected_url');
});

it('drops a click or scroll event whose category is off, still answering 204', function (string $name, string $country, string $cookie, bool $kept) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['type' => 'event', 'evt' => ['name' => $name, 'props' => ['href' => 'https://example.com/']]]), $cookie, trackerViaProxy(['HTTP_CF_IPCOUNTRY' => $country]))
        ->assertNoContent();

    $kept ? Queue::assertPushed(ForwardEvent::class, 1) : Queue::assertNothingPushed();
})->with([
    'outbound, analytics only' => ['outbound_click', 'NL', 'v=3&a=1', false],
    'outbound, granted' => ['outbound_click', 'NL', 'v=3&a=1&om=1', true],
    'outbound, only downloads granted' => ['outbound_click', 'NL', 'v=3&a=1&dl=1', false],
    'download, analytics only' => ['download_click', 'NL', 'v=3&a=1', false],
    'download, granted' => ['download_click', 'NL', 'v=3&a=1&dl=1', true],
    'download, no banner default (MA)' => ['download_click', 'MA', '', true],
    'download, rejected (MA)' => ['download_click', 'MA', 'v=3&a=1&dl=0', false],
    'scroll, everything granted' => ['scroll_depth', 'NL', 'v=3&a=1&sd=1&om=1&dl=1&utm=1', false],
    'scroll, no banner default (MA)' => ['scroll_depth', 'MA', '', false],
]);

it('sends the country but no region at tier zero', function () {
    trackerBoot();
    Queue::fake();
    $server = trackerViaProxy(['HTTP_CF_REGION_CODE' => 'ZH']);

    trackerPost(trackerBeacon(), '', $server)->assertNoContent();
    trackerPost(trackerBeacon(), 'v=3&a=1', $server)->assertNoContent();

    [$tierZero, $tierOne] = Queue::pushed(ForwardEvent::class)->map->event->all();

    expect($tierZero)->toMatchArray(['tier' => 0, 'country' => 'NL', 'region' => null])
        ->and($tierOne)->toMatchArray(['tier' => 1, 'country' => 'NL', 'region' => 'ZH']);
});

it('drops a beacon Fulmo would refuse, still answering 204', function (string $body) {
    trackerBoot();
    Queue::fake();

    trackerPost($body)->assertNoContent();

    Queue::assertNothingPushed();
})->with([
    'not json' => ['nope'],
    'a list' => ['[1,2]'],
    'unknown type' => [(string) json_encode(['type' => 'click', 'ts' => 1])],
    'no timestamp' => [(string) json_encode(['type' => 'page_view', 'ts' => null])],
    'stale timestamp' => [(string) json_encode(['type' => 'page_view', 'ts' => 1_000])],
]);

it('drops a tier one beacon without a valid session id', function (mixed $sid) {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(['sid' => $sid]), 'v=3&a=1')->assertNoContent();

    Queue::assertNothingPushed();
})->with([
    'none' => [null],
    'bad characters' => ['a b'],
]);

it('marks a GPC request and sends no gpc key without the header', function () {
    trackerBoot();
    Queue::fake();

    trackerPost(trackerBeacon(), 'v=3&a=1', ['HTTP_SEC_GPC' => '1'])->assertNoContent();
    trackerPost(trackerBeacon(), 'v=3&a=1', ['HTTP_SEC_GPC' => '0'])->assertNoContent();

    [$withGpc, $withoutGpc] = Queue::pushed(ForwardEvent::class)->map->event->all();

    expect($withGpc['gpc'])->toBeTrue()
        ->and($withGpc['consent_flags']['mk'])->toBe(0)
        ->and($withoutGpc)->not->toHaveKey('gpc');
});

it('answers 204 and forwards nothing for an empty or oversized body', function (string $body) {
    trackerBoot(['fulmo-forwarder.routes.max_body_bytes' => 64]);
    Queue::fake();

    trackerPost($body)->assertNoContent();

    Queue::assertNothingPushed();
})->with([
    'empty' => [''],
]);

it('answers 204 and forwards nothing while the site is empty', function () {
    trackerBoot(['fulmo-forwarder.site' => '']);
    Queue::fake();

    trackerPost(trackerBeacon())->assertNoContent();

    Queue::assertNothingPushed();
});

it('answers 204 when queueing fails', function () {
    trackerBoot();
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('queue down'));

    trackerPost(trackerBeacon())->assertNoContent();
});
