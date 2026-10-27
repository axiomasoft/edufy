<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Commerce\CreditGateSubject;
use ContentStudio\Application\Ports\Commerce\CreditReservationRelease;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class CommerceCreditReservationRelease implements CreditReservationRelease
{
    public function release(CreditGateSubject $subject, string $reservationId): void
    {
        throw new CapabilityUnavailable('commerce.reservations.release', 'commerce', 'billing_opt_in_required');
    }
}
