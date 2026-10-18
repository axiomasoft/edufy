<?php

declare(strict_types=1);

namespace Social\Application\Ports\Identity;

/** Identity consumer port (owning protocol unavailable): existence of an account for social actors (replaces a direct Identity User query) */
interface AccountFacts
{
    public function exists(string $userId): bool;
}
