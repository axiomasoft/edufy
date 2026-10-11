<?php

declare(strict_types=1);

namespace Moderation\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

/** C5.1: a verdict is negative now (revoked); the product owner withdraws exposure of that object revision. */
final class ModerationVerdictRevoked extends DomainEvent
{
    public static function name(): string
    {
        return 'moderation.verdict.revoked';
    }
}
