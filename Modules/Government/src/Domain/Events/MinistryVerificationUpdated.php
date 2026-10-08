<?php

declare(strict_types=1);

namespace Government\Domain\Events;

use Platform\Contracts\DomainEvent;

final class MinistryVerificationUpdated extends DomainEvent
{
    public static function name(): string
    {
        return 'gov.staff_verification.updated';
    }
}
