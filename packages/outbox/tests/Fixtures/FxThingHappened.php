<?php

declare(strict_types=1);

namespace Edufy\Outbox\Tests\Fixtures;

use Edufy\Kernel\Events\DomainEvent;

final class FxThingHappened extends DomainEvent
{
    public static function name(): string
    {
        return 'fx.thing.happened';
    }
}
