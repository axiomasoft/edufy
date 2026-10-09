<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/SanctionGate (owner: school); disposition pending:C1.1 (A2.5). */
interface SanctionGate
{
    public function permitsFastTrack(string $userId): bool;
}
