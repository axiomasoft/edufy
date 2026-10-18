<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Commerce\CreditGateSubject;
use ContentStudio\Application\Ports\Commerce\CreditReservations;
use ContentStudio\Application\Ports\Commerce\GateDecision;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: commerce capability is not available in the content service until pending:C4.1; every call throws before any SQL/IO. */
final class CommerceCreditReservations implements CreditReservations
{
    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision
    {
        throw new CapabilityUnavailable('content.commerce.credit_reservations.reserve', 'commerce', 'pending:content.commerce.credit_reservations.reserve');
    }
}
