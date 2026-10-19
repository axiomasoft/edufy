<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Identity\SchoolMembershipData;
use Analytics\Application\Ports\Identity\SchoolMembershipReader;
use Edufy\Runtime\CapabilityUnavailable;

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
