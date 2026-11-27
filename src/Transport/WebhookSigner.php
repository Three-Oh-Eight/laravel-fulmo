<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Transport;

/**
 * Signs one raw body the way Fulmo's webhook verification expects it from a
 * consent source:
 *
 *   X-Consent-Source:    the source id Fulmo knows this app by
 *   X-Webhook-Id:        the caller's delivery id, identical on every retry
 *   X-Webhook-Timestamp: unix seconds at send time (300 s window)
 *   X-Webhook-Signature: sha256={hex HMAC-SHA256(secret, "{timestamp}.{raw body}")}
 *
 * The signature covers the exact bytes that are sent, so the caller must post
 * the same string it passed in here.
 */
final readonly class WebhookSigner
{
    public function __construct(
        private string $sourceId,
        #[\SensitiveParameter]
        private string $secret,
    ) {}

    /** A signer for the source id and secret in config('fulmo-forwarder.transport'). */
    public static function fromConfig(): self
    {
        return new self(
            (string) config('fulmo-forwarder.transport.source_id'),
            (string) config('fulmo-forwarder.transport.secret'),
        );
    }

    /** Whether both a source id and a secret are set. */
    public function configured(): bool
    {
        return $this->sourceId !== '' && $this->secret !== '';
    }

    /** The bare signature value, `sha256={hex}`, for one timestamp and raw body. */
    public function signature(string $body, int|string $timestamp): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $this->secret);
    }

    /**
     * The four signing headers (plus Accept) for one raw body.
     *
     * @return array<string, string>
     */
    public function headers(string $body, string $deliveryId, ?int $timestamp = null): array
    {
        $timestamp = (string) ($timestamp ?? now()->getTimestamp());

        return [
            'X-Consent-Source' => $this->sourceId,
            'X-Webhook-Id' => $deliveryId,
            'X-Webhook-Timestamp' => $timestamp,
            'X-Webhook-Signature' => $this->signature($body, $timestamp),
            'Accept' => 'application/json',
        ];
    }
}
