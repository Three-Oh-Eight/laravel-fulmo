<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use ThreeOhEight\Fulmo\Consent\ConsentRateKey;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;
use ThreeOhEight\Fulmo\Models\ConsentOutbox;

require_once __DIR__.'/helpers.php';

/*
| POST {consent_prefix}/consent-log (fulmo.consent.log): the banner's proof of
| a choice. Validated exactly like Fulmo's edge, stored in consent_outbox with
| a fresh delivery id and never an IP; 202 stored, 204 silently refused, 413
| declared oversize, 503 not stored.
*/

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations');
    consentBoot();
});

afterEach(fn () => consentReset());

function consentLogOnlyRow(): ConsentOutbox
{
    expect(ConsentOutbox::query()->count())->toBe(1);

    return ConsentOutbox::query()->sole();
}

it('answers a silent refusal with no-store', function () {
    $response = consentLogPost('not json');

    $response->assertNoContent();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('stores the reject all proof the bundle sends before any tracker id exists', function () {
    // The exact body fulmo-consent.min.js posts on "reject all" at tier 0:
    // no fulmo_tid in localStorage yet, so tracker_id is null.
    consentLogPost('{"tracker_id":null,"consent_flags":{"v":3,"a":0,"sd":0,"om":0,"dl":0,"utm":0,"mk":0},"consent_source":"reject_all","policy_version":3}')
        ->assertStatus(202);

    $payload = consentLogOnlyRow()->payload;

    expect($payload['tracker_id'])->toBeNull()
        ->and($payload['consent_source'])->toBe('reject_all')
        ->and($payload['consent_flags']['a'])->toBe(0)
        ->and($payload['policy_version'])->toBe(3);
});

it('is named and stores the proof record Fulmo receives', function () {
    $this->travelTo('2026-11-11 12:00:00.123');

    expect(route('fulmo.consent.log', absolute: false))->toBe('/consent/consent-log');

    $response = consentLogPostJson(consentLogBody(), [
        'CF-IPCountry' => 'NL',
        'User-Agent' => 'Mozilla/5.0 Test',
        'DNT' => '1',
    ]);

    $response->assertStatus(202)->assertContent('');
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');

    $row = consentLogOnlyRow();

    expect($row->webhook_id)->toMatch('/^[0-9a-f-]{36}$/')
        ->and($row->forwarded_at)->toBeNull()
        ->and($row->attempts)->toBe(0)
        ->and($row->payload)->toBe([
            'endpoint' => '/consent-log',
            's' => CONSENT_SITE,
            'tracker_id' => 'ab12cd34',
            'consent_flags' => ['v' => 3, 'a' => 1],
            'consent_source' => 'accept_all',
            'policy_version' => 3,
            'cmp_tc_string' => null,
            'country' => 'NL',
            'region' => null,
            'gpc' => false,
            'dnt' => true,
            'user_agent' => null,
            'received_at' => '2026-11-11T12:00:00.123Z',
        ]);
});

it('keeps the visitor country and region in the proof under a minimum_strategy floor', function () {
    config(['fulmo-forwarder.consent.minimum_strategy' => 'eu_standard']);

    consentLogPostJson(consentLogBody(), ['CF-IPCountry' => 'US', 'CF-Region-Code' => 'ny'])->assertStatus(202);

    expect(consentLogOnlyRow()->payload)->toMatchArray(['country' => 'US', 'region' => 'NY']);
});

it('stores the geo only when it names a real country and a two-letter region', function (array $headers, ?string $country, ?string $region) {
    consentLogPostJson(consentLogBody(), $headers)->assertStatus(202);

    expect(consentLogOnlyRow()->payload)->toMatchArray(['country' => $country, 'region' => $region]);
})->with([
    'dutch' => [['CF-IPCountry' => 'NL'], 'NL', null],
    'lower case, padded' => [['CF-IPCountry' => ' be '], 'BE', null],
    'with a region header' => [['CF-IPCountry' => 'US', 'CF-Region-Code' => 'ca'], 'US', 'CA'],
    'region name instead of a code' => [['CF-IPCountry' => 'US', 'CF-Region-Code' => 'California'], 'US', null],
    'missing' => [[], null, null],
    'empty' => [['CF-IPCountry' => ''], null, null],
    'unknown' => [['CF-IPCountry' => 'XX'], null, null],
    'tor' => [['CF-IPCountry' => 'T1'], null, null],
    'garbage' => [['CF-IPCountry' => 'Netherlands'], null, null],
    'reserved code' => [['CF-IPCountry' => 'EU'], null, null],
]);

it('stores geo only from the configured header names', function () {
    config(['fulmo-forwarder.consent.trusted_geo_headers' => ['country' => 'X-Geo-Country', 'region' => 'X-Geo-Region']]);

    consentLogPostJson(consentLogBody(), ['CF-IPCountry' => 'NL', 'CF-Region-Code' => 'NH'])->assertStatus(202);
    expect(ConsentOutbox::query()->sole()->payload)->toMatchArray(['country' => null, 'region' => null]);

    ConsentOutbox::query()->delete();

    consentLogPostJson(consentLogBody(), ['X-Geo-Country' => 'US', 'X-Geo-Region' => 'tx', 'CF-IPCountry' => 'NL'])->assertStatus(202);
    expect(ConsentOutbox::query()->sole()->payload)->toMatchArray(['country' => 'US', 'region' => 'TX']);
});

it('stores no geo for forged geo headers sent straight to the origin', function () {
    $raw = (string) json_encode(consentLogBody());

    consentLogPost($raw, ['CF-IPCountry' => 'NL', 'CF-Region-Code' => 'NH'], peer: CONSENT_DIRECT_IP)->assertStatus(202);

    expect(consentLogOnlyRow()->payload)->toMatchArray(['country' => null, 'region' => null]);
});

it('gives every proof its own delivery id', function () {
    consentLogPostJson(consentLogBody())->assertStatus(202);
    consentLogPostJson(consentLogBody())->assertStatus(202);

    expect(ConsentOutbox::query()->pluck('webhook_id')->unique())->toHaveCount(2);
});

it('stores no visitor address in any form', function () {
    consentLogPostJson(consentLogBody(['ip' => CONSENT_VISITOR_IP]), [
        'X-Real-IP' => CONSENT_VISITOR_IP,
        'X-Forwarded-For' => CONSENT_VISITOR_IP,
        'Forwarded' => 'for='.CONSENT_VISITOR_IP,
    ])->assertStatus(202);

    $row = consentLogOnlyRow();
    $stored = (string) json_encode($row->getAttributes());

    expect($stored)->not->toContain(CONSENT_VISITOR_IP)
        ->not->toContain(hash('sha256', CONSENT_VISITOR_IP))
        ->not->toContain(md5(CONSENT_VISITOR_IP))
        ->and(array_keys($row->payload))->not->toContain('ip')
        ->and(Schema::getColumnListing('consent_outbox'))->toBe([
            'id', 'webhook_id', 'payload', 'attempts', 'next_attempt_at', 'last_status', 'last_error', 'forwarded_at', 'rejected_at', 'created_at',
        ]);
});

it('stores flags this site does not offer as 0', function () {
    consentLogPostJson(consentLogBody(['consent_flags' => ['v' => 3, 'a' => 1, 'sd' => 1, 'utm' => 1, 'mk' => 1]]))->assertStatus(202);

    expect(consentLogOnlyRow()->payload['consent_flags'])->toBe(['v' => 3, 'a' => 1, 'sd' => 0, 'utm' => 0, 'mk' => 0]);
});

it('stores a never_offered category as 0 even when categories lists it', function () {
    config([
        'fulmo-forwarder.consent.categories' => ['a', 'om', 'dl'],
        'fulmo-forwarder.consent.never_offered' => ['om'],
    ]);

    consentLogPostJson(consentLogBody(['consent_flags' => ['v' => 3, 'a' => 1, 'om' => 1, 'dl' => 1]]))->assertStatus(202);

    expect(consentLogOnlyRow()->payload['consent_flags'])->toBe(['v' => 3, 'a' => 1, 'om' => 0, 'dl' => 1]);
});

it('keeps the offered outbound click and download flags as sent', function () {
    consentLogPostJson(consentLogBody(['consent_flags' => ['v' => 3, 'a' => 1, 'om' => 1, 'dl' => 0]]))->assertStatus(202);

    expect(consentLogOnlyRow()->payload['consent_flags'])->toBe(['v' => 3, 'a' => 1, 'om' => 1, 'dl' => 0]);
});

it('keeps an offered flag as sent', function (int $flag) {
    consentLogPostJson(consentLogBody(['consent_flags' => ['v' => 3, 'a' => $flag]]))->assertStatus(202);

    expect(consentLogOnlyRow()->payload['consent_flags'])->toBe(['v' => 3, 'a' => $flag]);
})->with([0, 1]);

it('forces the marketing flag off under GPC', function () {
    config(['fulmo-forwarder.consent.categories' => ['a', 'mk']]);

    consentLogPostJson(consentLogBody(['consent_flags' => ['a' => 1, 'mk' => 1]]), ['Sec-GPC' => '1'])->assertStatus(202);

    expect(consentLogOnlyRow()->payload)->toMatchArray(['gpc' => true])
        ->and(consentLogOnlyRow()->payload['consent_flags'])->toBe(['a' => 1, 'mk' => 0]);
});

it('stores the recordings flag as sent while the site offers it', function (array $categories, array $sent, bool $gpc, array $stored) {
    config(['fulmo-forwarder.consent.categories' => $categories, 'fulmo-forwarder.heatmap.enabled' => true]);

    consentLogPostJson(consentLogBody(['consent_flags' => $sent]), $gpc ? ['Sec-GPC' => '1'] : [])->assertStatus(202);

    expect(consentLogOnlyRow()->payload['consent_flags'])->toBe($stored);
})->with([
    'granted' => [['a', 'rec'], ['v' => 3, 'a' => 1, 'rec' => 1], false, ['v' => 3, 'a' => 1, 'rec' => 1]],
    'refused' => [['a', 'rec'], ['v' => 3, 'a' => 1, 'rec' => 0], false, ['v' => 3, 'a' => 1, 'rec' => 0]],
    'not offered' => [['a'], ['v' => 3, 'a' => 1, 'rec' => 1], false, ['v' => 3, 'a' => 1, 'rec' => 0]],
    'without analytics' => [['a', 'rec'], ['v' => 3, 'a' => 0, 'rec' => 1], false, ['v' => 3, 'a' => 0, 'rec' => 0]],
    'under gpc' => [['a', 'rec'], ['v' => 3, 'a' => 1, 'rec' => 1], true, ['v' => 3, 'a' => 1, 'rec' => 0, 'mk' => 0]],
]);

it('refuses an invalid recordings flag', function () {
    config(['fulmo-forwarder.consent.categories' => ['a', 'rec'], 'fulmo-forwarder.heatmap.enabled' => true]);

    consentLogPostJson(consentLogBody(['consent_flags' => ['a' => 1, 'rec' => 2]]))->assertNoContent();

    expect(ConsentOutbox::query()->count())->toBe(0);
});

it('still refuses an invalid value for a flag the site does not offer', function () {
    consentLogPostJson(consentLogBody(['consent_flags' => ['a' => 1, 'mk' => 2]]))->assertNoContent();

    expect(ConsentOutbox::query()->count())->toBe(0);
});

it('keeps only the known flags', function () {
    consentLogPostJson(consentLogBody(['consent_flags' => ['a' => 1, 'v' => 3, 'evil' => 'x', 'ip' => '203.0.113.77']]))->assertStatus(202);

    expect(consentLogOnlyRow()->payload['consent_flags'])->toBe(['a' => 1, 'v' => 3]);
});

it('accepts the optional fields in every allowed shape', function (array $overrides, string $key, mixed $stored) {
    consentLogPostJson(array_filter([...consentLogBody(), ...$overrides], fn (mixed $value): bool => $value !== '__absent__'))->assertStatus(202);

    expect(consentLogOnlyRow()->payload[$key])->toBe($stored);
})->with([
    'tracker id absent' => [['tracker_id' => '__absent__'], 'tracker_id', null],
    'tracker id null' => [['tracker_id' => null], 'tracker_id', null],
    'tracker id 16 chars' => [['tracker_id' => str_repeat('a', 16)], 'tracker_id', str_repeat('a', 16)],
    'policy version absent (an old client)' => [['policy_version' => '__absent__'], 'policy_version', 2],
    'policy version 1' => [['policy_version' => 1], 'policy_version', 1],
    'tc string null' => [['cmp_tc_string' => null], 'cmp_tc_string', null],
    'tc string 2000 chars' => [['cmp_tc_string' => str_repeat('é', 2000)], 'cmp_tc_string', str_repeat('é', 2000)],
    'consent source save' => [['consent_source' => 'save'], 'consent_source', 'save'],
    'consent source reject_all' => [['consent_source' => 'reject_all'], 'consent_source', 'reject_all'],
    'consent source gpc' => [['consent_source' => 'gpc'], 'consent_source', 'gpc'],
]);

it('never stores the user agent', function () {
    consentLogPostJson(consentLogBody(), ['User-Agent' => 'Mozilla/5.0 (Macintosh) Firefox/133.0'])->assertStatus(202);

    $row = consentLogOnlyRow();

    expect($row->payload['user_agent'])->toBeNull()
        ->and((string) json_encode($row->getAttributes()))->not->toContain('Mozilla')->not->toContain('Firefox');
});

it('refuses a declared oversized body with 413 before reading it', function () {
    test()->call('POST', '/consent/consent-log?s='.CONSENT_SITE, server: [
        'CONTENT_TYPE' => 'application/json',
        'CONTENT_LENGTH' => (string) (8 * 1024 + 1),
    ], content: (string) json_encode(consentLogBody()))->assertStatus(413);

    expect(ConsentOutbox::query()->count())->toBe(0);
});

it('does not refuse a declared body of exactly 8192 bytes at the middleware', function () {
    test()->call('POST', '/consent/consent-log?s='.CONSENT_SITE, server: [
        'CONTENT_TYPE' => 'application/json',
        'CONTENT_LENGTH' => (string) (8 * 1024),
    ], content: (string) json_encode(consentLogBody()))->assertStatus(202);
});

it('refuses a body over 8192 bytes sent without Content-Length', function () {
    $raw = (string) json_encode(consentLogBody(['pad' => str_repeat('x', 8 * 1024)]));

    test()->call('POST', '/consent/consent-log?s='.CONSENT_SITE, server: ['CONTENT_TYPE' => 'application/json'], content: $raw)
        ->assertStatus(413);

    expect(ConsentOutbox::query()->count())->toBe(0);
});

it('stores a body of exactly 8192 bytes', function () {
    $padding = 8 * 1024 - strlen((string) json_encode(consentLogBody(['pad' => ''])));
    $raw = (string) json_encode(consentLogBody(['pad' => str_repeat('x', $padding)]));

    expect(strlen($raw))->toBe(8 * 1024);

    consentLogPost($raw)->assertStatus(202);

    expect(ConsentOutbox::query()->count())->toBe(1);
});

it('silently refuses an invalid record and stores nothing', function (string $raw) {
    consentLogPost($raw)->assertNoContent();

    expect(ConsentOutbox::query()->count())->toBe(0);
})->with([
    'not json' => 'a=1',
    'a json list' => '[1, 2]',
    'empty body' => '',
    'tracker id empty' => fn (): string => (string) json_encode(consentLogBody(['tracker_id' => ''])),
    'tracker id too long' => fn (): string => (string) json_encode(consentLogBody(['tracker_id' => str_repeat('a', 17)])),
    'tracker id upper case' => fn (): string => (string) json_encode(consentLogBody(['tracker_id' => 'ABC'])),
    'tracker id a number' => fn (): string => (string) json_encode(consentLogBody(['tracker_id' => 12])),
    'flags absent' => fn (): string => (string) json_encode(array_diff_key(consentLogBody(), ['consent_flags' => true])),
    'flags null' => fn (): string => (string) json_encode(consentLogBody(['consent_flags' => null])),
    'flags a list' => fn (): string => (string) json_encode(consentLogBody(['consent_flags' => [1, 0]])),
    'flags empty' => '{"tracker_id":"ab12","consent_flags":{},"consent_source":"accept_all"}',
    'flags only unknown' => fn (): string => (string) json_encode(consentLogBody(['consent_flags' => ['evil' => 1]])),
    'flag 2' => fn (): string => (string) json_encode(consentLogBody(['consent_flags' => ['a' => 2]])),
    'flag a string' => fn (): string => (string) json_encode(consentLogBody(['consent_flags' => ['a' => '1']])),
    'flag a bool' => fn (): string => (string) json_encode(consentLogBody(['consent_flags' => ['a' => true]])),
    'flag a float' => '{"consent_flags":{"a":1.0},"consent_source":"accept_all"}',
    'v a string' => fn (): string => (string) json_encode(consentLogBody(['consent_flags' => ['a' => 1, 'v' => '2']])),
    'source absent' => fn (): string => (string) json_encode(array_diff_key(consentLogBody(), ['consent_source' => true])),
    'source unknown' => fn (): string => (string) json_encode(consentLogBody(['consent_source' => 'cmp_other'])),
    'source a number' => fn (): string => (string) json_encode(consentLogBody(['consent_source' => 1])),
    'policy version 0' => fn (): string => (string) json_encode(consentLogBody(['policy_version' => 0])),
    'policy version a string' => fn (): string => (string) json_encode(consentLogBody(['policy_version' => '2'])),
    'policy version null' => fn (): string => (string) json_encode(consentLogBody(['policy_version' => null])),
    'tc string too long' => fn (): string => (string) json_encode(consentLogBody(['cmp_tc_string' => str_repeat('x', 2001)])),
]);

it('silently refuses another site', function (string $site) {
    consentLogPost((string) json_encode(consentLogBody()), site: $site)->assertNoContent();

    expect(ConsentOutbox::query()->count())->toBe(0);
})->with(['other.example', 'evilexample.com', 'EXAMPLE.COM', '']);

it('refuses every record while no site is configured', function () {
    config(['fulmo-forwarder.site' => '']);

    consentLogPost((string) json_encode(consentLogBody()), site: '')->assertNoContent();
    consentLogPost((string) json_encode(consentLogBody()), site: CONSENT_SITE)->assertNoContent();

    expect(ConsentOutbox::query()->count())->toBe(0);
});

it('stores proofs while the tracker is disabled', function () {
    config(['fulmo-forwarder.enabled' => false]);

    consentLogPostJson(consentLogBody())->assertStatus(202);

    expect(ConsentOutbox::query()->count())->toBe(1);
});

it('answers 404 while the consent side is disabled', function () {
    config(['fulmo-forwarder.consent.enabled' => false]);

    consentLogPostJson(consentLogBody())->assertNotFound();

    expect(ConsentOutbox::query()->count())->toBe(0);
});

it('answers 503 when the proof cannot be stored', function () {
    // Not Schema::drop: DDL commits on MariaDB and would leave the table gone for later tests.
    ConsentOutbox::creating(fn (): never => throw new RuntimeException('database down'));

    consentLogPostJson(consentLogBody())->assertStatus(503)->assertContent('');
});

it('logs only the exception class and code when the outbox throws', function () {
    $log = Log::spy();
    ConsentOutbox::creating(fn (): never => throw new RuntimeException(
        'insert into consent_outbox values (ab12cd34, accept_all, 192.0.2.77)', 7,
    ));

    consentLogPostJson(consentLogBody())->assertStatus(503)->assertContent('');

    $log->shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context): bool {
        $dump = $message.json_encode($context);

        return $context === ['exception' => RuntimeException::class, 'code' => 7]
            && ! str_contains($dump, 'ab12cd34')
            && ! str_contains($dump, 'accept_all')
            && ! str_contains($dump, CONSENT_VISITOR_IP);
    });
});

