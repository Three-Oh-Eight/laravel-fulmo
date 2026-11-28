<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Tracker\ScriptVersion;

require_once __DIR__.'/helpers.php';

const SCRIPT_VERSION_SCRIPT = 'https://fulmo.example.com/js/track.js';

const SCRIPT_VERSION_SOURCE = 'https://fulmo.example.com/js/track.js.version';

beforeEach(function () {
    config([
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => TRACKER_SITE,
        'fulmo-forwarder.script_url' => SCRIPT_VERSION_SCRIPT,
        'fulmo-forwarder.script_version.enabled' => true,
    ]);
});

/** Resolve the tracker URL, then run the refresh it deferred, as after a response. */
function scriptVersionAfterResponse(): string
{
    $url = Fulmo::trackerScriptUrl();
    defer()->invoke();

    return $url;
}

/** Fake the version source with one answer per call. */
function scriptVersionFake(mixed ...$answers): void
{
    Http::fake([SCRIPT_VERSION_SOURCE => Http::sequence(array_values($answers))]);
}

it('appends the version Fulmo publishes to the track.js url', function () {
    scriptVersionFake(Http::response(['version' => 'abc123def456']));

    expect(scriptVersionAfterResponse())->toBe(SCRIPT_VERSION_SCRIPT)
        ->and(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT.'?v=abc123def456')
        ->and(Fulmo::scriptUrl())->toBe(SCRIPT_VERSION_SCRIPT)
        ->and(Fulmo::cspSources())->toBe([SCRIPT_VERSION_SCRIPT]);

    Http::assertSent(fn (Request $request): bool => $request->url() === SCRIPT_VERSION_SOURCE && $request->method() === 'GET');
});

it('never asks Fulmo while rendering', function () {
    scriptVersionFake(Http::response(['version' => 'abc123def456']));

    Fulmo::trackerScriptUrl();
    Fulmo::trackerScriptUrl();

    Http::assertNothingSent();
});

it('asks Fulmo once within the ttl', function () {
    scriptVersionFake(Http::response(['version' => 'abc123def456']), Http::response(['version' => 'fff000fff000']));

    scriptVersionAfterResponse();

    $this->travel(599)->seconds();

    expect(scriptVersionAfterResponse())->toBe(SCRIPT_VERSION_SCRIPT.'?v=abc123def456');
    Http::assertSentCount(1);
});

it('schedules one refresh however often the url is resolved', function () {
    scriptVersionFake(Http::response(['version' => 'abc123def456']));

    Fulmo::trackerScriptUrl();
    Fulmo::trackerScriptUrl();
    Fulmo::trackerScriptUrl();
    defer()->invoke();

    Http::assertSentCount(1);
});

it('skips the fetch while another process holds the refresh lock', function () {
    scriptVersionFake(Http::response(['version' => 'abc123def456']));
    $lock = Cache::lock(ScriptVersion::CACHE_PREFIX.sha1(SCRIPT_VERSION_SOURCE).':lock', 10);
    $lock->get();

    expect(scriptVersionAfterResponse())->toBe(SCRIPT_VERSION_SCRIPT);
    Http::assertNothingSent();

    $lock->release();
});

it('refreshes after the ttl and follows a new version', function () {
    scriptVersionFake(Http::response(['version' => 'abc123def456']), Http::response(['version' => 'fff000fff000']));

    scriptVersionAfterResponse();
    $this->travel(601)->seconds();

    expect(scriptVersionAfterResponse())->toBe(SCRIPT_VERSION_SCRIPT.'?v=abc123def456')
        ->and(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT.'?v=fff000fff000');
    Http::assertSentCount(2);
});

it('follows a configured ttl', function () {
    config(['fulmo-forwarder.script_version.ttl' => 30]);
    scriptVersionFake(Http::response(['version' => 'abc123def456']), Http::response(['version' => 'fff000fff000']));

    scriptVersionAfterResponse();
    $this->travel(31)->seconds();
    scriptVersionAfterResponse();

    expect(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT.'?v=fff000fff000');
    Http::assertSentCount(2);
});

it('keeps the last known version when a refresh fails', function (mixed $failure) {
    scriptVersionFake(Http::response(['version' => 'abc123def456']), $failure);

    scriptVersionAfterResponse();
    $this->travel(601)->seconds();

    expect(scriptVersionAfterResponse())->toBe(SCRIPT_VERSION_SCRIPT.'?v=abc123def456')
        ->and(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT.'?v=abc123def456');
    Http::assertSentCount(2);
})->with([
    'server error' => [fn () => Http::response('oops', 503)],
    'timeout' => [fn () => Http::failedConnection('Operation timed out after 2000 milliseconds')],
    'no version in the body' => [fn () => Http::response(['nope' => true])],
    'unsafe version' => [fn () => Http::response(['version' => '"><script>'])],
    'not json' => [fn () => Http::response('<html>', 200, ['Content-Type' => 'text/html'])],
]);

it('retries a failed refresh within a minute, not a whole ttl', function () {
    scriptVersionFake(Http::response('oops', 503), Http::response(['version' => 'abc123def456']));

    expect(scriptVersionAfterResponse())->toBe(SCRIPT_VERSION_SCRIPT)
        ->and(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT);

    $this->travel(61)->seconds();
    scriptVersionAfterResponse();

    expect(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT.'?v=abc123def456');
});

