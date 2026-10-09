<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/TeachingSanctionReader (owner: school); disposition pending:C1.1 (A2.5). */
interface TeachingSanctionReader
{
    public function hasNoActiveTeachingSanction(string $userId): bool;
}