it('is stateless: no session or CSRF middleware and no session cookie', function () {
    $response = consentLogPostJson(consentLogBody())->assertStatus(202);

    expect(collect($response->headers->getCookies())->map->getName()->all())
        ->not->toContain(config('session.cookie'))
        ->not->toContain('XSRF-TOKEN');
});

it('follows a custom consent prefix', function () {
    consentReset();
    $this->refreshApplication();
    $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations');
    consentBoot(['routes.consent_prefix' => 'privacy/banner']);

    expect(route('fulmo.consent.log', absolute: false))->toBe('/privacy/banner/consent-log');

    consentLogPost((string) json_encode(consentLogBody()), url: '/privacy/banner/consent-log')->assertStatus(202);
    consentLogPost((string) json_encode(consentLogBody()), url: '/consent/consent-log')->assertNotFound();
});

it('limits the proofs from one visitor address to 20 a minute', function () {
    foreach (range(1, 20) as $ignored) {
        consentLogPostJson(consentLogBody())->assertStatus(202);
    }

    consentLogPostJson(consentLogBody())->assertTooManyRequests();
});

it('follows limits.consent_log_per_ip', function () {
    config(['fulmo-forwarder.limits.consent_log_per_ip' => 2]);

    consentLogPostJson(consentLogBody())->assertStatus(202);
    consentLogPostJson(consentLogBody())->assertStatus(202);
    consentLogPostJson(consentLogBody())->assertTooManyRequests();
});

