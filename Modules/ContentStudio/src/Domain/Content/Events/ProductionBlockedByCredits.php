<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Events;

use Platform\Contracts\DomainEvent;

final class ProductionBlockedByCredits extends DomainEvent
{
    public static function name(): string
    {
        return 'studio.production.blocked_by_credits';
    }
}
