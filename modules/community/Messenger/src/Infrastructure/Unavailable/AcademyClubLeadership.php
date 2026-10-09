<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Academy\ClubLeadership;

/** A2.5: academy capability is not available in the community service until pending:C3.1; every call throws before any SQL/IO. */
final class AcademyClubLeadership implements ClubLeadership
{
    public function canLead(string $userId, string $clubId): bool
    {
        throw new CapabilityUnavailable('community.academy.club_leadership.canLead', 'academy', 'pending:C3.1');
    }
}
