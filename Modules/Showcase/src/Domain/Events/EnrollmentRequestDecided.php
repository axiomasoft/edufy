<?php

declare(strict_types=1);

namespace Showcase\Domain\Events;

use Platform\Contracts\DomainEvent;

final class EnrollmentRequestDecided extends DomainEvent
{
    public static function name(): string
    {
        return 'showcase.enrollment_request.decided';
    }
}
