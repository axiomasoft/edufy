<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/**
 * Consumer port of commerce.reservations.* (owner: commerce). The operation id is the idempotency key: a retry
 * with the same id and body returns the same reservation.
 */
interface CommerceReservations extends CreditReservations
{
    public function reserve(string $operationId, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): ReservationAnswer;

    public function capture(string $operationId, string $reservationId, int $amountMinor): ReservationAnswer;

    public function release(string $operationId, string $reservationId): ReservationAnswer;

    public function renew(string $operationId, string $reservationId, int $leaseSeconds): ReservationAnswer;

    public function status(string $reservationId): ReservationAnswer;
}
