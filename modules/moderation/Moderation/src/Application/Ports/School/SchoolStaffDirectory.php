<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\School;

/** A2.4 consumer port (school capability, pending:C1.1): is the user an active school staff member (replaces foreign SchoolStaff ORM query) */
interface SchoolStaffDirectory
{
    public function isStaff(string $userId): bool;
}
