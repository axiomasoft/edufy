<?php

declare(strict_types=1);

namespace Moderation\Application\Ports;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Moderation\Application\Ports\School\SanctionGate;
use Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup;

final readonly class SanctionGateAdapter implements SanctionGate
{
    public function __construct(private ActiveTeachingSanctionLookup|false|null $lookup = null) {}

    public function permitsFastTrack(string $userId): bool
    {
        if (RuntimeOwnerAdmission::resolveCollaborator($this->lookup, ActiveTeachingSanctionLookup::class)->hasBlockingSanction(userId: $userId)) {
            return false;
        }

        // P7.2: fast-track — отдельный порт; отсутствие санкции не даёт привилегию.
        return false;
    }
}
