<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Commerce;

/** Release only a confirmed affordability hold; AI owns the actual generation charges. */
interface CreditReservationRelease
{
    public function release(CreditGateSubject $subject, string $reservationId): void;
}
