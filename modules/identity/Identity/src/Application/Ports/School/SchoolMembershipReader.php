<?php

declare(strict_types=1);

namespace Identity\Application\Ports\School;

/** School owns the membership facts used by Identity's explicit school selector. */
interface SchoolMembershipReader
{
    /** @return list<string> Available schools; never selects an authorization tenant. */
    public function schoolIds(string $userId): array;
}
