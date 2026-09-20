<?php

declare(strict_types=1);

namespace Moderation\Application\Ports;

use Contingent\Contracts\TeachingSanctionReader;
use Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup;

final readonly class TeachingSanctionReaderAdapter implements TeachingSanctionReader
{
    public function __construct(private ActiveTeachingSanctionLookup $lookup) {}

    public function hasNoActiveTeachingSanction(string $userId): bool
    {
        return ! $this->lookup->hasBlockingSanction(userId: $userId);
    }
}
