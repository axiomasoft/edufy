<?php

declare(strict_types=1);

namespace Social\Domain\Events;

use Platform\Contracts\DomainEvent;

final class PostPromoted extends DomainEvent
{
    public static function name(): string
    {
        return 'social.post.promoted';
    }
}
