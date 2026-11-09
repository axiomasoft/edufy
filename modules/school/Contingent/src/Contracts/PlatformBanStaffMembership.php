<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface PlatformBanStaffMembership
{
    public function deactivateAllForUser(string $userId): void;

    public function deactivateForSchool(string $userId, string $schoolId): void;

    /** Number of membership rows actually restored (event effects require owned provenance). */
    public function restoreAllForUser(string $userId): int;

    /** Number of membership rows actually restored (event effects require owned provenance). */
    public function restoreForSchool(string $userId, string $schoolId): int;
}
