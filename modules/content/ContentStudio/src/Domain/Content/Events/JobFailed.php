<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Events;

use Edufy\Kernel\Events\DomainEvent;

final class JobFailed extends DomainEvent
{
    public static function name(): string
    {
        return 'studio.job.failed';
    }
}
