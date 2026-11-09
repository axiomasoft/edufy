<?php

declare(strict_types=1);

namespace Contingent\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class ClassGroupMembershipChanged extends DomainEvent
{
    public static function name(): string
    {
        return 'contingent.class_group_membership.changed';
    }
}
