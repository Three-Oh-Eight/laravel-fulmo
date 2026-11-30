<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Jobs\Concerns\RetriesTransportResult;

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
 * is dropped. The rules live in RetriesTransportResult.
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
    use RetriesTransportResult;

    public int $tries = 4;

    public int $timeout = 30;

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
     * Hands the event over under fulmo-forwarder.dispatch.mode: queued (the
     * default), after the response, or in sync mode handled here, inside the
     * request, without the queue, so the event is never serialized. Shared
     * by the web beacon (TrackerController) and the app ingest
     * (AppEventController).
     *
     * @param  array<string, mixed>  $event
     */
    public static function deliver(array $event, string $deliveryId): void
    {
        $mode = config('fulmo-forwarder.dispatch.mode', 'queue');

        if ($mode === 'sync') {
            // Called directly, not through dispatchSync: the sync queue would serialize the job.
            app()->call([new self($event, $deliveryId), 'handle']);

            return;
        }

        if ($mode === 'after_response') {
            self::dispatchAfterResponse($event, $deliveryId);

            return;
        }

        self::dispatch($event, $deliveryId);
    }

    public function handle(EventTransport $transport): void
    {
        $this->handleTransportResult(
            $transport->send($this->event, $this->deliveryId),
            'tracker event',
            self::AUTH_REFUSED_KEY,
        );
    }
}
