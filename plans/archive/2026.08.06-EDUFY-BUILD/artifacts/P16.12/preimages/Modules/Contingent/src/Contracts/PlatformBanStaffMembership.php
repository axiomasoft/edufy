<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface PlatformBanStaffMembership
{
    public function deactivateAllForUser(string $userId): void;
}
