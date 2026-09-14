<?php

declare(strict_types=1);

namespace Contingent\Domain\Events;

use Platform\Contracts\DomainEvent;

final class PromotionApplied extends DomainEvent
{
    public static function name(): string
    {
        return 'contingent.promotion.applied';
    }
}
