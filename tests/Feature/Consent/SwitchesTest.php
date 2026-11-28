<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Queue;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;
use ThreeOhEight\Fulmo\Models\ConsentOutbox;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/../Tracker/helpers.php';

/*
| enabled (FULMO_TRACKER_ENABLED) switches the tracker only: the beacon, the
| loader and its CSP source. consent.enabled (FULMO_CONSENT_ENABLED) switches
| the banner bundle and the consent routes. GET {prefix}/config answers while
| either is on.
*/

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations');
    consentBoot(['script_url' => 'https://fulmo.example.com/js/track.js']);
    Queue::fake();
});

afterEach(fn () => consentReset());

it('gates each endpoint and tag by its own switch', function (bool $tracker, bool $consent) {
    config(['fulmo-forwarder.enabled' => $tracker, 'fulmo-forwarder.consent.enabled' => $consent]);

    $html = Blade::render('<x-fulmo::tracker />');

    expect(preg_match('#<script[^>]*src="/vendor/fulmo/fulmo-consent\.min\.js(\?v=[0-9a-f]{12})?"#', $html))->toBe($consent ? 1 : 0)
        ->and(str_contains($html, 'data-fulmo-tracker'))->toBe($tracker)
        ->and(Fulmo::cspSources())->toBe($tracker ? ['https://fulmo.example.com/js/track.js'] : []);

    consentConfigGet()->assertStatus($consent ? 200 : 404);
    consentLogPostJson(consentLogBody())->assertStatus($consent ? 202 : 404);
    consentConfigGet(url: '/fulmo/config')->assertStatus($tracker || $consent ? 200 : 404);
    trackerPost(trackerBeacon())->assertStatus($tracker ? 204 : 404);

    expect(ConsentOutbox::query()->count())->toBe($consent ? 1 : 0);
    Queue::assertPushed(ForwardEvent::class, $tracker ? 1 : 0);
})->with([
    'tracker off, consent on' => [false, true],
    'both off' => [false, false],
    'both on' => [true, true],
    'tracker on, consent off' => [true, false],
]);

it('keeps the consent side on by default with the tracker off', function () {
    config(['fulmo-forwarder.enabled' => false]);

    expect(config('fulmo-forwarder.consent.enabled'))->toBeTrue()
        ->and(Fulmo::enabled())->toBeFalse()
        ->and(Fulmo::consentEnabled())->toBeTrue()
        ->and(Fulmo::trackerEnabled())->toBeFalse();
});
