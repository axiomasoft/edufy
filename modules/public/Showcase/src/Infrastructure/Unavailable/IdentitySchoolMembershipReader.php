<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Showcase\Application\Ports\Identity\SchoolMembershipData;
use Showcase\Application\Ports\Identity\SchoolMembershipReader;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentitySchoolMembershipReader implements SchoolMembershipReader
{
    public function schoolIds(string $userId): array
    {
        throw new CapabilityUnavailable('public.identity.school_membership_reader.schoolIds', 'identity', 'pending:public.identity.school_membership_reader.schoolIds');
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        throw new CapabilityUnavailable('public.identity.school_membership_reader.inSchool', 'identity', 'pending:public.identity.school_membership_reader.inSchool');
    }

    public function activeStaffUserIds(): array
    {
        throw new CapabilityUnavailable('public.identity.school_membership_reader.activeStaffUserIds', 'identity', 'pending:public.identity.school_membership_reader.activeStaffUserIds');
    }

    public function adminDirectorStaffUserIds(): array
    {
        throw new CapabilityUnavailable('public.identity.school_membership_reader.adminDirectorStaffUserIds', 'identity', 'pending:public.identity.school_membership_reader.adminDirectorStaffUserIds');
    }
}
