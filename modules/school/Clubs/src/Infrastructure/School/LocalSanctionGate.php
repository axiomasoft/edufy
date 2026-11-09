<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\School;

use Clubs\Application\Ports\School\SanctionGate;
use Contingent\Contracts\SanctionGate as OwnerGate;

final readonly class LocalSanctionGate implements SanctionGate
{
    public function __construct(private OwnerGate $gate) {}

    public function permitsFastTrack(string $userId): bool
    {
        return $this->gate->permitsFastTrack(userId: $userId);
    }
}
