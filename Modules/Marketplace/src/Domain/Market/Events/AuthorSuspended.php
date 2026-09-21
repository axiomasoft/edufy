<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Events;

use Platform\Contracts\DomainEvent;

final class AuthorSuspended extends DomainEvent
{
    public static function name(): string
    {
        return 'marketplace.author.suspended';
    }
}
