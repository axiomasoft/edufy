<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\SchoolOrg;

use Contingent\Contracts\SchoolMembershipReader as ContingentMemberships;
use SchoolOrg\Contracts\SchoolMembershipData;
use SchoolOrg\Contracts\SchoolMembershipReader;

final readonly class SchoolMembershipAdapter implements SchoolMembershipReader
{
    public function __construct(private ContingentMemberships $memberships) {}

    public function schoolIds(string $userId): array
    {
        return $this->memberships->schoolIds($userId);
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        $facts = $this->memberships->inSchool($userId, $schoolId);

        return new SchoolMembershipData($facts->student, $facts->parent, $facts->positions, $facts->homeroomClassIds, $facts->latestUpdate);
    }

    public function activeStaffUserIds(): array
    {
        return $this->memberships->activeStaffUserIds();
    }

    public function adminDirectorStaffUserIds(): array
    {
        return $this->memberships->adminDirectorStaffUserIds();
    }
}
