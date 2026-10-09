<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Events;

use Edufy\Kernel\Events\DomainEvent;

final class ProductionBlockedByCredits extends DomainEvent
{
    public static function name(): string
    {
        return 'studio.production.blocked_by_credits';
    }
}
