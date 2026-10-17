<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use Edufy\Runtime\CapabilityUnavailable;

/** Missing configured Commerce transport refuses before IO; paid admission retains its durable unknown intent. */
final class CommerceReservationsUnavailable implements CommerceReservations
{
    public function reserve(string $operationId, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): ReservationAnswer
    {
        throw new CapabilityUnavailable('ai.commerce.reservations.reserve', 'commerce', 'wire_not_configured');
    }

    public function capture(string $operationId, string $reservationId, int $amountMinor): ReservationAnswer
    {
        throw new CapabilityUnavailable('ai.commerce.reservations.capture', 'commerce', 'wire_not_configured');
    }

    public function release(string $operationId, string $reservationId): ReservationAnswer
    {
        throw new CapabilityUnavailable('ai.commerce.reservations.release', 'commerce', 'wire_not_configured');
    }

    public function status(string $reservationId): ReservationAnswer
    {
        throw new CapabilityUnavailable('ai.commerce.reservations.status', 'commerce', 'wire_not_configured');
    }

    public function renew(string $operationId, string $reservationId, int $leaseSeconds): ReservationAnswer
    {
        throw new CapabilityUnavailable('ai.commerce.reservations.renew', 'commerce', 'wire_not_configured');
    }
}
