<?php

declare(strict_types=1);

namespace Billing\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class CreditEntryAppended extends DomainEvent
{
    public static function name(): string
    {
        return 'billing.entry.appended';
    }
}
