<?php

declare(strict_types=1);

namespace Journal\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class DisputeResolved extends DomainEvent
{
    public static function name(): string
    {
        return 'journal.dispute.resolved';
    }
}
