<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use ThreeOhEight\Fulmo\App\AppBatchReader;
use ThreeOhEight\Fulmo\App\AppBatchRejected;
use ThreeOhEight\Fulmo\App\AppEventBuilder;
use ThreeOhEight\Fulmo\Consent\ConsentGeo;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;
use Throwable;

/**
 * `POST {prefix}/app`: a batch of native app events (docs/app-ingest.md,
 * the contract for this endpoint and the Swift and Kotlin SDKs). The route
 * runs outside the web group, behind EnsureEnabled (404 unless the tracker
 * and fulmo-forwarder.app are on) and the host app's own guard and limiter
 * (fulmo-forwarder.app.middleware).
 *
 * The envelope is read by AppBatchReader, every event checked and built by
 * AppEventBuilder, and each accepted event handed to ForwardEvent::deliver()
 * under dispatch.mode, exactly as the web beacon is. The delivery id of event `i`
 * is sha256(principal|batch id|i) cut to 32 hex, so a retried batch
 * overwrites its own documents in Fulmo; the principal (the authenticated
 * user's identifier) enters only that hash and is never forwarded or logged.
 *
 * 202 with the counts whenever the batch is valid; the error codes of
 * section 7.2 otherwise. Log lines carry only the batch id, counts and
 * exception class: never ip, ua, sid, tid, the token or the principal.
 */
final class AppEventController
{
    /** At most this many per-event rejections are listed in the response. */
    public const int MAX_LISTED_REJECTIONS = 50;

    public function __invoke(Request $request, AppBatchReader $reader, AppEventBuilder $builder): JsonResponse
    {
        try {
            [$batchId, $batch] = $reader->read($request);
            $app = $builder->app($batch['app'] ?? null);
        } catch (AppBatchRejected $rejected) {
            return $rejected->toResponse();
        }

        $receivedAt = Carbon::now()->utc();
        $geo = ConsentGeo::fromRequest($request);
        [$tier, $flags] = $builder->consent($geo, $builder->consentCookie($batch['consent'] ?? null));
        $offset = $builder->offset($batch['sent_at'], $receivedAt);
        $principal = $this->principal($request);

        $forward = [];
        $discarded = 0;
        $rejected = [];

        foreach ($batch['events'] as $i => $event) {
            [$outcome, $value] = $builder->build($event, $app, $tier, $flags, $geo, $offset, $receivedAt, $request);

            if ($outcome === AppEventBuilder::FORWARD && is_array($value)) {
                $forward[] = [$value, $this->deliveryId($principal, $batchId, $i)];
            } elseif ($outcome === AppEventBuilder::DISCARD) {
                $discarded++;
            } else {
                $rejected[] = ['i' => $i, 'reason' => (string) $value];
            }
        }

        try {
            foreach ($forward as [$event, $deliveryId]) {
                ForwardEvent::deliver($event, $deliveryId);
            }
        } catch (Throwable $e) {
            // Class and code only: a transport's or queue's message can carry the event.
            Log::error('Fulmo app batch could not be forwarded.', [
                'batch' => $batchId,
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);

            return response()
                ->json(['error' => 'unavailable', 'message' => 'The batch could not be forwarded; retry later.'], 503)
                ->header('Cache-Control', 'no-store');
        }

        return response()->json([
            'accepted' => count($forward),
            'discarded' => $discarded,
            'rejected' => array_slice($rejected, 0, self::MAX_LISTED_REJECTIONS),
            'rejected_count' => count($rejected),
        ], 202)->header('Cache-Control', 'no-store');
    }

    /** The authenticated user's identifier as a string, '' without one. Hashed only, never forwarded. */
    private function principal(Request $request): string
    {
        $identifier = $request->user()?->getAuthIdentifier();

        return is_scalar($identifier) ? (string) $identifier : '';
    }

    /** lowercase hex(sha256(principal|batch id|i)) cut to 32 characters (section 3.2). */
    private function deliveryId(string $principal, string $batchId, int $index): string
    {
        return substr(hash('sha256', $principal.'|'.$batchId.'|'.$index), 0, 32);
    }
}
