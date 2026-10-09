<?php

declare(strict_types=1);

namespace Contingent\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class TransferCompleted extends DomainEvent
{
    public static function name(): string
    {
        return 'contingent.transfer.completed';
    }
}
