<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/SanctionGate (owner: school); disposition pending:C1.1 (A2.4). */
interface SanctionGate
{
    public function permitsFastTrack(string $userId): bool;
}
