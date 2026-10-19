<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface SanctionGate
{
    public function permitsFastTrack(string $userId): bool;
}
