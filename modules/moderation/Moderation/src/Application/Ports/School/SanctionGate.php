<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/SanctionGate (owner: school); owner integration pending. */
interface SanctionGate
{
    public function permitsFastTrack(string $userId): bool;
}
