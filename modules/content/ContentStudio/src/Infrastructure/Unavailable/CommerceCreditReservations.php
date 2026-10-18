<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Commerce\CreditGateSubject;
use ContentStudio\Application\Ports\Commerce\CreditReservations;
use ContentStudio\Application\Ports\Commerce\GateDecision;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class CommerceCreditReservations implements CreditReservations
{
    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision
    {
        throw new CapabilityUnavailable('content.commerce.credit_reservations.reserve', 'commerce', 'pending:content.commerce.credit_reservations.reserve');
    }
}
