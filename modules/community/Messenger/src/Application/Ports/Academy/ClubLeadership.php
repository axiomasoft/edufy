<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Academy;

/** Local consumer copy of Clubs/Contracts/ClubLeadership (owner: academy); disposition C3.1 (academy.club_* over the wire) (A2.5). */
interface ClubLeadership
{
    public function canLead(string $userId, string $clubId): bool;
}
