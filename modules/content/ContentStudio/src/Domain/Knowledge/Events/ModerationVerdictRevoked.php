<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Events;

use Edufy\Kernel\Events\DomainEvent;

/** Consumer-local E1 schema mirror; no Moderation executable code is loaded. */
final class ModerationVerdictRevoked extends DomainEvent
{
    public static function name(): string
    {
        return 'moderation.verdict.revoked';
    }
}
