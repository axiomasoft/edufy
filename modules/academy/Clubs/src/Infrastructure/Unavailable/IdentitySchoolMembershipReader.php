<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\Identity\SchoolMembershipData;
use Clubs\Application\Ports\Identity\SchoolMembershipReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: identity capability is not available in the academy service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentitySchoolMembershipReader implements SchoolMembershipReader
{
    public function schoolIds(string $userId): array
    {
        throw new CapabilityUnavailable('academy.identity.school_membership_reader.schoolIds', 'identity', 'pending:academy.identity.school_membership_reader.schoolIds');
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        throw new CapabilityUnavailable('academy.identity.school_membership_reader.inSchool', 'identity', 'pending:academy.identity.school_membership_reader.inSchool');
    }

    public function activeStaffUserIds(): array
    {
        throw new CapabilityUnavailable('academy.identity.school_membership_reader.activeStaffUserIds', 'identity', 'pending:academy.identity.school_membership_reader.activeStaffUserIds');
    }

    public function adminDirectorStaffUserIds(): array
    {
        throw new CapabilityUnavailable('academy.identity.school_membership_reader.adminDirectorStaffUserIds', 'identity', 'pending:academy.identity.school_membership_reader.adminDirectorStaffUserIds');
    }
}
