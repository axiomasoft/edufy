<?php

declare(strict_types=1);

namespace Billing\Application\Reservations;

use RuntimeException;

/** C4.1: a reservation request the owner refuses (no partial effect). */
final class ReservationRejected extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $notFound = false, public readonly bool $idempotency = false)
    {
        parent::__construct($reason);
    }
}
