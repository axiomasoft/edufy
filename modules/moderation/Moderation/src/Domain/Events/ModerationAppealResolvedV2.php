<?php

declare(strict_types=1);

namespace Moderation\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\RevisionedEvent;

final class ModerationAppealResolvedV2 extends DomainEvent implements RevisionedEvent
{
    use HasSanctionRevision;

    public static function name(): string
    {
        return 'moderation.appeal.resolved';
    }

    public static function version(): int
    {
        return 2;
    }
}
