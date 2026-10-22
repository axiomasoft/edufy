<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/SanctionGate (owner: school); delegated locally inside cell school. */
interface SanctionGate
{
    public function permitsFastTrack(string $userId): bool;
}
