<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface TeachingSanctionReader
{
    public function hasNoActiveTeachingSanction(string $userId): bool;
}
