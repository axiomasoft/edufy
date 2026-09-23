<?php

declare(strict_types=1);

namespace Messenger\Domain\Events;

use Platform\Contracts\DomainEvent;

final class GateDenied extends DomainEvent
{
    public static function name(): string
    {
        return 'messenger.gate.denied';
    }
}
