<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Transport\TransportResult;

const CONSENT_SITE = 'example.com';

/** An address inside the trusted proxy range set up by consentBoot(). */
const CONSENT_EDGE_IP = '172.70.1.10';

/** An address outside the trusted range: somebody reaching the origin directly. */
const CONSENT_DIRECT_IP = '198.51.100.7';

const CONSENT_VISITOR_IP = '192.0.2.77';

/**
 * Enable the forwarder for the site, apply config overrides (dot keys, under
 * fulmo-forwarder.), trust the edge range and register the package routes,
 * which the provider deliberately does not do.
 *
 * @param  array<string, mixed>  $config
 */
function consentBoot(array $config = []): void
{
    config([
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => CONSENT_SITE,
        'fulmo-forwarder.consent.categories' => ['a', 'om', 'dl'],
    ]);

    foreach ($config as $key => $value) {
        config(['fulmo-forwarder.'.$key => $value]);
    }

    // The framework's TrustProxies middleware resets Request::setTrustedProxies on every request.
    TrustProxies::at(['172.70.0.0/13']);

    Fulmo::routes();
    Route::getRoutes()->refreshNameLookups();
}

/** The trusted proxy list is static state on the Request class: reset it. */
function consentReset(): void
{
    TrustProxies::flushState();
    Request::setTrustedProxies([], -1);
}

/**
 * @param  array<string, string>  $headers
 */
function consentConfigGet(array $headers = [], string $ip = CONSENT_EDGE_IP, string $url = '/consent/config'): TestResponse
{
    return test()->withCredentials()->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders($headers)->getJson($url);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function consentLogBody(array $overrides = []): array
{
    return [
        'tracker_id' => 'ab12cd34',
        'consent_flags' => ['v' => 3, 'a' => 1],
        'consent_source' => 'accept_all',
        'policy_version' => 3,
        ...$overrides,
    ];
}

/**
 * Post a raw body the way the banner does: JSON, no cookies, through a trusted
 * edge (X-Forwarded-For) for the visitor $ip.
 *
 * @param  array<string, string>  $headers
 */
function consentLogPost(string $raw, array $headers = [], string $site = CONSENT_SITE, string $ip = CONSENT_VISITOR_IP, string $peer = CONSENT_EDGE_IP, string $url = '/consent/consent-log'): TestResponse
{
    $server = ['REMOTE_ADDR' => $peer, 'CONTENT_TYPE' => 'application/json', 'HTTP_X_FORWARDED_FOR' => $ip];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', $url.'?s='.urlencode($site), server: $server, content: $raw);
}

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function consentLogPostJson(array $body, array $headers = []): TestResponse
{
    return consentLogPost((string) json_encode($body, JSON_UNESCAPED_UNICODE), $headers);
}

/** A proof transport double that records what it is asked to send. */
final class ConsentFakeProofTransport implements ConsentProofTransport
{
    /** @var list<array{record: array<string, mixed>, id: string}> */
    public array $calls = [];

    public function sendProof(array $record, string $deliveryId): TransportResult
    {
        $this->calls[] = ['record' => $record, 'id' => $deliveryId];

        return TransportResult::delivered();
    }
}
