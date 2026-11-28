<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Contracts;

use ThreeOhEight\Fulmo\Recording\Recording;
use ThreeOhEight\Fulmo\Transport\TransportResult;

/**
 * Delivers one recording envelope (heatmap, forms or replay) to Fulmo. The
 * default posts it, signed, to the feature's webhook; an app can bind its own
 * implementation to this contract. It is separate from EventTransport, so an
 * app that implements only EventTransport keeps working.
 *
 * Implementations must not throw on an unreachable or refusing Fulmo: they
 * return a TransportResult. The delivery id is the same on every retry of
 * the same envelope, so Fulmo stores it at most once.
 */
interface RecordingTransport
{
    /**
     * @param  array<string, mixed>  $envelope
     */
    public function sendRecording(Recording $recording, array $envelope, string $deliveryId): TransportResult;
}
