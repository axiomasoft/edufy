<?php

declare(strict_types=1);

namespace Moderation\Application\Ports;

use Contingent\Contracts\SanctionGate;
use Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup;

final readonly class SanctionGateAdapter implements SanctionGate
{
    public function __construct(private ActiveTeachingSanctionLookup $lookup) {}

    public function permitsFastTrack(string $userId): bool
    {
        if ($this->lookup->hasBlockingSanction(userId: $userId)) {
            return false;
        }

        // P7.2: fast-track — отдельный порт; отсутствие санкции не даёт привилегию.
        return false;
    }
}
