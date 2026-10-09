<?php

declare(strict_types=1);

namespace Moderation\Application\Ports;

use Moderation\Application\Ports\School\TeachingSanctionReader;
use Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup;

final readonly class TeachingSanctionReaderAdapter implements TeachingSanctionReader
{
    public function __construct(private ActiveTeachingSanctionLookup|false|null $lookup = null) {}

    public function hasNoActiveTeachingSanction(string $userId): bool
    {
        if (\Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->lookup, \Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup::class)->hasBlockingSanction(userId: $userId)) {
            return false;
        }

        // P7.2: ручной approve требует явный approval-sanction result, не «нет строк».
        return false;
    }
}
