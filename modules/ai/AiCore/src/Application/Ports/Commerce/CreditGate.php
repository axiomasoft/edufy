<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Admission is the owner's durable hold, with an immutable caller-supplied operation id. */
interface CreditGate
{
    public function reserve(string $operationId, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): ReservationAnswer;
}
