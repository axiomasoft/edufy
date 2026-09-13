<?php

declare(strict_types=1);

namespace Journal\Domain\Events;

use Platform\Contracts\DomainEvent;

final class DisputeOpened extends DomainEvent
{
    public static function name(): string
    {
        return 'journal.dispute.opened';
    }
}
