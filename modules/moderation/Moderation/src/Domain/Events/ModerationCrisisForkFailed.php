<?php

declare(strict_types=1);

namespace Moderation\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class ModerationCrisisForkFailed extends DomainEvent
{
    public static function name(): string
    {
        return 'moderation.crisis.fork_failed';
    }
}
