<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;
use ThreeOhEight\Fulmo\Models\ConsentOutbox;
use ThreeOhEight\Fulmo\Transport\TransportResult;
use Throwable;

/**
 * Deliver pending proof-of-consent records from the consent_outbox table to
 * Fulmo through the bound ConsentProofTransport, one delivery per row, with
 * the row's UUID as the delivery id, identical on every retry.
 *
 * Outcomes: 200 is delivered (also `processed: 0`, a malformed event Fulmo
 * dropped, which a retry cannot fix); 400 (a malformed id), 413 (more than
 * one event) and 422 (an invalid body) are refused for good and logged as
 * errors; everything else (401, 403, 429, 5xx, a timeout, any other status) is
 * retried with exponential backoff on `next_attempt_at`, one minute doubling
 * up to six hours, without a cap on attempts (the pending retention prunes a
 * row Fulmo never took). A connection failure, a 429 or a 5xx ends the run
 * early, so an unreachable Fulmo costs one timeout a minute and not one per
 * row. A 401 or 403 (the source or secret is wrong) is logged as an error at
 * most once a day.
 *
 * When the transport sends nothing (no URL, source or secret configured, a
 * non-https URL, or the circuit breaker open) the run stops and the rows wait
 * untouched. One run takes consent.batch rows at a time until nothing is due,
 * a halt, or consent.run_seconds have passed; schedule it every minute with
 * withoutOverlapping, never as a long-running queue job.
 *
 * Log context carries the status and the delivery id only, never the payload.
 */
final class ForwardConsentProofs extends Command
{
    /** Longest wait between two attempts of one row, in minutes. */
    public const int MAX_BACKOFF_MINUTES = 360;

    /**
     * Answers a retry can never fix: 400 a malformed id, 413 more than one
     * event per delivery, 422 an invalid body.
     */
    public const array REJECTED_STATUSES = [400, 413, 422];

    public const string AUTH_REFUSED_KEY = 'fulmo-forwarder:consent-forward-auth-refused-logged';

    public const string INSECURE_KEY = 'fulmo-forwarder:consent-forward-insecure-url-logged';

    protected $signature = 'fulmo:forward-consent';

    protected $description = 'Forward pending proof-of-consent records to Fulmo.';

    public function handle(ConsentProofTransport $transport): int
    {
        $batch = max(1, (int) config('fulmo-forwarder.consent.batch', 50));
        $deadline = hrtime(true) + max(0, (int) config('fulmo-forwarder.consent.run_seconds', 45)) * 1_000_000_000;

        $forwarded = 0;
        $retrying = 0;
        $rejected = 0;

        // Batch after batch until nothing is due, Fulmo halts the run or the time budget is spent. Every
        // row leaves the due set once sent (forwarded, rejected or backed off), so the loop always ends.
        do {
            $rows = ConsentOutbox::query()->due()->orderBy('id')->limit($batch)->get();
            $halted = false;

            foreach ($rows as $row) {
                $outcome = $this->send($transport, $row);

                if ($outcome instanceof TransportResult) {
                    return $this->skipped($outcome);
                }

                match ($outcome) {
                    'forwarded' => $forwarded++,
                    'rejected' => $rejected++,
                    default => $retrying++,
                };

                if ($outcome === 'halt') {
                    $halted = true;

                    break;
                }
            }
        } while (! $halted && $rows->count() === $batch && hrtime(true) < $deadline);

        $this->line(sprintf('Forwarded %d, retrying %d, rejected %d consent record(s).', $forwarded, $retrying, $rejected));

        return self::SUCCESS;
    }

    /** One minute after the first failure, doubling, at most six hours. */
    public static function backoffMinutes(int $attempts): int
    {
        return (int) min(self::MAX_BACKOFF_MINUTES, 2 ** min(max(0, $attempts - 1), 10));
    }

    /**
     * @return 'forwarded'|'rejected'|'retry'|'halt'|TransportResult a TransportResult when nothing was sent
     */
    private function send(ConsentProofTransport $transport, ConsentOutbox $row): string|TransportResult
    {
        try {
            $result = $transport->sendProof($row->payload, $row->webhook_id);
        } catch (Throwable $e) {
            report($e);
            $this->retry($row, null, $e->getMessage());

            return 'retry';
        }

        if ($result->isSkipped()) {
            return $result;
        }

        if ($result->isUnreachable()) {
            $this->retry($row, null, $result->error);

            return 'halt';
        }

        if ($result->isDelivered()) {
            $row->forceFill([
                'attempts' => $row->attempts + 1,
                'last_status' => $result->status,
                'last_error' => null,
                'next_attempt_at' => null,
                'forwarded_at' => now(),
            ])->save();

            return 'forwarded';
        }

        if (in_array($result->status, self::REJECTED_STATUSES, true)) {
            Log::error('Fulmo refused a consent proof for good.', ['status' => $result->status, 'webhook_id' => $row->webhook_id]);

            $row->forceFill([
                'attempts' => $row->attempts + 1,
                'last_status' => $result->status,
                'last_error' => Str::limit($result->error, 250, ''),
                'next_attempt_at' => null,
                'rejected_at' => now(),
            ])->save();

            return 'rejected';
        }

        // A bad signature or an unknown source: this app is misconfigured. Logged once a day, not per row.
        if ($result->isAuthRefused() && Cache::add(self::AUTH_REFUSED_KEY, true, now()->addDay())) {
            Log::error('Fulmo refused a consent proof: check the consent source configuration.', ['status' => $result->status]);
        }

        $this->retry($row, $result->status, $result->error);

        return $result->isThrottled() || $result->isServerError() ? 'halt' : 'retry';
    }

    /** Nothing was sent: the rows wait untouched. */
    private function skipped(TransportResult $result): int
    {
        match ($result->skipped) {
            TransportResult::SKIPPED_INSECURE => $this->insecure(),
            TransportResult::SKIPPED_CIRCUIT_OPEN => $this->line('Fulmo was unreachable moments ago; pending records wait.'),
            default => $this->line('Fulmo consent forwarding is not configured; pending records wait.'),
        };

        return self::SUCCESS;
    }

    private function insecure(): void
    {
        if (Cache::add(self::INSECURE_KEY, true, now()->addDay())) {
            Log::warning('fulmo:forward-consent refuses a non-https Fulmo URL; nothing is sent.');
        }

        $this->error('The Fulmo URL must be https; nothing sent.');
    }

    private function retry(ConsentOutbox $row, ?int $status, string $error): void
    {
        $attempts = $row->attempts + 1;

        $row->forceFill([
            'attempts' => $attempts,
            'last_status' => $status,
            'last_error' => Str::limit($error, 250, ''),
            'next_attempt_at' => now()->addMinutes(self::backoffMinutes($attempts)),
        ])->save();
    }
}
