<?php

declare(strict_types=1);

namespace Notifications\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

/** Local E1 schema registration; the producer's PHP event class is never loaded. */
final class ModerationManualCrisisRequested extends DomainEvent
{
    public static function name(): string
    {
        return 'moderation.crisis.manual_required';
    }
}
