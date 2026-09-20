<?php

declare(strict_types=1);

namespace Billing\Domain\Events;

use Platform\Contracts\DomainEvent;

final class CreditEntryAppended extends DomainEvent
{
    public static function name(): string
    {
        return 'billing.entry.appended';
    }
}
