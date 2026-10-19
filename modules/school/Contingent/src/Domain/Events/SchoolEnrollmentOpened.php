<?php

declare(strict_types=1);

namespace Contingent\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class SchoolEnrollmentOpened extends DomainEvent
{
    public static function name(): string
    {
        return 'contingent.school_enrollment.opened';
    }
}
