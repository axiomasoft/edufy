<?php

declare(strict_types=1);

namespace Social\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/SchoolMembershipReader (owner: school). */
interface SchoolMembershipReader
{
    public function inSchool(string $userId, string $schoolId): SchoolMembershipData;
}
