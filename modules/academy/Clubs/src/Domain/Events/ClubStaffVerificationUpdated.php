<?php

declare(strict_types=1);

namespace Clubs\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class ClubStaffVerificationUpdated extends DomainEvent
{
    public static function name(): string
    {
        return 'clubs.staff_verification.updated';
    }
}
