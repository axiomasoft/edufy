<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Identity\SchoolMembershipData;
use AiCore\Application\Ports\Identity\SchoolMembershipReader;
use Edufy\Runtime\CapabilityUnavailable;

/** An unconfigured Identity connection supplies neither membership nor an empty selector. */
final class IdentitySchoolMembershipReader implements SchoolMembershipReader
{
    public function schoolIds(string $userId): array
    {
        throw new CapabilityUnavailable('ai.identity.school_membership_reader.schoolIds', 'identity', 'identity_wire_not_configured');
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        throw new CapabilityUnavailable('ai.identity.school_membership_reader.inSchool', 'identity', 'identity_wire_not_configured');
    }
}
