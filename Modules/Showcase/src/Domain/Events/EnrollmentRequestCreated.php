<?php

declare(strict_types=1);

namespace Showcase\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class EnrollmentRequestCreated extends DomainEvent
{
    public static function name(): string
    {
        return 'showcase.enrollment_request.created';
    }
}
