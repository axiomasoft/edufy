<?php

declare(strict_types=1);

namespace Moderation\Application\Ports;

use Moderation\Application\Ports\School\SanctionGate;
use Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup;

final readonly class SanctionGateAdapter implements SanctionGate
{
    public function __construct(private ActiveTeachingSanctionLookup|false|null $lookup = null) {}

    public function permitsFastTrack(string $userId): bool
    {
        if (\Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->lookup, \Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup::class)->hasBlockingSanction(userId: $userId)) {
            return false;
        }

        // P7.2: fast-track — отдельный порт; отсутствие санкции не даёт привилегию.
        return false;
    }
}
