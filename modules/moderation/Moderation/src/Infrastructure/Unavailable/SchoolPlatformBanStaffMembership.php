<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\School\PlatformBanStaffMembership;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class SchoolPlatformBanStaffMembership implements PlatformBanStaffMembership
{
    public function deactivateForSchool(string $userId, string $schoolId): void
    {
        throw new CapabilityUnavailable('moderation.school.platform_ban_staff_membership.deactivateForSchool', 'school', 'pending:moderation.school.platform_ban_staff_membership.deactivateForSchool');
    }

    public function deactivateAllForUser(string $userId): void
    {
        throw new CapabilityUnavailable('moderation.school.platform_ban_staff_membership.deactivateAllForUser', 'school', 'pending:moderation.school.platform_ban_staff_membership.deactivateAllForUser');
    }

    public function restoreAllForUser(string $userId): void
    {
        throw new CapabilityUnavailable('moderation.school.platform_ban_staff_membership.restoreAllForUser', 'school', 'pending:moderation.school.platform_ban_staff_membership.restoreAllForUser');
    }

    public function restoreForSchool(string $userId, string $schoolId): void
    {
        throw new CapabilityUnavailable('moderation.school.platform_ban_staff_membership.restoreForSchool', 'school', 'pending:moderation.school.platform_ban_staff_membership.restoreForSchool');
    }
}
