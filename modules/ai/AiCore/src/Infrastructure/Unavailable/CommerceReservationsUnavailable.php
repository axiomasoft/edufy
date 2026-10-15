<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use Edufy\Runtime\CapabilityUnavailable;

/** C4.2 U1: commerce.reservations.* client lands in U2; until then every call throws before any IO. */
final class CommerceReservationsUnavailable implements CommerceReservations
{
    public function reserve(string $operationId, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): ReservationAnswer
    {
        throw new CapabilityUnavailable('ai.commerce.reservations.reserve', 'commerce', 'pending:C4.2');
    }

    public function capture(string $operationId, string $reservationId, int $amountMinor): ReservationAnswer
    {
        throw new CapabilityUnavailable('ai.commerce.reservations.capture', 'commerce', 'pending:C4.2');
    }

    public function release(string $operationId, string $reservationId): ReservationAnswer
    {
        throw new CapabilityUnavailable('ai.commerce.reservations.release', 'commerce', 'pending:C4.2');
    }

    public function status(string $reservationId): ReservationAnswer
    {
        throw new CapabilityUnavailable('ai.commerce.reservations.status', 'commerce', 'pending:C4.2');
    }
}
