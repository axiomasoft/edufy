<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\School;

/** School consumer port: deactivate/restore school staff memberships on platform ban; owner integration pending (the legacy code referenced a Contingent contract that never existed). */
interface PlatformBanStaffMembership
{
    public function deactivateForSchool(string $userId, string $schoolId): void;

    public function deactivateAllForUser(string $userId): void;

    public function restoreAllForUser(string $userId): void;

    public function restoreForSchool(string $userId, string $schoolId): void;
}
