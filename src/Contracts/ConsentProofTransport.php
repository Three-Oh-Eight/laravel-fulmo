<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Contracts;

use ThreeOhEight\Fulmo\Transport\TransportResult;

/**
 * Delivers one proof-of-consent record to Fulmo. The default posts it, signed,
 * to Fulmo's consent webhook; an app can bind its own implementation to this
 * contract.
 *
 * Implementations must not throw on an unreachable or refusing Fulmo: they
 * return a TransportResult. The delivery id is the outbox row's id, the same
 * on every retry, so Fulmo overwrites instead of duplicating.
 */
interface ConsentProofTransport
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function sendProof(array $record, string $deliveryId): TransportResult;
}
