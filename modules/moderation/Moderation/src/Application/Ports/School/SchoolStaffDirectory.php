<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\School;

/** School consumer port: is the user an active school staff member; owner integration pending (replaces a foreign SchoolStaff ORM query). */
interface SchoolStaffDirectory
{
    public function isStaff(string $userId): bool;
}
