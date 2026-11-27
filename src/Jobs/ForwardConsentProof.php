<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;

/**
 * Delivers one proof-of-consent record through the bound ConsentProofTransport,
 * for apps that use consent.proof = after_response instead of the outbox.
 *
 * One delivery attempt: 200 is delivered; everything else is logged and
 * dropped (401 and 403 as an error at most once a day, because they mean the
 * source configuration is wrong; the rest as warnings). Nothing here throws.
 * With no URL, source or secret configured, a non-https URL outside local and
 * testing, or the circuit breaker open, the record is dropped. Apps that must
 * not lose a proof use the outbox.
 *
 * Log context carries the status and the delivery id only, never the record.
 * The job is encrypted with the app key, so the record never sits in
 * plaintext in the queue store or failed_jobs.
 */
final class ForwardConsentProof implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public const string AUTH_REFUSED_KEY = 'fulmo-forwarder:proof-auth-refused-logged';

    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(
        public readonly array $record,
        public readonly string $deliveryId,
    ) {
        $this->onConnection(config('fulmo-forwarder.dispatch.connection'));
        $this->onQueue(config('fulmo-forwarder.dispatch.queue'));
    }

    public function handle(ConsentProofTransport $transport): void
    {
        $result = $transport->sendProof($this->record, $this->deliveryId);

        if ($result->isDelivered() || $result->isSkipped()) {
            return;
        }

        if ($result->isUnreachable()) {
            Log::warning('Fulmo was unreachable for a consent proof.', ['webhook_id' => $this->deliveryId]);

            return;
        }

        $context = ['status' => $result->status, 'webhook_id' => $this->deliveryId];

        if ($result->isAuthRefused()) {
            if (Cache::add(self::AUTH_REFUSED_KEY, true, now()->addDay())) {
                Log::error('Fulmo refused a consent proof: check the consent source configuration.', $context);
            }

            return;
        }

        Log::warning('Fulmo refused a consent proof.', $context);
    }
}
