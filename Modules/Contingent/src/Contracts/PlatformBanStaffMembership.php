<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface PlatformBanStaffMembership
{
    public function deactivateAllForUser(string $userId): void;

    public function deactivateForSchool(string $userId, string $schoolId): void;

    public function restoreAllForUser(string $userId): void;

    public function restoreForSchool(string $userId, string $schoolId): void;
}
