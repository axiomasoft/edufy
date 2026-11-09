<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Paid AI work posts only by capturing an existing hold; Commerce owns the atomic debit and receipt. */
interface CreditLedger
{
    public function capture(string $operationId, string $reservationId, int $amountMinor): ReservationAnswer;
}
