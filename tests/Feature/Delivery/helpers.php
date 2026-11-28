<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Transport\TransportResult;

const DELIVERY_URL = 'https://fulmo.example.com';

const DELIVERY_SOURCE = 'example-site';

const DELIVERY_SECRET = 'delivery-secret-0123456789';

/**
 * Records every call made on the log facade so tests can assert on levels,
 * messages and context arrays.
 */
final class DeliveryLogRecorder
{
    /** @var list<array{level: string, message: mixed, context: mixed}> */
    public array $calls = [];

    /** The framework's deprecation notices (the `deprecations` channel), kept out of $calls. */
    public ?self $deprecations = null;

    public function channel(?string $channel = null): self
    {
        if ($channel === 'deprecations') {
            return $this->deprecations ??= new self;
        }

        $this->calls[] = ['level' => 'channel', 'message' => $channel, 'context' => []];

        return $this;
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $level, array $arguments): void
    {
        $this->calls[] = ['level' => $level, 'message' => $arguments[0] ?? null, 'context' => $arguments[1] ?? []];
    }

    /** @return list<array{level: string, message: mixed, context: mixed}> */
    public function level(string $level): array
    {
        return array_values(array_filter($this->calls, fn (array $call): bool => $call['level'] === $level));
    }

    public function dump(): string
    {
        return (string) json_encode($this->calls);
    }
}

/** Swap the log facade for a recorder. */
function deliveryRecordLog(): DeliveryLogRecorder
{
    $recorder = new DeliveryLogRecorder;
    Log::swap($recorder);

    return $recorder;
}

function deliveryConfigure(): void
{
    config([
        'fulmo-forwarder.transport.url' => DELIVERY_URL,
        'fulmo-forwarder.transport.source_id' => DELIVERY_SOURCE,
        'fulmo-forwarder.transport.secret' => DELIVERY_SECRET,
    ]);
}

/**
 * A transport double for both contracts; the responder gets the payload, the
 * delivery id and the zero-based call index.
 */
final class DeliveryFakeTransport implements ConsentProofTransport, EventTransport
{
    /** @var list<array{payload: array<string, mixed>, id: string}> */
    public array $calls = [];

    /**
     * @param  Closure(array<string, mixed>, string, int): TransportResult  $responder
     */
    public function __construct(private Closure $responder) {}

    public function send(array $event, string $deliveryId): TransportResult
    {
        return $this->record($event, $deliveryId);
    }

    public function sendProof(array $record, string $deliveryId): TransportResult
    {
        return $this->record($record, $deliveryId);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function record(array $payload, string $id): TransportResult
    {
        $this->calls[] = ['payload' => $payload, 'id' => $id];

        return ($this->responder)($payload, $id, count($this->calls) - 1);
    }
}

/**
 * @param  Closure(array<string, mixed>, string, int): TransportResult|null  $responder
 */
function deliveryFakeTransport(?Closure $responder = null): DeliveryFakeTransport
{
    return new DeliveryFakeTransport($responder ?? fn (): TransportResult => TransportResult::delivered());
}

/**
 * An event with fields that must never reach a log line.
 *
 * @return array<string, mixed>
 */
function deliveryEvent(): array
{
    return [
        'n' => 'pageview',
        'u' => 'https://example.com/private-page?token=abc',
        'ip' => '203.0.113.9',
        'ua' => 'Mozilla/5.0 (SecretBrowser)',
        'vh' => 'visitor-hash',
    ];
}

/** Strings that must not appear in any log call produced for deliveryEvent(). */
function deliveryForbiddenInLogs(): array
{
    return ['203.0.113.9', 'SecretBrowser', 'private-page', 'visitor-hash', DELIVERY_SECRET];
}
