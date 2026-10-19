<?php

declare(strict_types=1);

namespace Showcase\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class SocialDriverUnavailable extends DomainEvent
{
    public static function name(): string
    {
        return 'showcase.social.driver_unavailable';
    }
}
