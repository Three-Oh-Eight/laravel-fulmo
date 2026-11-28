<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use ThreeOhEight\Fulmo\Contracts\RecordingTransport;
use ThreeOhEight\Fulmo\Jobs\Concerns\RetriesTransportResult;
use ThreeOhEight\Fulmo\Recording\Recording;

/**
 * Delivers one recording envelope (heatmap, forms or replay) through the
 * bound RecordingTransport, with the same retry rules and the same stable
 * delivery id as ForwardEvent (RetriesTransportResult).
 *
 * The envelope is held as gzdeflate(json), so a replay chunk near the body
 * limit stays small in the queue store (SQS caps a message at 256 KiB). The
 * job is encrypted with the app key, so neither the page content nor the
 * envelope sits in plaintext in the queue store or failed_jobs. Log context
 * carries the status and the delivery id only.
 */
final class ForwardRecording implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use RetriesTransportResult;

    public int $tries = 4;

    public int $timeout = 30;

    public const string AUTH_REFUSED_KEY = 'fulmo-forwarder:recording-auth-refused-logged';

    /** The most envelope JSON envelope() inflates; more is an unreadable payload. */
    public const int MAX_INFLATED_BYTES = 4 * 1024 * 1024;

    /** gzdeflate() of the envelope's JSON. */
    public readonly string $payload;

    /**
     * @param  array<string, mixed>  $envelope
     */
    public function __construct(
        public readonly Recording $recording,
        array $envelope,
        public readonly string $deliveryId,
    ) {
        $this->payload = self::compress($envelope);

        $this->onConnection(config('fulmo-forwarder.dispatch.connection'));
        $this->onQueue(config('fulmo-forwarder.dispatch.queue'));
    }

    /**
     * The envelope as it was dispatched; empty when the payload cannot be read.
     *
     * @return array<string, mixed>
     */
    public function envelope(): array
    {
        $json = @gzinflate($this->payload, self::MAX_INFLATED_BYTES);
        $envelope = is_string($json) ? json_decode($json, true) : null;

        return is_array($envelope) ? $envelope : [];
    }

    public function handle(RecordingTransport $transport): void
    {
        $envelope = $this->envelope();

        if ($envelope === []) {
            Log::warning('Fulmo recording dropped: unreadable payload.', ['webhook_id' => $this->deliveryId]);

            return;
        }

        $this->handleTransportResult(
            $transport->sendRecording($this->recording, $envelope, $this->deliveryId),
            'recording',
            self::AUTH_REFUSED_KEY,
        );
    }

    /**
     * @param  array<string, mixed>  $envelope
     */
    private static function compress(array $envelope): string
    {
        $json = json_encode(
            $envelope,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );

        return (string) gzdeflate($json);
    }
}
