<?php

declare(strict_types=1);

namespace Messenger\Domain\Events;

use Platform\Contracts\DomainEvent;

final class ChannelCreated extends DomainEvent
{
    public static function name(): string
    {
        return 'messenger.channel.created';
    }
}
