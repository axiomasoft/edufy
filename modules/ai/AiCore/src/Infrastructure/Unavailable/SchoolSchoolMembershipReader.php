<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\School\SchoolMembershipData;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use Edufy\Runtime\CapabilityUnavailable;

/** An unconfigured School connection supplies neither membership nor an empty selector. */
final class SchoolSchoolMembershipReader implements SchoolMembershipReader
{
    public function schoolIds(string $userId): array
    {
        throw new CapabilityUnavailable('ai.school.school_membership_reader.schoolIds', 'school', 'school_wire_not_configured');
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        throw new CapabilityUnavailable('ai.school.school_membership_reader.inSchool', 'school', 'school_wire_not_configured');
    }
}
