<?php

declare(strict_types=1);

namespace Social\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class GroupMembershipChanged extends DomainEvent
{
    public static function name(): string
    {
        return 'social.group.membership_changed';
    }
}
