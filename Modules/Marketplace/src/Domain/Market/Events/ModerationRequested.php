<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Events;

use Platform\Contracts\DomainEvent;

final class ModerationRequested extends DomainEvent
{
    public static function name(): string
    {
        return 'marketplace.moderation.requested';
    }
}
