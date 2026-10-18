<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Identity\SchoolMembershipData;
use Notifications\Application\Ports\Identity\SchoolMembershipReader;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentitySchoolMembershipReader implements SchoolMembershipReader
{
    public function schoolIds(string $userId): array
    {
        throw new CapabilityUnavailable('notifications.identity.school_membership_reader.schoolIds', 'identity', 'pending:notifications.identity.school_membership_reader.schoolIds');
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        throw new CapabilityUnavailable('notifications.identity.school_membership_reader.inSchool', 'identity', 'pending:notifications.identity.school_membership_reader.inSchool');
    }

    public function activeStaffUserIds(): array
    {
        throw new CapabilityUnavailable('notifications.identity.school_membership_reader.activeStaffUserIds', 'identity', 'pending:notifications.identity.school_membership_reader.activeStaffUserIds');
    }

    public function adminDirectorStaffUserIds(): array
    {
        throw new CapabilityUnavailable('notifications.identity.school_membership_reader.adminDirectorStaffUserIds', 'identity', 'pending:notifications.identity.school_membership_reader.adminDirectorStaffUserIds');
    }
}
