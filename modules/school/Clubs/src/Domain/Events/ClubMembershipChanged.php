<?php

declare(strict_types=1);

namespace Clubs\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class ClubMembershipChanged extends DomainEvent
{
    public static function name(): string
    {
        return 'clubs.membership.changed';
    }
}
