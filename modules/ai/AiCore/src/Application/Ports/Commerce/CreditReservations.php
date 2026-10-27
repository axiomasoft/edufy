<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Reservation custody is retained until Commerce confirms a terminal state. */
interface CreditReservations extends CreditGate, CreditLedger
{
    public function release(string $operationId, string $reservationId): ReservationAnswer;

    public function renew(string $operationId, string $reservationId, int $leaseSeconds): ReservationAnswer;

    public function status(string $reservationId): ReservationAnswer;
}
