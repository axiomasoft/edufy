<?php

declare(strict_types=1);

namespace Contingent\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class PromotionApplied extends DomainEvent
{
    public static function name(): string
    {
        return 'contingent.promotion.applied';
    }
}
