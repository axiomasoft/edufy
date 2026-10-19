<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Application\Ports\Identity\SchoolMembershipData;
use SchoolOrg\Application\Ports\Identity\SchoolMembershipReader;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentitySchoolMembershipReader implements SchoolMembershipReader
{
    public function schoolIds(string $userId): array
    {
        throw new CapabilityUnavailable('school.identity.school_membership_reader.schoolIds', 'identity', 'pending:school.identity.school_membership_reader.schoolIds');
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        throw new CapabilityUnavailable('school.identity.school_membership_reader.inSchool', 'identity', 'pending:school.identity.school_membership_reader.inSchool');
    }

    public function activeStaffUserIds(): array
    {
        throw new CapabilityUnavailable('school.identity.school_membership_reader.activeStaffUserIds', 'identity', 'pending:school.identity.school_membership_reader.activeStaffUserIds');
    }

    public function adminDirectorStaffUserIds(): array
    {
        throw new CapabilityUnavailable('school.identity.school_membership_reader.adminDirectorStaffUserIds', 'identity', 'pending:school.identity.school_membership_reader.adminDirectorStaffUserIds');
    }
}
