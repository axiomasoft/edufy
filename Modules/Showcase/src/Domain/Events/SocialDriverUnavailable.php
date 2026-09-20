<?php

declare(strict_types=1);

namespace Showcase\Domain\Events;

use Platform\Contracts\DomainEvent;

final class SocialDriverUnavailable extends DomainEvent
{
    public static function name(): string
    {
        return 'showcase.social.driver_unavailable';
    }
}
