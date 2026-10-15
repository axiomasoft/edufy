<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Composition;

use Edufy\Runtime\CapabilityUnavailable;
use Identity\Contracts\SchoolMembershipData;
use Identity\Contracts\SchoolMembershipReader;

/** School owns membership truth; an unconfigured connection never supplies a grant. */
final readonly class UnavailableSchoolMembershipReader implements SchoolMembershipReader
{
    public function schoolIds(string $userId): array
    {
        throw new CapabilityUnavailable('identity.school_memberships', 'school', 'school_wire_not_configured');
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        throw new CapabilityUnavailable('identity.school_memberships', 'school', 'school_wire_not_configured');
    }

    public function activeStaffUserIds(): array
    {
        throw new CapabilityUnavailable('identity.school_memberships', 'school', 'school_wire_not_configured');
    }

    public function adminDirectorStaffUserIds(): array
    {
        throw new CapabilityUnavailable('identity.school_memberships', 'school', 'school_wire_not_configured');
    }
}
