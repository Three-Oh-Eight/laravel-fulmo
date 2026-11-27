<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Contracts;

use ThreeOhEight\Fulmo\Transport\TransportResult;

/**
 * Delivers one analytics event to Fulmo. The default posts it, signed, to
 * Fulmo's analytics webhook; an app can bind its own implementation (for
 * example an in-process one) to this contract.
 *
 * Implementations must not throw on an unreachable or refusing Fulmo: they
 * return a TransportResult. The delivery id is the same on every retry of
 * the same event, so Fulmo stores it at most once.
 */
interface EventTransport
{
    /**
     * @param  array<string, mixed>  $event
     */
    public function send(array $event, string $deliveryId): TransportResult;
}
