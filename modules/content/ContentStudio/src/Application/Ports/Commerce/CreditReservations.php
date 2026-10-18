<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Commerce;

/** Commerce consumer port: reserve AI credits for content production through the owning protocol instead of directly using Billing Application/Gate/ReserveCredits. */
interface CreditReservations
{
    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision;
}
