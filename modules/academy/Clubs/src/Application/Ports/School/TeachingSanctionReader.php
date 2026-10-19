<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/TeachingSanctionReader (owner: school); owning School protocol pending. */
interface TeachingSanctionReader
{
    public function hasNoActiveTeachingSanction(string $userId): bool;
}
