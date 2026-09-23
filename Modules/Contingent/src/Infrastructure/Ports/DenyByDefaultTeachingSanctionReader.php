<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Ports;

use Contingent\Contracts\TeachingSanctionReader;

final readonly class DenyByDefaultTeachingSanctionReader implements TeachingSanctionReader
{
    public function hasNoActiveTeachingSanction(string $userId): bool
    {
        return false;
    }
}
