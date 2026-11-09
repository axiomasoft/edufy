<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\School;

/** Current school memberships from the School owner; listing never chooses a tenant. */
interface SchoolMembershipReader
{
    /** @return list<string> */
    public function schoolIds(string $userId): array;
}