it('counts a whole IPv6 /64 as one visitor', function () {
    config(['fulmo-forwarder.limits.consent_log_per_ip' => 2]);
    $raw = (string) json_encode(consentLogBody());

    consentLogPost($raw, ip: '2001:db8:1:2::1')->assertStatus(202);
    consentLogPost($raw, ip: '2001:db8:1:2:ffff:ffff:ffff:fffe')->assertStatus(202);
    consentLogPost($raw, ip: '2001:db8:1:2:abcd::9')->assertTooManyRequests();

    // The next /64 has its own budget.
    consentLogPost($raw, ip: '2001:db8:1:3::1')->assertStatus(202);
});

it('keys the limiter on an app-key HMAC of the network, never the address', function () {
    $request = Request::create('/consent/consent-log', 'POST', server: ['REMOTE_ADDR' => CONSENT_VISITOR_IP]);
    $key = ConsentRateKey::for('consent-log', $request);

    expect($key)->toBe('consent-log:'.hash_hmac('sha256', CONSENT_VISITOR_IP, (string) config('app.key')))
        ->not->toContain(CONSENT_VISITOR_IP)
        ->not->toContain(hash('sha256', CONSENT_VISITOR_IP))
        ->not->toContain(md5(CONSENT_VISITOR_IP))
        ->and(ConsentRateKey::network('2001:db8:1:2:3:4:5:6'))->toBe(ConsentRateKey::network('2001:db8:1:2::1'))
        ->and(ConsentRateKey::network('2001:db8:1:2::1'))->not->toBe(ConsentRateKey::network('2001:db8:1:3::1'))
        ->and(ConsentRateKey::network('192.0.2.1'))->toBe('192.0.2.1')
        ->and(ConsentRateKey::network('::ffff:192.0.2.1'))->toBe('192.0.2.1');
});