it('uses the bare url without an exception when the version source is missing or times out', function (mixed $answer) {
    scriptVersionFake($answer);

    expect(scriptVersionAfterResponse())->toBe(SCRIPT_VERSION_SCRIPT)
        ->and(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT);
    Http::assertSentCount(1);
})->with([
    '404' => [fn () => Http::response('Not Found', 404)],
    'timeout' => [fn () => Http::failedConnection('Operation timed out after 2000 milliseconds')],
]);

it('caches a 404 as no version for the ttl and drops the last known version', function () {
    scriptVersionFake(
        Http::response(['version' => 'abc123def456']),
        Http::response('Not Found', 404),
        Http::response(['version' => 'fff000fff000']),
    );

    scriptVersionAfterResponse();
    $this->travel(601)->seconds();
    scriptVersionAfterResponse();

    expect(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT);

    $this->travel(599)->seconds();
    expect(scriptVersionAfterResponse())->toBe(SCRIPT_VERSION_SCRIPT);
    Http::assertSentCount(2);
});

it('serves the long-lived copy when the fresh entry is gone', function () {
    scriptVersionFake(Http::response(['version' => 'abc123def456']), Http::failedConnection('down'));

    scriptVersionAfterResponse();
    Cache::forget(ScriptVersion::CACHE_PREFIX.sha1(SCRIPT_VERSION_SOURCE));

    expect(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT.'?v=abc123def456');
});

it('uses the bare url and asks nothing with the switch off', function () {
    config(['fulmo-forwarder.script_version.enabled' => false]);
    scriptVersionFake(Http::response(['version' => 'abc123def456']));

    expect(scriptVersionAfterResponse())->toBe(SCRIPT_VERSION_SCRIPT)
        ->and(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT);
    Http::assertNothingSent();
});

it('derives the version source from a custom script url', function () {
    config(['fulmo-forwarder.script_url' => 'https://cdn.example.org/fulmo/track.js?site=x#top']);
    Http::fake(['https://cdn.example.org/fulmo/track.js.version' => Http::response(['version' => 'abc123def456'])]);

    scriptVersionAfterResponse();

    expect(Fulmo::trackerScriptUrl())->toBe('https://cdn.example.org/fulmo/track.js?site=x&v=abc123def456#top');
});

it('reads the version from a configured source url', function () {
    config(['fulmo-forwarder.script_version.url' => 'https://versions.example.org/track.json']);
    Http::fake(['https://versions.example.org/track.json' => Http::response(['version' => 'abc123def456'])]);

    scriptVersionAfterResponse();

    expect(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT.'?v=abc123def456');
});

it('skips versioning for a script url that is not absolute http(s)', function (string $scriptUrl) {
    config(['fulmo-forwarder.script_url' => $scriptUrl]);

    expect(scriptVersionAfterResponse())->toBe($scriptUrl)
        ->and(Fulmo::trackerScriptUrl())->toBe($scriptUrl);
    Http::assertNothingSent();
})->with([
    'relative' => ['/js/track.js'],
    'protocol relative' => ['//fulmo.example.com/js/track.js'],
]);

it('keeps the bare url when the cache store fails', function () {
    Cache::shouldReceive('get')->andThrow(new RuntimeException('cache down'));

    expect(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT);
});

it('renders the versioned track.js url in the component', function () {
    scriptVersionFake(Http::response(['version' => 'abc123def456']));
    scriptVersionAfterResponse();

    $html = Blade::render('<x-fulmo::tracker />');

    expect($html)->toMatch('#var scriptUrl = [\'"]https:\\\\?/\\\\?/fulmo\.example\.com\\\\?/js\\\\?/track\.js\?v=abc123def456[\'"];#')
        ->and($html)->not->toContain('fff000');
});

it('logs nothing when the refresh after a response fails', function (string $failure) {
    $answer = fn () => match ($failure) {
        'unreachable' => Http::failedConnection('down'),
        'server error' => Http::response('', 503),
        'invalid body' => Http::response(['version' => '../../evil']),
    };
    scriptVersionFake($answer(), $answer());
    app('router')->get('/script-version-page', fn () => Blade::render('<x-fulmo::tracker />'));
    $log = trackerRecordLog();

    $this->get('/script-version-page')->assertOk();
    $this->travel(61)->seconds();
    $this->get('/script-version-page')->assertOk();

    Http::assertSentCount(2);
    expect($log->calls)->toBe([])
        ->and(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT);
})->with(['unreachable', 'server error', 'invalid body']);

it('refreshes the version after an http response', function () {
    scriptVersionFake(Http::response(['version' => 'abc123def456']));
    app('router')->get('/script-version-page', fn () => Blade::render('<x-fulmo::tracker />'));

    $this->get('/script-version-page')->assertOk()->assertDontSee('?v=abc123def456', false);

    Http::assertSentCount(1);
    expect(Fulmo::trackerScriptUrl())->toBe(SCRIPT_VERSION_SCRIPT.'?v=abc123def456');
});
