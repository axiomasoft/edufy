<?php

declare(strict_types=1);

namespace Contingent\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class EducationFormChanged extends DomainEvent
{
    public static function name(): string
    {
        return 'contingent.education_form.changed';
    }
}
