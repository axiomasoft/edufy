<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\School;

/** School-owned membership facts used by the enrollment request policy. */
interface SchoolMembershipReader
{
    public function inSchool(string $userId, string $schoolId): SchoolMembershipData;
}
