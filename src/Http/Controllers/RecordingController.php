<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Controllers;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ThreeOhEight\Fulmo\Consent\ConsentCookie;
use ThreeOhEight\Fulmo\Consent\ConsentFlags;
use ThreeOhEight\Fulmo\Consent\ConsentGeo;
use ThreeOhEight\Fulmo\Events\RecordingEnvelopeBuilder;
use ThreeOhEight\Fulmo\Fulmo;
use ThreeOhEight\Fulmo\Jobs\ForwardRecording;
use ThreeOhEight\Fulmo\Recording\Recording;
use ThreeOhEight\Fulmo\Transport\HttpTransport;
use Throwable;

/**
 * `POST {prefix}/hm`, `{prefix}/fa` and `{prefix}/sr`: the beacons of Fulmo's
 * heatmap.js, forms.js and replay.js. The route's `recording` default names
 * the feature. A beacon is forwarded (ForwardRecording, through the bound
 * RecordingTransport) only when ConsentFlags::recordingsGranted() passes for
 * this request; otherwise nothing is built or queued. The envelope is
 * RecordingEnvelopeBuilder's whitelist plus the server fields.
 *
 * dispatch.mode applies as for the page-view beacon (TrackerController).
 *
 * The answer is silent: 204 for every beacon, kept, refused for consent,
 * malformed, flagged `is_bot` or failing to forward. 404 while the feature is off
 * (EnsureEnabled), 413 when Content-Length already declares more than its
 * max_body_bytes (GuardFulmoBodySize, RejectOversizedBody) or, after the
 * consent check, when the envelope would exceed Fulmo's body cap for the
 * feature, 429 from its own limiter.
 */
final class RecordingController
{
    /** Limits the over-cap warning to one a minute. */
    public const string OVERSIZED_LOGGED_KEY = 'fulmo-forwarder:recording-oversized-logged';

    public function __invoke(Request $request, RecordingEnvelopeBuilder $builder, Container $container, Fulmo $fulmo): Response
    {
        $name = $request->route('recording');
        $recording = is_string($name) ? Recording::tryFrom($name) : null;

        if ($recording === null || $fulmo->site() === '') {
            return response()->noContent();
        }

        $cookie = $request->cookies->get(ConsentCookie::NAME);
        $granted = ConsentFlags::recordingsGranted(
            ConsentGeo::fromRequest($request),
            $request->headers->get('Sec-GPC') === '1',
            is_string($cookie) ? $cookie : null,
        );

        if (! $granted) {
            return response()->noContent();
        }

        $body = $this->boundedBody($request, $fulmo->recordingMaxBodyBytes($recording));

        if ($body === null || $body === '') {
            return response()->noContent();
        }

        try {
            $envelope = $builder->build($recording, $request, $body);

            if ($envelope === null) {
                return response()->noContent();
            }

            // Only reached once consent passed above, so a 413 says nothing
            // about the visitor's consent state: replay.js stops on it.
            if (! $this->fitsFulmo($recording, $envelope)) {
                return response()->noContent(413);
            }

            $this->forward($container, $recording, $envelope, (string) Str::uuid());
        } catch (Throwable $e) {
            // Class and code only: a message can carry the page content.
            Log::error('Fulmo recording beacon could not be forwarded.', [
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
     * Whether the wire body Fulmo will receive stays within its cap for this
     * feature; a larger one would be answered 413 there and lost for good.
     *
     * @param  array<string, mixed>  $envelope
     */
    private function fitsFulmo(Recording $recording, array $envelope): bool
    {
        if (strlen(HttpTransport::recordingBody($envelope)) <= $recording->fulmoMaxBodyBytes()) {
            return true;
        }

        // Class and code only: never the payload. At most once a minute: any
        // visitor who sets their own consent cookie can reach this.
        if (Cache::add(self::OVERSIZED_LOGGED_KEY, true, 60)) {
            Log::warning('Fulmo recording beacon dropped: over Fulmo body cap.', [
                'exception' => self::class,
                'code' => 413,
            ]);
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $envelope
     */
    private function forward(Container $container, Recording $recording, array $envelope, string $deliveryId): void
    {
        $mode = config('fulmo-forwarder.dispatch.mode', 'queue');

        if ($mode === 'sync') {
            // Called directly, not through dispatchSync: the sync queue would serialize the job.
            $container->call([new ForwardRecording($recording, $envelope, $deliveryId), 'handle']);

            return;
        }

        if ($mode === 'after_response') {
            ForwardRecording::dispatchAfterResponse($recording, $envelope, $deliveryId);

            return;
        }

        ForwardRecording::dispatch($recording, $envelope, $deliveryId);
    }
}
