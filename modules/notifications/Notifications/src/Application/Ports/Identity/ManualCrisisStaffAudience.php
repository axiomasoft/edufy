<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Identity;

interface ManualCrisisStaffAudience
{
    /** @return list<string> Current active school administrator/director account IDs. */
    public function currentAdminIds(string $schoolId): array;
}
