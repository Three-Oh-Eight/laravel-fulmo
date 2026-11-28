<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ThreeOhEight\Fulmo\Consent\ConsentRecordBuilder;
use ThreeOhEight\Fulmo\Jobs\ForwardConsentProof;
use ThreeOhEight\Fulmo\Models\ConsentOutbox;
use Throwable;

/**
 * `POST {consent_prefix}/consent-log?s={site}`: one visitor choice from the
 * Fulmo banner, kept as proof of consent.
 *
 * The banner posts with `credentials: omit` and `keepalive`, so there is no
 * session and no CSRF token: the route runs without routes.without_middleware
 * and is throttled per address and globally (the fulmo-consent-log limiter).
 * The body is untrusted input; ConsentRecordBuilder validates it exactly as
 * Fulmo's edge does.
 *
 * consent.proof decides the delivery. `outbox` (the default) stores the
 * record in the consent_outbox table under a fresh delivery id and the
 * fulmo:forward-consent command delivers it, so a Fulmo outage loses nothing;
 * above consent.outbox_cap undelivered rows nothing more is written.
 * `after_response` sends it once through the bound ConsentProofTransport after
 * the response is out.
 *
 * Answers: 202 accepted; 204 silently refused (wrong site, oversized or
 * invalid body, never retried); 413 when Content-Length already declares more
 * than ConsentRecordBuilder::MAX_BODY_BYTES (RejectOversizedBody); 503 not
 * stored (the banner retries).
 *
 * Accepted risk: anyone can post a proof for a tracker id they can see. That
 * only weakens the proof trail; a forged row cannot grant consent, because
 * the browser decides from its own fulmo_consent cookie, never this table.
 */
final class ConsentLogController
{
    public function __invoke(Request $request, ConsentRecordBuilder $builder): Response
    {
        try {
            $record = $builder->build($request);
        } catch (Throwable $e) {
            // Class and code only: never the payload, ip or ua.
            Log::warning('Fulmo consent record could not be built.', [
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);

            return $this->answer(204);
        }

        if ($record === null) {
            return $this->answer(204);
        }

        try {
            if (config('fulmo-forwarder.consent.proof', 'outbox') === 'after_response') {
                ForwardConsentProof::dispatchAfterResponse($record, (string) Str::uuid());
            } else {
                // A flood ceiling: while Fulmo is unreachable the outbox only grows.
                if (ConsentOutbox::full()) {
                    return $this->answer(503);
                }

                ConsentOutbox::enqueue($record);
            }
        } catch (Throwable $e) {
            // Class and code only: a QueryException carries its bindings,
            // which are the full consent record.
            Log::error('Fulmo consent proof could not be stored.', [
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);

            return $this->answer(503);
        }

        return $this->answer(202);
    }

    private function answer(int $status): Response
    {
        return response('', $status)->header('Cache-Control', 'no-store');
    }
}
