<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Academy;

/** Local consumer copy of Clubs/Contracts/ClubMembershipReader (owner: school); school.club_* over the wire. */
interface ClubMembershipReader
{
    public function isActiveMember(string $studentId, string $clubId): bool;

    public function belongsToSchool(string $clubId, string $schoolId): bool;
}
