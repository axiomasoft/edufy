<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\School;

/** School-owned active staff membership in the explicit school context. */
interface SchoolStaffDirectory
{
    public function isStaff(string $userId): bool;
}
