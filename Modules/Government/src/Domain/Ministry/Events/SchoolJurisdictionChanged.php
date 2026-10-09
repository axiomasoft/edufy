<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Events;

use Edufy\Kernel\Events\DomainEvent;

final class SchoolJurisdictionChanged extends DomainEvent
{
    public static function name(): string
    {
        return 'gov.school.jurisdiction_changed';
    }
}