it('follows limits.consent_log for all visitors together', function () {
    config(['fulmo-forwarder.limits.consent_log' => 3, 'fulmo-forwarder.limits.consent_log_per_ip' => 50]);
    $raw = (string) json_encode(consentLogBody());

    foreach (['192.0.2.1', '192.0.2.2', '192.0.2.3'] as $ip) {
        consentLogPost($raw, ip: $ip)->assertStatus(202);
    }

    consentLogPost($raw, ip: '192.0.2.4')->assertTooManyRequests();
});

it('enforces the default global ceiling of 100 across addresses', function () {
    config(['fulmo-forwarder.limits.consent_log_per_ip' => 1000]);
    $raw = (string) json_encode(consentLogBody());

    foreach (range(1, 100) as $i) {
        consentLogPost($raw, ip: '192.0.2.'.$i)->assertStatus(202);
    }

    consentLogPost($raw, ip: '192.0.2.200')->assertTooManyRequests();
});

it('stops writing above the pending outbox cap with a 503', function () {
    config(['fulmo-forwarder.consent.outbox_cap' => 2]);

    foreach (range(1, 2) as $ignored) {
        consentLogPostJson(consentLogBody())->assertStatus(202);
    }

    consentLogPostJson(consentLogBody())->assertStatus(503)->assertContent('');
    expect(ConsentOutbox::query()->count())->toBe(2);

    // Delivered rows do not count against the cap.
    ConsentOutbox::query()->update(['forwarded_at' => now()]);
    consentLogPostJson(consentLogBody())->assertStatus(202);
});

