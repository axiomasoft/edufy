<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/TeachingSanctionReader (owner: school); owner integration pending. */
interface TeachingSanctionReader
{
    public function hasNoActiveTeachingSanction(string $userId): bool;
}
