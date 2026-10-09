<?php

declare(strict_types=1);

namespace Social\Application\Ports\Identity;

/** A2.5 consumer port (identity capability, pending:B2.1): existence of an account for social actors (replaces a direct Identity User query) */
interface AccountFacts
{
    public function exists(string $userId): bool;
}
