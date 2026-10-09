<?php

declare(strict_types=1);

namespace Government\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class MinistryStaffChanged extends DomainEvent
{
    public static function name(): string
    {
        return 'gov.staff.changed';
    }
}
