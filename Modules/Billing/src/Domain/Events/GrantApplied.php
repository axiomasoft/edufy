<?php

declare(strict_types=1);

namespace Billing\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class GrantApplied extends DomainEvent
{
    public static function name(): string
    {
        return 'billing.grant.applied';
    }
}
