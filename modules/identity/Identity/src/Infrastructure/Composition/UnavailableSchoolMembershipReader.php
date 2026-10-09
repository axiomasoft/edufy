<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Composition;

use Edufy\Runtime\CapabilityUnavailable;
use Identity\Contracts\SchoolMembershipData;
use Identity\Contracts\SchoolMembershipReader;

/** Admission for the school-owned protocol; B2/C1 implementation is pending. */
final readonly class UnavailableSchoolMembershipReader implements SchoolMembershipReader
{
    public function schoolIds(string $userId): array
    {
        throw new CapabilityUnavailable('identity.school_memberships', 'school', 'B2_C1_membership_protocol_pending');
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        throw new CapabilityUnavailable('identity.school_memberships', 'school', 'B2_C1_membership_protocol_pending');
    }

    public function activeStaffUserIds(): array
    {
        throw new CapabilityUnavailable('identity.school_memberships', 'school', 'B2_C1_membership_protocol_pending');
    }

    public function adminDirectorStaffUserIds(): array
    {
        throw new CapabilityUnavailable('identity.school_memberships', 'school', 'B2_C1_membership_protocol_pending');
    }
}
