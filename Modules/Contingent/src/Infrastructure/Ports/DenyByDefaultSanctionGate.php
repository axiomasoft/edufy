<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Ports;

use Contingent\Contracts\SanctionGate;

final readonly class DenyByDefaultSanctionGate implements SanctionGate
{
    public function permitsFastTrack(string $userId): bool
    {
        return false;
    }
}
