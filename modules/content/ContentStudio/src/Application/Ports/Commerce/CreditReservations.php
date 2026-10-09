<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Commerce;

/** A2.5 consumer port (commerce capability, pending:C4.1): reserve AI credits for content production (replaces direct use of Billing Application/Gate/ReserveCredits) */
interface CreditReservations
{
    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision;
}
