<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Authorization;

use Contingent\Application\Ports\Identity\SchoolMembershipReader as ContingentMemberships;
use SchoolOrg\Application\Ports\Identity\SchoolMembershipData;
use SchoolOrg\Application\Ports\Identity\SchoolMembershipReader;

/** School membership is read from school tables (Contingent), not from Identity. */
final readonly class LocalSchoolMembershipReader implements SchoolMembershipReader
{
    public function __construct(private ContingentMemberships $memberships) {}

    public function schoolIds(string $userId): array
    {
        return $this->memberships->schoolIds(userId: $userId);
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        $facts = $this->memberships->inSchool(userId: $userId, schoolId: $schoolId);

        return new SchoolMembershipData(student: $facts->student, parent: $facts->parent, positions: $facts->positions, homeroomClassIds: $facts->homeroomClassIds);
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
