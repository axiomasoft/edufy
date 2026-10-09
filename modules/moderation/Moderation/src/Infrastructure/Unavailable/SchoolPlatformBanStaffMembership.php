<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\School\PlatformBanStaffMembership;

/** A2.4: school capability is not available in the moderation service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolPlatformBanStaffMembership implements PlatformBanStaffMembership
{
    public function deactivateForSchool(string $userId, string $schoolId): void
    {
        throw new CapabilityUnavailable('moderation.school.platform_ban_staff_membership.deactivateForSchool', 'school', 'pending:C1.1');
    }

    public function deactivateAllForUser(string $userId): void
    {
        throw new CapabilityUnavailable('moderation.school.platform_ban_staff_membership.deactivateAllForUser', 'school', 'pending:C1.1');
    }

    public function restoreAllForUser(string $userId): void
    {
        throw new CapabilityUnavailable('moderation.school.platform_ban_staff_membership.restoreAllForUser', 'school', 'pending:C1.1');
    }

    public function restoreForSchool(string $userId, string $schoolId): void
    {
        throw new CapabilityUnavailable('moderation.school.platform_ban_staff_membership.restoreForSchool', 'school', 'pending:C1.1');
    }
}
