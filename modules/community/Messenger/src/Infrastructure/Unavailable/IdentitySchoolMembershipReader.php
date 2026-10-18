<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Identity\SchoolMembershipData;
use Messenger\Application\Ports\Identity\SchoolMembershipReader;

/** A2.5: identity capability is not available in the community service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentitySchoolMembershipReader implements SchoolMembershipReader
{
    public function schoolIds(string $userId): array
    {
        throw new CapabilityUnavailable('community.identity.school_membership_reader.schoolIds', 'identity', 'pending:community.identity.school_membership_reader.schoolIds');
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        throw new CapabilityUnavailable('community.identity.school_membership_reader.inSchool', 'identity', 'pending:community.identity.school_membership_reader.inSchool');
    }

    public function activeStaffUserIds(): array
    {
        throw new CapabilityUnavailable('community.identity.school_membership_reader.activeStaffUserIds', 'identity', 'pending:community.identity.school_membership_reader.activeStaffUserIds');
    }

    public function adminDirectorStaffUserIds(): array
    {
        throw new CapabilityUnavailable('community.identity.school_membership_reader.adminDirectorStaffUserIds', 'identity', 'pending:community.identity.school_membership_reader.adminDirectorStaffUserIds');
    }
}
