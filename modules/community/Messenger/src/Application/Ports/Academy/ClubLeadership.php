<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Academy;

/** Local consumer copy of Clubs/Contracts/ClubLeadership (owner: school); school.club_* over the wire. */
interface ClubLeadership
{
    public function canLead(string $userId, string $clubId): bool;
}
