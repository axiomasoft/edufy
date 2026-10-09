<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\School;

/** A2.4 consumer port (school capability, pending:C1.1): deactivate/restore school staff memberships on platform ban (legacy referenced a Contingent contract that never existed) */
interface PlatformBanStaffMembership
{
    public function deactivateForSchool(string $userId, string $schoolId): void;

    public function deactivateAllForUser(string $userId): void;

    public function restoreAllForUser(string $userId): void;

    public function restoreForSchool(string $userId, string $schoolId): void;
}
