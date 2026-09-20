<?php

declare(strict_types=1);

namespace Social\Domain\Events;

use Platform\Contracts\DomainEvent;

final class GroupMembershipChanged extends DomainEvent
{
    public static function name(): string
    {
        return 'social.group.membership_changed';
    }
}
