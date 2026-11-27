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
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Transport\TransportResult;

/**
 * Delivers one slimmed tracker event through the bound EventTransport.
 *
 * The delivery id is generated once at dispatch, so every retry carries the
 * same id and Fulmo stores the event at most once. 200 is delivered; a 5xx,
 * an unreachable Fulmo or an open circuit breaker is released for another try
 * with backoff, a 429 after at least two minutes (longer when Retry-After asks);
 * any other answer (400, 401, 403, 413, 422, a 3xx) is refused for good and
 * only logged: 401 and 403 as an error at most once a day, because they mean
 * the source configuration is wrong. Nothing here throws, so a Fulmo outage
 * costs page views, not an error report per beacon. With no URL, source or
 * secret configured, or a non-https URL outside local and testing, the event
 * is dropped.
 *
 * The attempt cap is checked here, not left to the queue: some queue workers
 * ignore $tries and backoff() but count every release() as an attempt, so
 * retryLater() drops the event itself once attempts() reaches $tries. Run
 * synchronously or after the response a release() is a no-op, so the event
 * gets one attempt.
 *
 * Log context carries the status and the delivery id only, never the event.
 * The job is encrypted with the app key, so an event, including a tier 0 event
 * carrying ip and ua when consent.cookieless_visitor_hash is on, never sits in
 * plaintext in the queue store or failed_jobs.
 */
final class ForwardEvent implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 4;

    public int $timeout = 30;

    /** The shortest wait after a 429, whatever Retry-After says. */
    public const int THROTTLED_MIN_SECONDS = 120;

    /** The longest wait after a 429, so a wild Retry-After cannot park the job. */
    public const int THROTTLED_MAX_SECONDS = 3600;

    public const string AUTH_REFUSED_KEY = 'fulmo-forwarder:event-auth-refused-logged';

    /**
     * @param  array<string, mixed>  $event
     */
    public function __construct(
        public readonly array $event,
        public readonly string $deliveryId,
    ) {
        $this->onConnection(config('fulmo-forwarder.dispatch.connection'));
        $this->onQueue(config('fulmo-forwarder.dispatch.queue'));
    }

    /**
     * Seconds to wait before each retry.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(EventTransport $transport): void
    {
        $result = $transport->send($this->event, $this->deliveryId);

        if ($result->isDelivered()) {
            return;
        }

        if ($result->isSkipped()) {
            if ($result->skipped === TransportResult::SKIPPED_CIRCUIT_OPEN) {
                $this->retryLater(null);
            }

            return;
        }

        if ($result->isUnreachable() || $result->isServerError()) {
            $this->retryLater($result->status);

            return;
        }

        if ($result->isThrottled()) {
            $this->retryLater($result->status, self::throttledDelay($result->retryAfter));

            return;
        }

        $context = ['status' => $result->status, 'webhook_id' => $this->deliveryId];

        // Every beacon after it fails the same way, so this is logged once a day, not per event.
        if ($result->isAuthRefused()) {
            if (Cache::add(self::AUTH_REFUSED_KEY, true, now()->addDay())) {
                Log::error('Fulmo refused a tracker event: check the consent source configuration.', $context);
            }

            return;
        }

        Log::warning('Fulmo refused a tracker event.', $context);
    }

    /**
     * Seconds to wait after a 429: at least THROTTLED_MIN_SECONDS, longer when
     * Retry-After (seconds or an HTTP date) asks for it, at most
     * THROTTLED_MAX_SECONDS.
     */
    public static function throttledDelay(string $retryAfter): int
    {
        $retryAfter = trim($retryAfter);
        $seconds = 0;

        if (preg_match('/^\d+$/', $retryAfter) === 1) {
            $seconds = (int) $retryAfter;
        } elseif ($retryAfter !== '' && ($at = strtotime($retryAfter)) !== false) {
            $seconds = $at - now()->getTimestamp();
        }

        return min(self::THROTTLED_MAX_SECONDS, max(self::THROTTLED_MIN_SECONDS, $seconds));
    }

    private function retryLater(?int $status, ?int $delay = null): void
    {
        $attempt = max(1, $this->attempts());

        if ($attempt >= $this->tries) {
            Log::warning('Fulmo tracker event dropped after retries.', ['status' => $status, 'webhook_id' => $this->deliveryId]);

            return;
        }

        $backoff = $this->backoff();

        $this->release($delay ?? $backoff[min($attempt - 1, count($backoff) - 1)]);
    }
}
