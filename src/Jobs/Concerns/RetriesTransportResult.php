<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Jobs\Concerns;

use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use ThreeOhEight\Fulmo\Transport\TransportResult;

/**
 * The retry rules shared by the delivery jobs. 200 is delivered; a 5xx, an
 * unreachable Fulmo or an open circuit breaker is released for another try
 * with backoff, a 429 after at least two minutes (longer when Retry-After
 * asks); any other answer is refused for good and only logged: 401 and 403 as
 * an error at most once a day. The attempt cap is checked here, not left to
 * the queue (see ForwardEvent).
 *
 * The using class has $tries, a public string $deliveryId and the queue
 * interactions. The trait adds no properties, so a job's serialised shape is
 * unchanged by using it. Log context is the status and the delivery id only.
 */
trait RetriesTransportResult
{
    /** The shortest wait after a 429, whatever Retry-After says. */
    public const int THROTTLED_MIN_SECONDS = 120;

    /** The longest wait after a 429, so a wild Retry-After cannot park the job. */
    public const int THROTTLED_MAX_SECONDS = 3600;

    /**
     * Seconds to wait before each retry.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600];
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

    /**
     * Act on a transport result: return, release, or log and give up.
     *
     * @param  string  $subject  what was delivered, for the log message ("tracker event")
     * @param  string  $authRefusedKey  the cache key that limits the 401/403 error to one a day
     */
    protected function handleTransportResult(TransportResult $result, string $subject, string $authRefusedKey): void
    {
        if ($result->isDelivered()) {
            return;
        }

        if ($result->isSkipped()) {
            if ($result->skipped === TransportResult::SKIPPED_CIRCUIT_OPEN) {
                $this->retryLater(null, $subject);
            }

            return;
        }

        if ($result->isUnreachable() || $result->isServerError()) {
            $this->retryLater($result->status, $subject);

            return;
        }

        if ($result->isThrottled()) {
            $this->retryLater($result->status, $subject, self::throttledDelay($result->retryAfter));

            return;
        }

        $context = ['status' => $result->status, 'webhook_id' => $this->deliveryId];

        // Every delivery after it fails the same way, so this is logged once a day, not per item.
        if ($result->isAuthRefused()) {
            if (Cache::add($authRefusedKey, true, now()->addDay())) {
                Log::error("Fulmo refused a {$subject}: check the consent source configuration.", $context);
            }

            return;
        }

        Log::warning("Fulmo refused a {$subject}.", $context);
    }

    private function retryLater(?int $status, string $subject, ?int $delay = null): void
    {
        $attempt = max(1, $this->attempts());

        if ($attempt >= $this->tries) {
            Log::warning("Fulmo {$subject} dropped after retries.", ['status' => $status, 'webhook_id' => $this->deliveryId]);

            return;
        }

        // A sync job has nowhere to be released to; say so, at most once a minute.
        // dispatch.mode sync calls handle() directly, so there is no job at all.
        if ($this->job === null || $this->job instanceof SyncJob) {
            if (Cache::add('fulmo-forwarder:sync-retry-logged', true, 60)) {
                Log::warning("Fulmo {$subject} not delivered on the sync connection, not retried.", ['status' => $status, 'webhook_id' => $this->deliveryId]);
            }

            return;
        }

        $backoff = $this->backoff();

        $this->release($delay ?? $backoff[min($attempt - 1, count($backoff) - 1)]);
    }
}
