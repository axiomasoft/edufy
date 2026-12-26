<?php

declare(strict_types=1);

namespace Moderation\Application\Ports;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Moderation\Application\Ports\School\TeachingSanctionReader;
use Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup;

final readonly class TeachingSanctionReaderAdapter implements TeachingSanctionReader
{
    public function __construct(private ActiveTeachingSanctionLookup|false|null $lookup = null) {}

    public function hasNoActiveTeachingSanction(string $userId): bool
    {
        if (RuntimeOwnerAdmission::resolveCollaborator($this->lookup, ActiveTeachingSanctionLookup::class)->hasBlockingSanction(userId: $userId)) {
            return false;
        }

        // P7.2: ручной approve требует явный approval-sanction result, не «нет строк».
        return false;
    }
}
