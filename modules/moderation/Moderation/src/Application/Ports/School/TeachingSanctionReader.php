<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/TeachingSanctionReader (owner: school); disposition pending:C1.1 (A2.4). */
interface TeachingSanctionReader
{
    public function hasNoActiveTeachingSanction(string $userId): bool;
}