it('sends the proof once after the response in after_response mode, without touching the outbox', function () {
    config(['fulmo-forwarder.consent.proof' => 'after_response']);
    $transport = new ConsentFakeProofTransport;
    app()->instance(ConsentProofTransport::class, $transport);

    consentLogPostJson(consentLogBody(), ['CF-IPCountry' => 'NL'])->assertStatus(202)->assertContent('');

    expect(ConsentOutbox::query()->count())->toBe(0)
        ->and($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['id'])->toMatch('/^[0-9a-f-]{36}$/')
        ->and($transport->calls[0]['record'])->toMatchArray([
            's' => CONSENT_SITE,
            'consent_source' => 'accept_all',
            'country' => 'NL',
            'user_agent' => null,
        ]);
});

it('ignores the outbox cap in after_response mode', function () {
    config(['fulmo-forwarder.consent.proof' => 'after_response', 'fulmo-forwarder.consent.outbox_cap' => 0]);
    app()->instance(ConsentProofTransport::class, new ConsentFakeProofTransport);

    consentLogPostJson(consentLogBody())->assertStatus(202);
});

it('answers 204 and logs only the exception class and code when the record builder throws', function () {
    $log = Log::spy();
    // A non-string site makes the builder's (string) cast raise (Array to string conversion).
    config(['fulmo-forwarder.site' => ['ab12cd34']]);

    consentLogPostJson(consentLogBody())->assertNoContent();

    $log->shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context): bool {
        $dump = $message.json_encode($context);

        return array_keys($context) === ['exception', 'code']
            && is_string($context['exception'])
            && is_int($context['code'])
            && ! str_contains($dump, 'ab12cd34')
            && ! str_contains($dump, 'accept_all')
            && ! str_contains($dump, CONSENT_VISITOR_IP);
    });
    expect(ConsentOutbox::query()->count())->toBe(0);
});
