<?php

declare(strict_types=1);

namespace Messenger\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class ChannelCreated extends DomainEvent
{
    public static function name(): string
    {
        return 'messenger.channel.created';
    }
}
