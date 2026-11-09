<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Events;

use Edufy\Kernel\Events\DomainEvent;

final class AuthorSuspended extends DomainEvent
{
    public static function name(): string
    {
        return 'marketplace.author.suspended';
    }
}
