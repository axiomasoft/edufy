<?php

declare(strict_types=1);

namespace Moderation\Domain\Events;

use Platform\Contracts\DomainEvent;

final class ModerationProviderUnconfigured extends DomainEvent
{
    public static function name(): string
    {
        return 'moderation.provider.unconfigured';
    }
}
