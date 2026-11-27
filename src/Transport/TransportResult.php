<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Transport;

/**
 * The outcome of one delivery attempt, independent of how it was made.
 *
 * Exactly one of three shapes: Fulmo answered (status set), Fulmo could not
 * be reached (status and skipped both null), or nothing was attempted
 * (skipped set to one of the SKIPPED_* reasons). `retryAfter` is the raw
 * Retry-After header of a 429, `error` a short reason for the outbox row; it
 * never holds the delivered payload.
 */
final readonly class TransportResult
{
    /** No URL, source id or secret configured. */
    public const string SKIPPED_NOT_CONFIGURED = 'not_configured';

    /** A plain http URL outside local and testing. */
    public const string SKIPPED_INSECURE = 'insecure';

    /** A recent connection failure opened the circuit breaker. */
    public const string SKIPPED_CIRCUIT_OPEN = 'circuit_open';

    private function __construct(
        public ?int $status,
        public ?string $skipped,
        public string $retryAfter,
        public string $error,
    ) {}

    /** Fulmo took the delivery. */
    public static function delivered(): self
    {
        return new self(200, null, '', '');
    }

    /** Fulmo answered with this status. */
    public static function response(int $status, string $retryAfter = '', string $error = ''): self
    {
        return new self($status, null, $retryAfter, $error);
    }

    /** Fulmo could not be reached (connection failure or timeout). */
    public static function unreachable(string $error = ''): self
    {
        return new self(null, null, '', $error);
    }

    /** Nothing was sent, for one of the SKIPPED_* reasons. */
    public static function skipped(string $reason): self
    {
        return new self(null, $reason, '', '');
    }

    public function isDelivered(): bool
    {
        return $this->status === 200;
    }

    public function isUnreachable(): bool
    {
        return $this->status === null && $this->skipped === null;
    }

    public function isSkipped(): bool
    {
        return $this->skipped !== null;
    }

    /** A 401 or 403: this app's source id, secret or domain is misconfigured. */
    public function isAuthRefused(): bool
    {
        return $this->status === 401 || $this->status === 403;
    }

    public function isThrottled(): bool
    {
        return $this->status === 429;
    }

    public function isServerError(): bool
    {
        return $this->status !== null && $this->status >= 500;
    }
}
