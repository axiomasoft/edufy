<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** A2.4 consumer port (commerce capability, pending:C4.2): reserve/release AI credit slots (replaces direct use of Billing Application/Gate/ReserveCredits/ReleaseReservation) */
interface CreditReservations
{
    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision;

    public function release(string $taskId): void;
}
