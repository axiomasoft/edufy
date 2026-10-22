<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\School;

use Clubs\Application\Ports\School\TeachingSanctionReader;
use Contingent\Contracts\TeachingSanctionReader as OwnerReader;

final readonly class LocalTeachingSanctionReader implements TeachingSanctionReader
{
    public function __construct(private OwnerReader $reader) {}

    public function hasNoActiveTeachingSanction(string $userId): bool
    {
        return $this->reader->hasNoActiveTeachingSanction(userId: $userId);
    }
}
