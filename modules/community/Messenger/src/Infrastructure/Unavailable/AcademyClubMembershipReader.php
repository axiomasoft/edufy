<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Academy\ClubMembershipReader;

/** A2.5: academy capability is not available in the community service until pending:C3.1; every call throws before any SQL/IO. */
final class AcademyClubMembershipReader implements ClubMembershipReader
{
    public function isActiveMember(string $studentId, string $clubId): bool
    {
        throw new CapabilityUnavailable('community.academy.club_membership_reader.isActiveMember', 'academy', 'pending:C3.1');
    }

    public function belongsToSchool(string $clubId, string $schoolId): bool
    {
        throw new CapabilityUnavailable('community.academy.club_membership_reader.belongsToSchool', 'academy', 'pending:C3.1');
    }
}
