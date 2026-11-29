<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class SchoolCreationAudited extends DomainEvent
{
    public static function name(): string
    {
        return 'schoolorg.school.creation_audited';
    }
}
