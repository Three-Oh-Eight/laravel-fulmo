<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Transport;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Contracts\RecordingTransport;
use ThreeOhEight\Fulmo\Recording\Recording;

/**
 * The signed HTTP channel to Fulmo's webhooks as the consent source this app
 * is known by (config fulmo-forwarder.transport: url, source_id, secret).
 * Events go to {url}/webhook/analytics, consent proofs to {url}/webhook/consent,
 * recordings to {url}/webhook/heatmap|forms|sessions, each as
 * `{"events":[item]}` with exactly one item, signed by WebhookSigner over the
 * exact bytes posted.
 *
 * One class serves all three contracts: the signer, the timeouts and the
 * circuit breaker are shared, only the path differs.
 *
 * No redirects are followed: a 3xx would replay the signed body to wherever
 * it points, so it comes back as a plain status. A connection failure opens
 * the circuit breaker (a cache flag) for transport.circuit_breaker_seconds;
 * while it is open nothing is sent, so an unreachable Fulmo does not hold a
 * worker for another timeout per item. Nothing is logged here.
 */
final class HttpTransport implements ConsentProofTransport, EventTransport, RecordingTransport
{
    /** The cache flag set while Fulmo is considered unreachable. */
    public const string CIRCUIT_KEY = 'fulmo-forwarder:circuit-open';

    public const string ANALYTICS_PATH = '/webhook/analytics';

    public const string CONSENT_PATH = '/webhook/consent';

    /**
     * @param  array<string, mixed>  $event
     */
    public function send(array $event, string $deliveryId): TransportResult
    {
        return $this->post(self::ANALYTICS_PATH, self::body($event), $deliveryId);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public function sendProof(array $record, string $deliveryId): TransportResult
    {
        return $this->post(self::CONSENT_PATH, self::body($record), $deliveryId);
    }

    /**
     * Posts a recording envelope to the feature's webhook (Recording::webhookPath()).
     *
     * @param  array<string, mixed>  $envelope
     */
    public function sendRecording(Recording $recording, array $envelope, string $deliveryId): TransportResult
    {
        return $this->post(
            $recording->webhookPath(),
            self::recordingBody($envelope),
            $deliveryId,
            (int) config('fulmo-forwarder.transport.recording_timeout', 15),
            $recording->circuitKey(),
        );
    }

    /**
     * The exact body that is signed and posted for one item.
     *
     * @param  array<string, mixed>  $item
     */
    public static function body(array $item): string
    {
        return (string) json_encode(['events' => [$item]], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The exact body that is signed and posted for one recording envelope.
     * Unicode stays unescaped: a \uXXXX escape would grow browser text up to
     * 3x past Fulmo's body cap (Recording::fulmoMaxBodyBytes()).
     *
     * @param  array<string, mixed>  $envelope
     */
    public static function recordingBody(array $envelope): string
    {
        return (string) json_encode(
            ['events' => [$envelope]],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }

    /** Whether a URL, a source id and a secret are all set. */
    public function configured(): bool
    {
        return $this->url() !== '' && WebhookSigner::fromConfig()->configured();
    }

    /**
     * The bodies carry a session id or user agent and the signature would be
     * readable on the wire: plain http only on a local or test box.
     */
    public function secure(): bool
    {
        return str_starts_with($this->url(), 'https://') || App::environment(['local', 'testing']);
    }

    /** Whether a recent connection failure has opened the circuit. */
    public function tripped(): bool
    {
        return Cache::has(self::CIRCUIT_KEY);
    }

    /**
     * @param  ?int  $timeout  seconds; null reads transport.timeout
     * @param  string  $circuitKey  the breaker flag this delivery checks and opens
     */
    private function post(string $path, string $body, string $deliveryId, ?int $timeout = null, string $circuitKey = self::CIRCUIT_KEY): TransportResult
    {
        if (! $this->configured()) {
            return TransportResult::skipped(TransportResult::SKIPPED_NOT_CONFIGURED);
        }

        if (! $this->secure()) {
            return TransportResult::skipped(TransportResult::SKIPPED_INSECURE);
        }

        if (Cache::has($circuitKey)) {
            return TransportResult::skipped(TransportResult::SKIPPED_CIRCUIT_OPEN);
        }

        try {
            $response = Http::timeout(max(1, $timeout ?? (int) config('fulmo-forwarder.transport.timeout', 3)))
                ->connectTimeout(max(1, (int) config('fulmo-forwarder.transport.connect_timeout', 2)))
                ->withoutRedirecting()
                ->withHeaders(WebhookSigner::fromConfig()->headers($body, $deliveryId))
                ->withBody($body, 'application/json')
                ->post($this->url().$path);
        } catch (ConnectionException $e) {
            Cache::put($circuitKey, true, max(1, (int) config('fulmo-forwarder.transport.circuit_breaker_seconds', 60)));

            return TransportResult::unreachable(Str::limit($e->getMessage(), 250, ''));
        }

        if ($response->status() === 200) {
            return TransportResult::delivered();
        }

        return TransportResult::response(
            $response->status(),
            $response->header('Retry-After'),
            Str::limit($response->body(), 250, ''),
        );
    }

    private function url(): string
    {
        return rtrim((string) config('fulmo-forwarder.transport.url'), '/');
    }
}
