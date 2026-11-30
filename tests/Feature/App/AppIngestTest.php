<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/../Tracker/helpers.php';

/*
| POST {prefix}/app per Fulmo's docs/app-ingest.md: envelope, tier resolution,
| per-event rules, forwarded shape, delivery ids and the host middleware.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-30T12:00:00Z'));
    $this->now = now()->getTimestampMs();
});

afterEach(function () {
    try {
        appAssertContractShapes();
    } finally {
        $this->travelBack();
        TrustProxies::flushState();
        Request::setTrustedProxies([], -1);
    }
});

it('accepts a tier 1 batch and forwards one event per app event in the contract shape', function () {
    appBoot();
    Queue::fake();

    appPost(appBatch([
        appOpen(['ts' => $this->now - 10000]),
        appScreen(['ts' => $this->now - 9000]),
    ], overrides: ['sent_at' => $this->now + 2000]), appViaProxy())
        ->assertStatus(202)
        ->assertExactJson(['accepted' => 2, 'discarded' => 0, 'rejected' => [], 'rejected_count' => 0]);

    $events = appQueuedEvents();

    expect($events)->toHaveCount(2)
        ->and($events[1])->toEqual([
            'endpoint' => '/e',
            's' => APP_SITE,
            'tier' => 1,
            'type' => 'page_view',
            'ts' => $this->now - 11000,
            'path' => '/rides/detail',
            'received_at' => '2026-11-30T12:00:00.000Z',
            'country' => 'NL',
            'region' => 'NH',
            'consent_flags' => APP_GRANTED,
            'platform' => 'ios',
            'app_version' => '2.3.0',
            'app_build' => '412',
            'tid' => APP_TID,
            'url' => '/rides/detail',
            'ref' => '',
            'sid' => APP_SID,
            'browser' => 'Dialed',
            'browser_version' => '2.3.0',
            'os' => 'iOS 26.1',
            'device' => 'mobile',
            'title' => 'Ride detail',
        ])
        ->and($events[0])->toMatchArray([
            'type' => 'event',
            'path' => '/',
            'ts' => $this->now - 12000,
            'evt' => ['name' => 'app_open', 'props' => ['cold' => true]],
        ])
        ->and($events[0])->not->toHaveKey('title')
        ->and($events[1])->not->toHaveKeys(['ip', 'ua', 'lang', 'tz', 'gpc', 'qs', 'utm', 'evt']);
});

it('forwards a tier 0 screen as a bare load and discards events', function () {
    appBoot(TRACKER_HASH_ON);
    Queue::fake();

    appPost(appBatch([
        appOpen(['sid' => null, 'tid' => null]),
        appScreen(),
        appOpen(['evt' => ['name' => 'ride_saved']]),
    ], consent: null), appViaProxy())
        ->assertStatus(202)
        ->assertExactJson(['accepted' => 1, 'discarded' => 2, 'rejected' => [], 'rejected_count' => 0]);

    expect(appQueuedEvents())->toEqual([[
        'endpoint' => '/e',
        's' => APP_SITE,
        'tier' => 0,
        'type' => 'load',
        'ts' => $this->now - 1000,
        'path' => '/rides/detail',
        'received_at' => '2026-11-30T12:00:00.000Z',
        'country' => 'NL',
        'region' => null,
        'consent_flags' => ['v' => 3, 'a' => 0, 'sd' => 0, 'om' => 0, 'dl' => 0, 'utm' => 0, 'mk' => 0, 'rec' => 0],
        'platform' => 'ios',
        'app_version' => '2.3.0',
        'app_build' => '412',
        'ip' => APP_VISITOR_IP,
        'ua' => APP_UA,
    ]]);
});

it('sends no ip or ua at tier 0 without cookieless_visitor_hash', function () {
    appBoot();
    Queue::fake();

    appPost(appBatch([appScreen()], consent: null))->assertStatus(202);

    expect(appQueuedEvents()[0])->toMatchArray(['tier' => 0, 'type' => 'load'])
        ->not->toHaveKeys(['ip', 'ua', 'sid', 'tid', 'title', 'browser', 'os', 'device', 'url']);
});

it('treats an invalid consent object as no choice', function (mixed $consent) {
    appBoot();
    Queue::fake();

    appPost(appBatch([appScreen()], overrides: ['consent' => $consent]))->assertStatus(202);

    expect(appQueuedEvents()[0])->toMatchArray(['tier' => 0, 'type' => 'load']);
})->with([
    'a as string' => [['v' => 3, 'a' => '1']],
    'a as 2' => [['v' => 3, 'a' => 2]],
    'v zero' => [['v' => 0, 'a' => 1]],
    'a list' => [[1, 1]],
    'a string' => ['full'],
]);

it('caps the app claim by max_tier and the offered categories', function (array $overrides, array $consent, int $tier) {
    appBoot($overrides);
    Queue::fake();

    appPost(appBatch([appScreen()], $consent))->assertStatus(202);

    expect(appQueuedEvents()[0]['tier'])->toBe($tier)
        ->and(appQueuedEvents()[0]['consent_flags']['a'])->toBe($tier >= 1 ? 1 : 0);
})->with([
    'max_tier 0' => [['fulmo-forwarder.consent.max_tier' => 0], APP_GRANTED, 0],
    'a not offered' => [['fulmo-forwarder.consent.categories' => ['om', 'dl']], APP_GRANTED, 0],
    'utm claimed, not offered' => [[], [...APP_GRANTED, 'utm' => 1], 1],
    'utm claimed and offered' => [['fulmo-forwarder.consent.categories' => ['a', 'utm']], [...APP_GRANTED, 'utm' => 1], 2],
    'utm offered, max_tier 1' => [['fulmo-forwarder.consent.categories' => ['a', 'utm'], 'fulmo-forwarder.consent.max_tier' => 1], [...APP_GRANTED, 'utm' => 1], 1],
]);

it('gives no tier 1 without a choice, also under an opt-out strategy', function () {
    appBoot();
    Queue::fake();

    // A US visitor without a region is UsOptout, whose default tier is 1.
    $server = appViaProxy();
    $server['HTTP_CF_IPCOUNTRY'] = 'US';
    unset($server['HTTP_CF_REGION_CODE']);

    appPost(appBatch([appScreen()], consent: null), $server)->assertStatus(202);

    expect(appQueuedEvents()[0]['tier'])->toBe(0);
});

it('never forwards ip or ua at tier 1 and up', function () {
    appBoot(TRACKER_HASH_ON);
    Queue::fake();

    appPost(appBatch([appScreen(), appOpen()]), appViaProxy())->assertStatus(202);

    foreach (appQueuedEvents() as $event) {
        expect($event)->not->toHaveKeys(['ip', 'ua']);
    }

    expect(json_encode(appQueuedEvents()))->not->toContain(APP_VISITOR_IP)->not->toContain('iPhone');
});

it('accepts a gzip body', function () {
    appBoot();
    Queue::fake();

    appPost((string) gzencode((string) json_encode(appBatch([appScreen()]))), ['HTTP_CONTENT_ENCODING' => 'gzip'])
        ->assertStatus(202)
        ->assertJson(['accepted' => 1]);
});

it('refuses a corrupt gzip body', function (Closure $mangle) {
    appBoot();
    Queue::fake();

    $gzip = (string) gzencode((string) json_encode(appBatch([appScreen()])));

    appPost($mangle($gzip), ['HTTP_CONTENT_ENCODING' => 'gzip'])
        ->assertStatus(400)
        ->assertJson(['error' => 'invalid_gzip']);

    Queue::assertNothingPushed();
})->with([
    'truncated' => [fn (string $gzip): string => substr($gzip, 0, -6)],
    'trailing data' => [fn (string $gzip): string => $gzip.'x'],
    'second member' => [fn (string $gzip): string => $gzip.$gzip],
    'not gzip' => [fn (string $gzip): string => 'not gzip at all'],
    'empty' => [fn (string $gzip): string => ''],
]);

it('refuses a wire body over max_body_bytes', function () {
    appBoot(['fulmo-forwarder.app.max_body_bytes' => 200, 'fulmo-forwarder.routes.global_body_guard' => false]);
    Queue::fake();

    appPost(appBatch([appScreen(), appScreen()]))
        ->assertStatus(413)
        ->assertJson(['error' => 'body_too_large']);

    Queue::assertNothingPushed();
});

it('refuses an oversized wire body at the global body guard too', function () {
    appBoot(['fulmo-forwarder.app.max_body_bytes' => 200]);
    Queue::fake();

    appPost(appBatch([appScreen(), appScreen()]))->assertStatus(413);

    Queue::assertNothingPushed();
});

it('refuses a gzip body that inflates past max_body_bytes', function () {
    appBoot(['fulmo-forwarder.app.max_body_bytes' => 2048]);
    Queue::fake();

    $events = array_fill(0, 50, appScreen());
    $gzip = (string) gzencode((string) json_encode(appBatch($events)));

    expect(strlen($gzip))->toBeLessThan(2048);

    appPost($gzip, ['HTTP_CONTENT_ENCODING' => 'gzip'])
        ->assertStatus(413)
        ->assertJson(['error' => 'body_too_large']);
});

it('refuses more than max_events and an empty batch', function (int $count, int $status, string $error) {
    appBoot();
    Queue::fake();

    appPost(appBatch(array_fill(0, $count, appScreen(['title' => 'X']))))
        ->assertStatus($status)
        ->assertJson(['error' => $error]);

    Queue::assertNothingPushed();
})->with([
    '51 events' => [51, 413, 'too_many_events'],
    '0 events' => [0, 422, 'empty_batch'],
]);

it('accepts exactly max_events', function () {
    appBoot();
    Queue::fake();

    appPost(appBatch(array_fill(0, 50, appScreen(['title' => 'X']))))->assertStatus(202)->assertJson(['accepted' => 50]);
});

it('refuses an invalid app object naming the field', function (mixed $app, string $field) {
    appBoot();
    Queue::fake();

    appPost(appBatch([appScreen()], overrides: ['app' => $app]))
        ->assertStatus(422)
        ->assertJson(['error' => 'invalid_app', 'field' => $field]);

    Queue::assertNothingPushed();
})->with([
    'missing' => [null, 'app'],
    'web platform' => [['platform' => 'web', 'name' => 'Dialed', 'version' => '2.3.0', 'build' => '412', 'os' => 'iOS 26.1', 'device' => 'mobile'], 'platform'],
    'name with a space' => [['platform' => 'ios', 'name' => 'Di aled', 'version' => '2.3.0', 'build' => '412', 'os' => 'iOS 26.1', 'device' => 'mobile'], 'name'],
    'build missing' => [['platform' => 'ios', 'name' => 'Dialed', 'version' => '2.3.0', 'os' => 'iOS 26.1', 'device' => 'mobile'], 'build'],
    'other os' => [['platform' => 'ios', 'name' => 'Dialed', 'version' => '2.3.0', 'build' => '412', 'os' => 'Windows 11', 'device' => 'mobile'], 'os'],
    'desktop' => [['platform' => 'android', 'name' => 'Dialed', 'version' => '2.3.0', 'build' => '412', 'os' => 'Android 16', 'device' => 'desktop'], 'device'],
]);

it('ignores an invalid lang or tz, which are never forwarded', function () {
    appBoot();
    Queue::fake();

    $batch = appBatch([appScreen()]);
    $batch['app']['lang'] = 'not a tag';
    $batch['app']['tz'] = 42;

    appPost($batch)->assertStatus(202)->assertJson(['accepted' => 1]);
});

it('refuses a missing or malformed batch id', function (?string $id) {
    appBoot();
    Queue::fake();

    appPost(appBatch([appScreen()]), ['HTTP_X_FULMO_BATCH_ID' => $id])
        ->assertStatus(400)
        ->assertJson(['error' => 'invalid_batch_id']);
})->with([
    'missing' => [null],
    'uppercase' => [strtoupper(APP_BATCH_ID)],
    'not v4' => ['6f1c2b7e-9d4a-1c1b-8e2f-0a3b5c7d9e11'],
    'trailing newline' => [APP_BATCH_ID."\n"],
]);

it('refuses a malformed body', function (string $body) {
    appBoot();
    Queue::fake();

    appPost($body)->assertStatus(400)->assertJson(['error' => 'malformed_body']);
})->with([
    'not json' => ['nope'],
    'a list' => ['[1,2]'],
    'no sent_at' => ['{"app":{},"events":[{}]}'],
    'events an object' => ['{"sent_at":1,"app":{},"events":{"a":1}}'],
    'invalid utf-8' => ["{\"sent_at\":1,\"events\":[\"\xff\"]}"],
]);

it('refuses a wrong content type or encoding', function (array $server, string $error) {
    appBoot();
    Queue::fake();

    appPost(appBatch([appScreen()]), $server)->assertStatus(415)->assertJson(['error' => $error]);
})->with([
    'text/plain' => [['CONTENT_TYPE' => 'text/plain'], 'unsupported_media_type'],
    'latin1' => [['CONTENT_TYPE' => 'application/json; charset=latin1'], 'unsupported_media_type'],
    'brotli' => [['HTTP_CONTENT_ENCODING' => 'br'], 'unsupported_encoding'],
]);

it('accepts a charset=utf-8 parameter and identity encoding', function () {
    appBoot();
    Queue::fake();

    appPost(appBatch([appScreen()]), ['CONTENT_TYPE' => 'application/json; charset=UTF-8', 'HTTP_CONTENT_ENCODING' => 'identity'])
        ->assertStatus(202);
});

it('rejects an event with an instance path, never rewriting it', function (mixed $path) {
    appBoot();
    Queue::fake();

    appPost(appBatch([appScreen(), appScreen(['path' => $path])]))
        ->assertStatus(202)
        ->assertExactJson(['accepted' => 1, 'discarded' => 0, 'rejected' => [['i' => 1, 'reason' => 'invalid_path']], 'rejected_count' => 1]);

    expect(appQueuedEvents())->toHaveCount(1);
})->with([
    'record id' => ['/rides/8412'],
    'hex id' => ['/bikes/deadbeef'],
    'uuid' => ['/bikes/3f2a9c1e-5d2f-4e8a-9b6c-1f2e3d4c5b6a/setup'],
    'query' => ['/settings/account?tab=email'],
    'uppercase' => ['/Rides/detail'],
    'email' => ['/users/jan@example.nl'],
    'trailing slash' => ['/rides/'],
    'user input' => ['/search/enduro tyres'],
    'empty' => [''],
    'nine segments' => ['/a/b/c/d/e/f/g/h/i'],
    'not a string' => [42],
    'missing' => [null],
]);

it('accepts template paths', function (string $path) {
    appBoot();
    Queue::fake();

    appPost(appBatch([appScreen(['path' => $path])]))->assertStatus(202)->assertJson(['accepted' => 1]);
})->with(['/', '/rides/detail', '/bikes/setup/edit', '/onboarding/step-2', '/settings/account']);

it('rejects invalid events with their reason', function (mixed $event, string $reason) {
    appBoot();
    Queue::fake();
    $event = $event instanceof Closure ? $event() : $event;

    appPost(appBatch([$event]))
        ->assertStatus(202)
        ->assertJson(['accepted' => 0, 'rejected' => [['i' => 0, 'reason' => $reason]], 'rejected_count' => 1]);

    Queue::assertNothingPushed();
})->with([
    'not an object' => ['page_view', 'not_an_object'],
    'unknown type' => [fn () => appScreen(['type' => 'exit']), 'invalid_type'],
    'ts as float' => [fn () => appScreen(['ts' => 1.5]), 'ts_out_of_range'],
    'title on an event' => [fn () => appOpen(['title' => 'Home']), 'invalid_title'],
    'title too long' => [fn () => appScreen(['title' => str_repeat('x', 129)]), 'invalid_title'],
    'title with control character' => [fn () => appScreen(['title' => "Ride\ndetail"]), 'invalid_title'],
    'event without evt' => [fn () => appOpen(['evt' => null]), 'invalid_evt'],
    'bad event name' => [fn () => appOpen(['evt' => ['name' => 'ride saved']]), 'invalid_evt'],
    'web category event' => [fn () => appOpen(['evt' => ['name' => 'outbound_click']]), 'category_denied'],
    'missing sid at tier 1' => [fn () => appScreen(['sid' => null]), 'missing_sid'],
    'uppercase sid' => [fn () => appScreen(['sid' => strtoupper(APP_SID)]), 'missing_sid'],
    'uuid as tid' => [fn () => appScreen(['tid' => APP_SID]), 'invalid_tid'],
]);

it('lists at most 50 rejections but counts them all', function () {
    appBoot(['fulmo-forwarder.app.max_events' => 60]);
    Queue::fake();

    appPost(appBatch(array_fill(0, 55, appScreen(['path' => '/rides/8412', 'title' => 'X']))))
        ->assertStatus(202)
        ->assertJsonCount(50, 'rejected')
        ->assertJson(['accepted' => 0, 'rejected_count' => 55]);
});

it('limits app_open props to the cold flag and caps custom props', function () {
    appBoot();
    Queue::fake();

    $props = ['cold' => false, 'user' => 'jan@example.nl'];
    $many = array_combine(array_map(fn (int $i): string => "p{$i}", range(1, 25)), range(1, 25));

    appPost(appBatch([
        appOpen(['evt' => ['name' => 'app_open', 'props' => $props]]),
        appOpen(['evt' => ['name' => 'ride_saved', 'props' => $many]]),
    ]))->assertStatus(202);

    [$open, $custom] = appQueuedEvents();

    expect($open['evt'])->toBe(['name' => 'app_open', 'props' => ['cold' => false]])
        ->and($custom['evt']['props'])->toHaveCount(20);
});

it('corrects a steady clock skew by sent_at', function () {
    appBoot();
    Queue::fake();

    // The device clock is two hours ahead: ts and sent_at carry the same error.
    $skew = 7_200_000;

    appPost(appBatch([appScreen(['ts' => $this->now + $skew - 5000])], overrides: ['sent_at' => $this->now + $skew]))
        ->assertStatus(202)
        ->assertJson(['accepted' => 1]);

    expect(appQueuedEvents()[0]['ts'])->toBe($this->now - 5000);
});

it('rejects events outside the window after the correction', function (int $tsDelta, int $sentDelta) {
    appBoot();
    Queue::fake();

    appPost(appBatch([appScreen(['ts' => $this->now + $tsDelta])], overrides: ['sent_at' => $this->now + $sentDelta]))
        ->assertStatus(202)
        ->assertJson(['rejected' => [['i' => 0, 'reason' => 'ts_out_of_range']]]);
})->with([
    'older than an hour' => [-3_700_000, 0],
    'over five minutes ahead' => [400_000, 0],
    'sent_at eight days off is ignored' => [8 * 86_400_000 - 1000, 8 * 86_400_000],
]);

it('runs the configured host middleware', function () {
    appBoot(['fulmo-forwarder.app.middleware' => [AppRequiresTestToken::class]]);
    Queue::fake();

    appPost(appBatch([appScreen()]))->assertUnauthorized();
    Queue::assertNothingPushed();

    appPost(appBatch([appScreen()]), ['HTTP_X_TEST_TOKEN' => 'ok'])->assertStatus(202);
    Queue::assertPushed(ForwardEvent::class, 1);
});

it('applies the default throttle middleware', function () {
    config(['fulmo-forwarder.enabled' => true, 'fulmo-forwarder.site' => APP_SITE, 'fulmo-forwarder.app.enabled' => true]);
    Fulmo::routes();
    app('router')->getRoutes()->refreshNameLookups();

    $route = app('router')->getRoutes()->getByName('fulmo.app');

    expect($route->middleware())->toContain('throttle:60,1');
});

it('answers 404 before the host middleware while the app ingest or the tracker is off', function (array $overrides) {
    appBoot([...$overrides, 'fulmo-forwarder.app.middleware' => [AppRequiresTestToken::class]]);
    Queue::fake();

    appPost(appBatch([appScreen()]))->assertNotFound();

    Queue::assertNothingPushed();
})->with([
    'app off' => [['fulmo-forwarder.app.enabled' => false]],
    'tracker off' => [['fulmo-forwarder.enabled' => false]],
    'no site' => [['fulmo-forwarder.site' => '']],
]);

it('never puts the authenticated user into a forwarded event', function () {
    appBoot(TRACKER_HASH_ON);
    Queue::fake();

    $this->actingAs(new GenericUser(['id' => 'principal-4242', 'email' => 'rider@example.nl', 'name' => 'Jan Rider']));

    appPost(appBatch([appScreen(), appOpen()]))->assertStatus(202);
    appPost(appBatch([appScreen()], consent: null))->assertStatus(202);

    $dump = json_encode(appQueuedEvents()).json_encode(Queue::pushed(ForwardEvent::class)->all());

    expect($dump)->not->toContain('principal-4242')
        ->not->toContain('rider@example.nl')
        ->not->toContain('Jan Rider')
        ->and(appQueuedIds()[0])->toBe(substr(hash('sha256', 'principal-4242|'.APP_BATCH_ID.'|0'), 0, 32));
});

it('keeps delivery ids stable across a retried batch and apart per user and index', function () {
    appBoot();
    Queue::fake();

    $events = [appScreen(), appOpen()];

    appPost(appBatch($events, overrides: ['sent_at' => $this->now]))->assertStatus(202);
    appPost(appBatch($events, overrides: ['sent_at' => $this->now + 30_000]))->assertStatus(202);

    $this->actingAs(new GenericUser(['id' => 7]));
    appPost(appBatch($events))->assertStatus(202);

    $this->actingAs(new GenericUser(['id' => 8]));
    appPost(appBatch($events))->assertStatus(202);

    [$a0, $a1, $retry0, $retry1, $user7, , $user8] = appQueuedIds();

    expect($a0)->toBe(substr(hash('sha256', '|'.APP_BATCH_ID.'|0'), 0, 32))
        ->and($a0)->toMatch('/^[0-9a-f]{32}$/')
        ->and($retry0)->toBe($a0)
        ->and($retry1)->toBe($a1)
        ->and($a1)->not->toBe($a0)
        ->and($user7)->not->toBe($a0)
        ->and($user8)->not->toBe($user7);
});

it('delivers inline in sync mode and logs nothing', function () {
    $transport = new TrackerFakeTransport;
    app()->instance(EventTransport::class, $transport);
    appBoot([...TRACKER_HASH_ON, 'fulmo-forwarder.dispatch.mode' => 'sync']);
    $log = trackerRecordLog();
    Queue::fake();

    appPost(appBatch([appScreen()], consent: null))->assertStatus(202);

    Queue::assertNothingPushed();

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['event'])->toMatchArray(['tier' => 0, 'ip' => APP_VISITOR_IP, 'ua' => APP_UA])
        ->and($log->calls)->toBe([]);
});

it('answers 503 and logs only the batch id when forwarding throws', function () {
    app()->instance(EventTransport::class, new TrackerFakeTransport(fn () => throw new RuntimeException(
        'insert failed: {"ip":"203.0.113.7","sid":"'.APP_SID.'"}', 7,
    )));
    appBoot([...TRACKER_HASH_ON, 'fulmo-forwarder.dispatch.mode' => 'sync']);
    $log = trackerRecordLog();

    appPost(appBatch([appScreen()]))->assertStatus(503)->assertJson(['error' => 'unavailable']);

    expect($log->calls)->toHaveCount(1)
        ->and($log->calls[0]['context'])->toBe(['batch' => APP_BATCH_ID, 'exception' => RuntimeException::class, 'code' => 7])
        ->and($log->dump())->not->toContain(APP_VISITOR_IP)->not->toContain(APP_SID)->not->toContain(APP_TID);
});
