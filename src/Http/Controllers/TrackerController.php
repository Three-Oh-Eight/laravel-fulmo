<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Controllers;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ThreeOhEight\Fulmo\Events\EventBuilder;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;
use Throwable;

/**
 * `POST {prefix}/e`: the first-party beacon endpoint of Fulmo's track.js
 * (`data-base="/{prefix}"`). The beacon is validated and slimmed field by
 * field (EventBuilder) and handed to ForwardEvent, which delivers it through
 * the bound EventTransport. Nothing is proxied: no cookie ever leaves this
 * app. The visitor's address and user agent string are sent at tier 0 only,
 * in transit, for Fulmo to truncate, hash into a daily visitor id and
 * discard; never at tier 1 or up.
 *
 * dispatch.mode decides when: `queue` (the default) queues the job,
 * `after_response` runs it once the response is out, `sync` runs it here,
 * inside the request, without the queue: the event (with `ip` and `ua` when
 * consent.cookieless_visitor_hash is on) is never serialized. That is the mode for an in-process transport.
 *
 * The answer is silent: 204 for every beacon, kept, dropped, oversized or
 * failing to forward. 404 while the tracker is off (EnsureEnabled), 413
 * when Content-Length already declares more than routes.max_body_bytes
 * (RejectOversizedBody), 429 from the fulmo-tracker limiter.
 */
final class TrackerController
{
    public function __invoke(Request $request, EventBuilder $builder, Container $container): Response
    {
        $maxBytes = (int) config('fulmo-forwarder.routes.max_body_bytes', 16384);
        $body = $this->boundedBody($request, $maxBytes);

        if ($body === null || $body === '' || trim((string) config('fulmo-forwarder.site', '')) === '') {
            return response()->noContent();
        }

        try {
            $event = $builder->build($request);

            if ($event !== null) {
                $this->forward($container, $event, (string) Str::uuid());
            }
        } catch (Throwable $e) {
            // Class and code only: an in-process transport's message (a query
            // or search-client error) can carry the event, `ip` and `ua` included.
            Log::error('Fulmo tracker beacon could not be forwarded.', [
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);
        }

        return response()->noContent();
    }

    /**
     * The body, read from the stream up to $maxBytes + 1 bytes so a chunked
     * request without Content-Length is never read whole; null when larger
     * than $maxBytes or unreadable.
     */
    private function boundedBody(Request $request, int $maxBytes): ?string
    {
        $stream = $request->getContent(true);

        if (! is_resource($stream)) {
            return null;
        }

        $body = stream_get_contents($stream, $maxBytes + 1);

        return is_string($body) && strlen($body) <= $maxBytes ? $body : null;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function forward(Container $container, array $event, string $deliveryId): void
    {
        $mode = config('fulmo-forwarder.dispatch.mode', 'queue');

        if ($mode === 'sync') {
            // Called directly, not through dispatchSync: the sync queue would serialize the job.
            $container->call([new ForwardEvent($event, $deliveryId), 'handle']);

            return;
        }

        if ($mode === 'after_response') {
            ForwardEvent::dispatchAfterResponse($event, $deliveryId);

            return;
        }

        ForwardEvent::dispatch($event, $deliveryId);
    }
}
