<?php

declare(strict_types=1);

namespace Moderation\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class ModerationSanctionIssuedV2 extends DomainEvent
{
    public static function name(): string
    {
        return 'moderation.sanction.issued';
    }

    public static function version(): int
    {
        return 2;
    }
}
